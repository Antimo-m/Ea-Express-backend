<?php

namespace App\Support;

use App\Custody;
use App\LogisticsEventType;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderReturn;
use App\Models\User;
use App\OrderStatus;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Attività ancora aperte di un Rider, indipendenti dalla giornata consultata: un compito resta finché non è concluso.
 * Ogni ordine compare in una sola sezione; quelli del flusso precedente seguono il proprio stato.
 */
class RiderTasks
{
    public const int Limit = 200;

    public const array Sections = [
        'pickups' => ['Ritiri da effettuare', 'box-arrow-up', 'Raggiungi il mittente e ritira il pacco.'],
        'deposits' => ['Pacchi ritirati da depositare', 'house-down', 'Porta il pacco in magazzino, oppure parti se sei anche il Rider di spedizione.'],
        'collections' => ['Pacchi da prendere', 'box-seam', 'Conferma quando hai il pacco in mano: da lì parte la spedizione.'],
        'transit' => ['Pacchi in transito', 'truck', 'Spedizioni in viaggio.'],
        'delivering' => ['Pacchi in consegna', 'geo-alt', 'Conferma la consegna al destinatario.'],
        'issues' => ['Da verificare', 'exclamation-triangle', 'Problemi segnalati o consegne riprogrammate.'],
        'transfers' => ['Pacchi da passare', 'arrow-left-right', 'Un altro Rider prosegue la spedizione: consegnagli il pacco.'],
        'returns' => ['Restituzioni al mittente', 'arrow-return-left', 'Pacchi di ordini annullati.'],
    ];

    /** @return array{sections: array<string, Collection<int, Order|OrderReturn>>, pager: Paginator} */
    public function open(User $rider): array
    {
        $sections = array_map(fn (): Collection => collect(), self::Sections);
        $operating = Order::query()->where('rider_id', $rider->id)->whereNotIn('status', [...OrderStatus::closed(), OrderStatus::Received->value])
            ->withDisplayIdentity()->withRiders()
            ->withExists(['events as picked_up_recorded' => fn ($events) => $events->where('status', OrderStatus::PickedUp)->whereNull('delay_action')])
            ->orderByRaw("CASE WHEN urgency = 'urgent' THEN 0 ELSE 1 END")->orderBy('pickup_date')->orderBy('pickup_from')->orderBy('id')->simplePaginate(self::Limit, ['*'], 'tasks_page')->withQueryString()->fragment('rider-tasks-title');
        foreach ($operating as $order) {
            $sections[$this->section($order)]->push($order);
        }
        $collections = Order::query()->awaitingCollectionBy($rider->id)->withDisplayIdentity()->withRiders()->with('custodyRider:id,slug,name')
            ->orderByRaw("CASE WHEN urgency = 'urgent' THEN 0 ELSE 1 END")->orderBy('warehoused_at')->orderBy('id')->simplePaginate(self::Limit, ['*'], 'tasks_page')->withQueryString()->fragment('rider-tasks-title');
        $transfers = Order::query()->toRecover()->where('custody_rider_id', $rider->id)->withDisplayIdentity()->withRiders()->orderBy('id')->simplePaginate(self::Limit, ['*'], 'tasks_page')->withQueryString()->fragment('rider-tasks-title');
        $returns = OrderReturn::query()->open()->with(['order' => fn ($order) => $order->withDisplayIdentity()->with('custodyRider:id,slug,name')])
            ->where(fn ($returns) => $returns->where('rider_id', $rider->id)
                ->orWhereHas('order', fn ($order) => $order->where('custody', Custody::Rider)->where('custody_rider_id', $rider->id)))
            ->orderBy('id')->simplePaginate(self::Limit, ['*'], 'tasks_page')->withQueryString()->fragment('rider-tasks-title');
        $sections['collections'] = $collections->getCollection();
        $sections['transfers'] = $transfers->getCollection();
        $sections['returns'] = $returns->getCollection();
        foreach (['pickups', 'deposits', 'collections', 'transit', 'delivering', 'issues', 'transfers'] as $key) {
            RecipientPrivacy::applyAll($sections[$key], $rider);
        }
        $sections['returns']->each(fn (OrderReturn $return) => $return->order->maskRecipient());

        $pager = collect([$operating, $collections, $transfers, $returns])->first(fn (Paginator $page) => $page->hasMorePages()) ?? $operating;

        return ['sections' => $sections, 'pager' => $pager];
    }

    private function section(Order $order): string
    {
        $pickedUp = $order->usesLogistics() ? $order->picked_up_at !== null : (bool) $order->picked_up_recorded;

        return match (true) {
            ! $pickedUp && ! in_array($order->status, OrderStatus::afterPickup(), true) => 'pickups',
            $order->usesLogistics() && $order->dispatched_at === null => 'deposits',
            $order->status === OrderStatus::OutForDelivery => 'delivering',
            in_array($order->status, [OrderStatus::PickedUp, OrderStatus::InTransit], true) => 'transit',
            default => 'issues',
        };
    }

    /**
     * Operazioni concluse nel periodo, dalle registrazioni dei due flussi. Solo riferimento e mittente: lo storico
     * di un Rider non riapre i dati del destinatario.
     *
     * @param  array{Carbon, Carbon}  $range
     * @return LengthAwarePaginator<int, object>
     */
    public function history(User $rider, array $range, string $kind = 'all'): LengthAwarePaginator
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $steps = OrderEvent::query()->whereNull('delay_action')->where('rider_id', $rider->id)->whereBetween('created_at', $range)->toBase()
            ->selectRaw('order_id, status AS kind, created_at AS at, '.($sqlite ? "'s' || id" : "CONCAT('s', id)").' AS event_key');
        $steps->whereIn('status', match ($kind) {
            'pickups' => [OrderStatus::PickedUp->value], 'deliveries' => [OrderStatus::Delivered->value],
            'all' => [OrderStatus::PickedUp->value, OrderStatus::Delivered->value], default => [],
        });
        $moves = DB::table('logistics_events')->where(fn ($events) => $events->where('rider_id', $rider->id)
            ->orWhere(fn ($handoff) => $handoff->where('type', LogisticsEventType::Transferred->value)->where('previous_rider_id', $rider->id)))->whereBetween('created_at', $range)
            ->whereIn('type', array_column(match ($kind) {
                'deposits' => [LogisticsEventType::Deposited, LogisticsEventType::ReturnedToWarehouse, LogisticsEventType::Transferred],
                'collections' => [LogisticsEventType::Collected, LogisticsEventType::Transferred],
                'returns' => [LogisticsEventType::ReturnCompleted],
                'all' => [LogisticsEventType::Deposited, LogisticsEventType::ReturnedToWarehouse, LogisticsEventType::Collected, LogisticsEventType::Transferred, LogisticsEventType::ReturnCompleted],
                default => [],
            }, 'value'))
            ->when($kind === 'collections', fn ($events) => $events->where('rider_id', $rider->id))
            ->when($kind === 'deposits', fn ($events) => $events->where(fn ($deposit) => $deposit->where('type', '!=', LogisticsEventType::Transferred->value)->orWhere('previous_rider_id', $rider->id)))
            ->selectRaw('order_id, type AS kind, created_at AS at, '.($sqlite ? "'l' || id" : "CONCAT('l', id)").' AS event_key');
        $page = DB::query()->fromSub($steps->unionAll($moves), 'operations')->orderByDesc('at')->orderByDesc('event_key')
            ->paginate(15, ['*'], 'history_page')->withQueryString();
        $orders = Order::query()->whereKey($page->getCollection()->pluck('order_id')->unique()->all())->withDisplayIdentity()
            ->get(['id', 'slug', 'customer_id', 'created_by', 'reference', 'store_name', 'parcel_count'])->keyBy('id');

        return $page->through(fn (object $row): object => (object) [
            'reference' => $orders[$row->order_id]->reference, 'sender' => $orders[$row->order_id]->displayName(), 'parcels' => $orders[$row->order_id]->parcel_count,
            'at' => Carbon::parse($row->at, 'UTC')->timezone('Europe/Rome'), 'kind' => $row->kind,
            'label' => match ($row->kind) {
                'picked_up' => 'Ritiro effettuato', 'delivered' => 'Consegna effettuata', default => LogisticsEventType::from($row->kind)->label(),
            },
            'icon' => match ($row->kind) {
                'picked_up' => 'box-arrow-up', 'delivered' => 'check2-all', default => LogisticsEventType::from($row->kind)->icon(),
            },
        ]);
    }

    /**
     * Movimenti di magazzino del Rider nel periodo, contati una volta per ordine.
     *
     * @param  array{Carbon, Carbon}  $range
     * @return array{deposited: int, collected: int}
     */
    public function movements(int $riderId, array $range): array
    {
        $row = DB::table('logistics_events')->where('rider_id', $riderId)->whereBetween('created_at', $range)
            ->whereIn('type', ['deposited', 'returned_to_warehouse', 'collected', 'transferred'])
            ->selectRaw("COUNT(DISTINCT CASE WHEN type IN ('deposited', 'returned_to_warehouse') THEN order_id END) AS deposited, COUNT(DISTINCT CASE WHEN type IN ('collected', 'transferred') THEN order_id END) AS collected")->first();

        return ['deposited' => (int) $row->deposited, 'collected' => (int) $row->collected];
    }
}
