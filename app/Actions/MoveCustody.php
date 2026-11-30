<?php

namespace App\Actions;

use App\Custody;
use App\LogisticsEventType;
use App\Models\LogisticsEvent;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Support\OrderPrice;
use App\Support\RiderOperations;
use App\UserRole;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Passaggi fisici del pacco: deposito in magazzino e presa in carico. Ripetere un'operazione già registrata dallo
 * stesso operatore (doppio clic, connessione interrotta) non crea un secondo passaggio.
 */
class MoveCustody
{
    public function __construct(private RecordLogisticsEvent $history, private NotifyLogistics $internal, private NotifyOrderParticipants $participants, private OrderPrice $price) {}

    public function deposit(User $actor, Order $order, int $version, ?string $reason = null): Order
    {
        return DB::transaction(function () use ($actor, $order, $version, $reason): Order {
            $actor = $this->operator($actor);
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($this->repeated($locked, $actor, Custody::Warehouse, [LogisticsEventType::Deposited, LogisticsEventType::ReturnedToWarehouse])) {
                return $locked;
            }
            Gate::forUser($actor)->authorize('update', $locked);
            if ($locked->version !== $version || ! $locked->depositable() || ($actor->role !== UserRole::Admin && $locked->custody_rider_id !== $actor->id)) {
                throw ValidationException::withMessages(['status' => 'L’ordine è cambiato o il deposito non è consentito. Ricarica la pagina.']);
            }
            $returning = $locked->dispatched_at !== null;
            if ($returning && blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'Indica il motivo del rientro in magazzino.']);
            }
            $before = RecordLogisticsEvent::snapshot($locked);
            $carrier = $locked->custody_rider_id;
            $locked->custody = Custody::Warehouse;
            $locked->custody_rider_id = null;
            $locked->rider_id = null;
            $locked->warehoused_at = now();
            $locked->dispatched_at = null;
            $locked->version++;
            $locked->save();
            $this->history->handle($locked, $actor, $returning ? LogisticsEventType::ReturnedToWarehouse : LogisticsEventType::Deposited, $before, $carrier, reason: $reason);
            $assigned = $locked->delivery_rider_id;
            $this->internal->handle($locked, $assigned ? 'Pacco da prendere dal magazzino' : 'Pacco in magazzino da assegnare', $actor->id, $assigned, administration: $assigned === null, refreshRiders: [$carrier]);

            return $locked;
        }, 3);
    }

    public function collect(User $actor, Order $order, int $version): Order
    {
        return DB::transaction(fn (): Order => $this->take($this->operator($actor), Order::query()->lockForUpdate()->findOrFail($order->id), $version), 3);
    }

    /**
     * Presa in carico di più pacchi dal magazzino: un evento distinto per ogni ordine, tutti o nessuno.
     *
     * @param  array<string, int>  $versions
     */
    public function collectMany(User $actor, array $versions): int
    {
        return DB::transaction(function () use ($actor, $versions): int {
            $actor = $this->operator($actor);
            /** @var Collection<int, Order> $orders */
            $orders = Order::query()->whereIn('slug', array_keys($versions))->orderBy('id')->lockForUpdate()->get();
            if ($orders->count() !== count($versions) || $orders->contains(fn (Order $order): bool => $order->delivery_rider_id !== $actor->id)) {
                throw ValidationException::withMessages(['orders' => 'Un pacco selezionato non è più assegnato a te. Nessuna presa in carico registrata: ricarica la pagina.']);
            }
            foreach ($orders as $order) {
                $this->take($actor, $order, $versions[$order->slug]);
            }

            return $orders->count();
        }, 3);
    }

    private function take(User $actor, Order $order, int $version): Order
    {
        if ($order->custody_rider_id === $order->delivery_rider_id && $this->repeated($order, $actor, Custody::Rider, [LogisticsEventType::Collected, LogisticsEventType::Transferred])) {
            return $order;
        }
        Gate::forUser($actor)->authorize('collect', $order);
        if ($order->version !== $version || ! $order->awaitingCollection()) {
            throw ValidationException::withMessages(['status' => 'L’ordine è cambiato o la presa in carico non è consentita. Ricarica la pagina.']);
        }
        $rider = User::query()->lockForUpdate()->findOrFail($order->delivery_rider_id);
        if (! $rider->is_active) {
            throw ValidationException::withMessages(['status' => 'Il Rider di spedizione non è più attivo: assegnane un altro.']);
        }
        $this->price->assertApproved($order, allowUnpricedLegacy: true);
        $before = RecordLogisticsEvent::snapshot($order);
        $previous = $order->custody_rider_id;
        $fromWarehouse = $order->custody === Custody::Warehouse;
        // Dal magazzino si riparte sempre «In transito»; il passaggio tra Rider riprende dalla fase raggiunta.
        $departing = ! in_array($order->status, $fromWarehouse ? [OrderStatus::InTransit] : [OrderStatus::InTransit, OrderStatus::OutForDelivery], true);
        $order->custody = Custody::Rider;
        $order->custody_rider_id = $rider->id;
        $order->rider_id = $rider->id;
        $order->dispatched_at = now();
        if ($departing) {
            $order->status = OrderStatus::InTransit;
        }
        $order->version++;
        $order->save();
        $this->history->handle($order, $actor, $fromWarehouse ? LogisticsEventType::Collected : LogisticsEventType::Transferred, $before, $rider->id, $previous);
        if ($departing) {
            // Il cliente vede soltanto il passaggio «In transito»: il prelievo dal magazzino resta interno.
            $order->events()->create(['rider_id' => $rider->id, 'operational_zone' => app(RiderOperations::class)->zone($order), 'user_id' => $actor->id, 'status' => $order->status]);
            $this->participants->handle($order, $order->status->label(), $actor->id);
        } else {
            $this->internal->handle($order, 'Pacco preso in carico', $actor->id, $actor->id === $rider->id ? null : $rider->id, refreshRiders: [$previous, $rider->id]);
        }

        return $order;
    }

    private function operator(User $actor): User
    {
        $operator = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless($operator->is_active && $operator->isStaff() && ($operator->role === UserRole::Admin || $operator->email_verified_at !== null), 403);

        return $operator;
    }

    /** @param list<LogisticsEventType> $types */
    private function repeated(Order $order, User $actor, Custody $custody, array $types): bool
    {
        if ($order->custody !== $custody) {
            return false;
        }
        $last = LogisticsEvent::query()->where('order_id', $order->id)->whereIn('type', LogisticsEventType::movements())->latest('id')->first();

        return $last !== null && $last->actor_id === $actor->id && in_array($last->type, $types, true) && $last->created_at->greaterThan(now()->subMinutes(10));
    }
}
