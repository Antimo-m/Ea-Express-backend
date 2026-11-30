<?php

namespace App\Actions;

use App\LogisticsEventType;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\OrderReturnState;
use App\Support\RiderWorkload;

/**
 * Libera i compiti ancora aperti di un Rider che viene eliminato. Operazioni concluse, storico, incassi e custodia
 * registrata restano come sono: un pacco nelle sue mani va recuperato, non risulta rientrato in magazzino.
 * Il chiamante possiede la transazione e ha già bloccato l'account.
 */
class ReleaseRiderAssignments
{
    public function __construct(private RiderWorkload $workload, private RecordLogisticsEvent $history, private RecordEconomicAudit $audit, private NotifyLogistics $notify) {}

    public function handle(User $admin, User $rider): void
    {
        $reason = 'Account del Rider eliminato.';
        $ids = $this->workload->pickups($rider->id)->pluck('id')
            ->merge($this->workload->deliveries($rider->id)->pluck('id'))
            ->merge($this->workload->held($rider->id)->pluck('id'))
            ->merge($this->workload->legacy($rider->id)->pluck('id'))
            ->merge($this->workload->returns($rider->id)->pluck('order_id'))->unique()->sort()->values();
        foreach ($ids->chunk(200) as $chunk) {
            foreach (Order::query()->whereKey($chunk->all())->orderBy('id')->lockForUpdate()->get() as $order) {
                $this->release($admin, $rider, $order, $reason);
            }
        }
    }

    private function release(User $admin, User $rider, Order $order, string $reason): void
    {
        $before = RecordLogisticsEvent::snapshot($order);
        $auditBefore = $order->only(['rider_id', 'pickup_rider_id', 'delivery_rider_id']);
        $events = [];
        if ($order->isOpen()) {
            if ($order->usesLogistics() && $order->picked_up_at === null && $order->pickup_rider_id === $rider->id) {
                $order->pickup_rider_id = null;
                $events[] = LogisticsEventType::PickupReleased;
            }
            if ($order->usesLogistics() && $order->delivery_rider_id === $rider->id) {
                $order->delivery_rider_id = null;
                $events[] = LogisticsEventType::DeliveryReleased;
            }
            if ($order->rider_id === $rider->id) {
                $order->rider_id = null;
            }
        }
        if ($order->usesLogistics() && $order->custody_rider_id === $rider->id) {
            $events[] = LogisticsEventType::RecoveryRequired;
        }
        $return = OrderReturn::query()->open()->where('order_id', $order->id)->where('rider_id', $rider->id)->lockForUpdate()->first();
        if ($return) {
            $return->rider_id = null;
            $return->assigned_at = null;
            $return->collected_at = null;
            $return->state = OrderReturnState::Pending;
            $return->version++;
            $return->save();
            $events[] = LogisticsEventType::ReturnReleased;
        }
        if ($order->isDirty() || $return) {
            $order->version++;
            $order->save();
            $this->audit->handle($admin, $order, 'rider.released', $auditBefore, $order->only(array_keys($auditBefore)));
        }
        foreach ($events as $type) {
            $this->history->handle($order, $admin, $type, $before, null, $rider->id, $reason);
        }
        $this->notify->handle($order, 'Assegnazione da completare', $admin->id);
    }
}
