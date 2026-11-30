<?php

namespace App\Actions;

use App\Custody;
use App\LogisticsEventType;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Support\OperationalAssignees;
use App\UserRole;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Assegnazione amministrativa dei Rider del nuovo flusso. Indica chi è incaricato, non dove si trova il pacco:
 * la custodia cambia soltanto quando un operatore conferma il ritiro, il deposito o la presa in carico.
 */
class AssignOrderRider
{
    public const int BulkLimit = 100;

    public function __construct(private RecordLogisticsEvent $history, private NotifyLogistics $notify, private RecordEconomicAudit $audit) {}

    /** @param 'pickup'|'delivery' $role */
    public function handle(User $actor, Order $order, string $role, ?int $riderId, int $version, ?string $reason = null): Order
    {
        return DB::transaction(function () use ($actor, $order, $role, $riderId, $version, $reason): Order {
            $admin = $this->admin($actor);
            $rider = $this->rider($admin, $riderId);
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->usesLogistics(), 409, 'Questo ordine usa l’assegnazione unica del Rider.');
            abort_unless($locked->version === $version, 409, 'Ordine aggiornato. Ricarica la pagina.');
            $role === 'pickup' ? $this->pickup($admin, $locked, $rider, $reason) : $this->delivery($admin, $locked, $rider, $reason);

            return $locked;
        }, 3);
    }

    /**
     * Assegna più pacchi del magazzino allo stesso Rider: o tutti o nessuno. Se anche un solo ordine è cambiato o non è
     * più in magazzino l'operazione si ferma ed elenca quali.
     *
     * @param  array<string, int>  $versions  slug dell'ordine => versione mostrata all'Admin
     * @return int ordini effettivamente assegnati
     */
    public function warehouse(User $actor, array $versions, int $riderId): int
    {
        return DB::transaction(function () use ($actor, $versions, $riderId): int {
            $admin = $this->admin($actor);
            $rider = $this->rider($admin, $riderId);
            /** @var Collection<int, Order> $orders */
            $orders = Order::query()->whereIn('slug', array_keys($versions))->orderBy('id')->lockForUpdate()->get();
            $problems = [];
            if ($orders->count() !== count($versions)) {
                $problems[] = 'Uno degli ordini selezionati non esiste più.';
            }
            foreach ($orders as $order) {
                if (! $order->usesLogistics() || $order->custody !== Custody::Warehouse || ! $order->isOpen()) {
                    $problems[] = $order->reference.': non è più in magazzino in attesa di spedizione.';
                } elseif ($order->version !== $versions[$order->slug]) {
                    $problems[] = $order->reference.': è stato aggiornato nel frattempo.';
                }
            }
            if ($problems !== []) {
                throw ValidationException::withMessages(['orders' => ['Nessun ordine è stato assegnato.', ...$problems]]);
            }
            $previousRiders = $orders->pluck('delivery_rider_id', 'id');
            $assigned = $orders->filter(fn (Order $order): bool => $this->delivery($admin, $order, $rider, null, notify: false));
            foreach ($assigned as $order) {
                $this->notify->handle($order, 'Pacco da prendere dal magazzino', $admin->id, $rider->id, refreshRiders: [$previousRiders[$order->id]]);
            }

            return $assigned->count();
        }, 3);
    }

    /** L'ordine è già bloccato dal chiamante (accettazione o assegnazione). */
    public function initial(User $admin, Order $order, User $pickup, ?User $delivery): void
    {
        $before = RecordLogisticsEvent::snapshot($order);
        $order->pickup_rider_id = $pickup->id;
        $order->delivery_rider_id = $delivery?->id;
        $order->rider_id = $pickup->id;
        $order->custody = Custody::Sender;
        $this->history->handle($order, $admin, LogisticsEventType::PickupAssigned, $before, $pickup->id);
        if ($delivery) {
            $this->history->handle($order, $admin, LogisticsEventType::DeliveryAssigned, $before, $delivery->id);
        }
    }

    private function pickup(User $admin, Order $order, ?User $rider, ?string $reason): void
    {
        if (! $rider) {
            throw ValidationException::withMessages(['pickup_rider_id' => 'Il Rider di ritiro è obbligatorio.']);
        }
        if (! $order->pickupRiderReassignable()) {
            throw ValidationException::withMessages(['pickup_rider_id' => 'Il pacco è già stato ritirato: il Rider di ritiro resta nello storico e non si cambia.']);
        }
        if ($order->pickup_rider_id === $rider->id && $order->rider_id === $rider->id) {
            return;
        }
        $previous = $order->pickup_rider_id;
        $before = RecordLogisticsEvent::snapshot($order);
        $auditBefore = $order->only(['rider_id', 'pickup_rider_id', 'delivery_rider_id', 'assigned_by', 'assigned_at']);
        $order->pickup_rider_id = $rider->id;
        $order->rider_id = $rider->id;
        $this->save($admin, $order, $auditBefore);
        $this->history->handle($order, $admin, $previous ? LogisticsEventType::PickupReassigned : LogisticsEventType::PickupAssigned, $before, $rider->id, $previous, $reason);
        $this->notify->handle($order, 'Ritiro assegnato', $admin->id, $rider->id, refreshRiders: [$previous]);
    }

    private function delivery(User $admin, Order $order, ?User $rider, ?string $reason, bool $notify = true): bool
    {
        if (! $order->isOpen()) {
            throw ValidationException::withMessages(['delivery_rider_id' => $order->status === OrderStatus::Received
                ? 'Assegna i Rider accettando l’ordine.' : 'L’ordine è chiuso: le assegnazioni restano nello storico.']);
        }
        $dispatched = $order->dispatched_at !== null && $order->custody === Custody::Rider;
        if ($dispatched && ! $rider) {
            throw ValidationException::withMessages(['delivery_rider_id' => 'Il pacco è in viaggio: scegli il Rider che lo prende in carico.']);
        }
        if ($order->delivery_rider_id === $rider?->id) {
            return false;
        }
        if ($dispatched && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Indica il motivo della sostituzione: il pacco è già in viaggio.']);
        }
        $previous = $order->delivery_rider_id;
        $operating = $order->rider_id;
        $before = RecordLogisticsEvent::snapshot($order);
        $auditBefore = $order->only(['rider_id', 'pickup_rider_id', 'delivery_rider_id', 'assigned_by', 'assigned_at']);
        $order->delivery_rider_id = $rider?->id;
        if ($dispatched) {
            // Finché il nuovo Rider non conferma di avere il pacco nessuno può far avanzare l'ordine.
            $order->rider_id = $order->custody_rider_id === $rider->id ? $rider->id : null;
        }
        $this->save($admin, $order, $auditBefore);
        $type = match (true) {
            $rider === null => LogisticsEventType::DeliveryReleased,
            $previous === null => LogisticsEventType::DeliveryAssigned,
            default => LogisticsEventType::DeliveryReassigned,
        };
        $this->history->handle($order, $admin, $type, $before, $rider?->id, $previous, $reason);
        if ($notify) {
            $awaiting = $order->awaitingCollection();
            $this->notify->handle($order, $order->custody === Custody::Warehouse ? 'Pacco da prendere dal magazzino' : 'Pacco da prendere in carico', $admin->id, $awaiting ? $rider?->id : null, refreshRiders: [$previous, $operating, $rider?->id]);
        }

        return true;
    }

    /** @param array<string, mixed> $auditBefore */
    private function save(User $admin, Order $order, array $auditBefore): void
    {
        $order->assigned_by = $admin->id;
        $order->assigned_at = now();
        $order->version++;
        $order->save();
        $this->audit->handle($admin, $order, 'rider.assigned', $auditBefore, $order->only(array_keys($auditBefore)));
    }

    private function admin(User $actor): User
    {
        $admin = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless($admin->is_active && $admin->role === UserRole::Admin, 403);

        return $admin;
    }

    private function rider(User $admin, ?int $riderId): ?User
    {
        if ($riderId === null) {
            return null;
        }
        $rider = app(OperationalAssignees::class)->query($admin)->lockForUpdate()->find($riderId);
        if (! $rider) {
            throw ValidationException::withMessages(['rider_id' => 'Il Rider scelto non è più attivo o disponibile. Ricarica la pagina.']);
        }

        return $rider;
    }
}
