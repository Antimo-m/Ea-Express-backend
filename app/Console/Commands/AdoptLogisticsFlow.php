<?php

namespace App\Console\Commands;

use App\Actions\RecordLogisticsEvent;
use App\Custody;
use App\LogisticsEventType;
use App\Models\Order;
use App\OrderStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Porta un ordine aperto del flusso precedente nel flusso con Rider di ritiro e Rider di spedizione.
 * Il Rider attuale diventa Rider di ritiro; il Rider di spedizione resta da assegnare dall'amministrazione.
 * Stato, prezzo, incassi, cronologia e dati del cliente non cambiano.
 */
class AdoptLogisticsFlow extends Command
{
    protected $signature = 'app:adopt-logistics-flow {reference : Codice dell’ordine, ad esempio EA-01…} {--apply : Registra davvero la conversione dopo la conferma}';

    protected $description = 'Converte un ordine aperto del flusso precedente al flusso con magazzino';

    /** Stati in cui il pacco è ancora dal mittente o già in mano al Rider, senza consegna in corso. */
    private const array Convertible = [OrderStatus::Accepted, OrderStatus::RiderArriving, OrderStatus::PickedUp, OrderStatus::InTransit];

    public function handle(RecordLogisticsEvent $history): int
    {
        $order = Order::query()->where('reference', $this->argument('reference'))->with('rider:id,name')->first();
        if (! $order) {
            $this->error('Ordine non trovato.');

            return self::FAILURE;
        }
        if ($order->usesLogistics()) {
            $this->error('L’ordine usa già il nuovo flusso.');

            return self::FAILURE;
        }
        if (! in_array($order->status, self::Convertible, true) || $order->rider === null) {
            $this->error('Si convertono solo ordini confermati, con un Rider assegnato e non ancora in consegna (stato attuale: '.$order->status->label().').');

            return self::FAILURE;
        }
        $pickedUp = in_array($order->status, [OrderStatus::PickedUp, OrderStatus::InTransit], true);
        $pickedUpAt = $pickedUp ? $this->pickedUpAt($order) : null;
        $this->table(['Campo', 'Dopo la conversione'], [
            ['Stato (invariato)', $order->status->label()],
            ['Rider di ritiro', $order->rider->name],
            ['Rider di spedizione', 'Da assegnare dall’amministrazione'],
            ['Pacco', $pickedUp ? 'In custodia di '.$order->rider->name : 'Presso il mittente'],
            ['Ritirato il', $pickedUpAt?->copy()->timezone('Europe/Rome')->format('d/m/Y H:i') ?? '—'],
        ]);
        if (! $this->option('apply')) {
            $this->info('Simulazione: nessun dato modificato. Ripeti con --apply per registrare la conversione.');

            return self::SUCCESS;
        }
        if (! $this->confirm('Convertire l’ordine '.$order->reference.' al nuovo flusso?')) {
            $this->warn('Nessun dato modificato.');

            return self::FAILURE;
        }

        return DB::transaction(function () use ($history, $order, $pickedUp, $pickedUpAt): int {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->version !== $order->version || $locked->usesLogistics()) {
                $this->error('L’ordine è cambiato nel frattempo: nessun dato modificato. Ripeti il comando.');

                return self::FAILURE;
            }
            $before = RecordLogisticsEvent::snapshot($locked);
            $locked->logistics_version = Order::LogisticsVersion;
            $locked->pickup_rider_id = $locked->rider_id;
            $locked->delivery_rider_id = null;
            $locked->custody = $pickedUp ? Custody::Rider : Custody::Sender;
            $locked->custody_rider_id = $pickedUp ? $locked->rider_id : null;
            $locked->picked_up_at = $pickedUpAt;
            // Il Rider di ritiro conclude il proprio compito con il deposito ordinario, senza un motivo di rientro.
            $locked->dispatched_at = null;
            $locked->version++;
            $locked->save();
            $history->handle($locked, null, LogisticsEventType::PickupAssigned, $before, $locked->rider_id, reason: 'Ordine convertito al nuovo flusso');
            $this->info('Ordine convertito. Assegna il Rider di spedizione dal gestionale.');

            return self::SUCCESS;
        });
    }

    private function pickedUpAt(Order $order): Carbon
    {
        $event = $order->events()->where('status', OrderStatus::PickedUp)->oldest('id')->first()
            ?? $order->events()->where('status', OrderStatus::InTransit)->oldest('id')->first();

        return $event?->created_at ?? now();
    }
}
