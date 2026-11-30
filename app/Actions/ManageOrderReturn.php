<?php

namespace App\Actions;

use App\Custody;
use App\LogisticsEventType;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\OrderReturnState;
use App\Support\OperationalAssignees;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restituzione fisica di un pacco annullato dopo il ritiro. È distinta dall'annullamento commerciale e dalla consegna:
 * non crea ordini, tariffe, incassi o rimborsi.
 */
class ManageOrderReturn
{
    public function __construct(private RecordLogisticsEvent $history, private NotifyLogistics $notify) {}

    /** L'ordine è già bloccato e annullato dal chiamante. @param 'store'|'recipient'|'other' $cause */
    public function open(User $admin, Order $order, string $cause, string $reason, array $before): void
    {
        OrderReturn::create(['order_id' => $order->id, 'cause' => $cause, 'reason' => mb_substr($reason, 0, 500), 'requested_by' => $admin->id]);
        $this->history->handle($order, $admin, LogisticsEventType::ReturnRequested, $before, $order->custody_rider_id, reason: OrderReturn::Causes[$cause].': '.$reason);
    }

    public function assign(User $actor, OrderReturn $return, int $riderId, int $version): void
    {
        $this->change($actor, $return, $version, adminOnly: true, change: function (User $admin, OrderReturn $locked, Order $order) use ($riderId): void {
            $this->ensure($locked->state !== OrderReturnState::Completed);
            $rider = app(OperationalAssignees::class)->query($admin)->lockForUpdate()->find($riderId);
            if (! $rider) {
                throw ValidationException::withMessages(['rider_id' => 'Seleziona una persona attiva e disponibile.']);
            }
            if ($locked->rider_id === $rider->id) {
                return;
            }
            $before = RecordLogisticsEvent::snapshot($order);
            $previous = $locked->rider_id;
            $locked->rider_id = $rider->id;
            $locked->assigned_at = now();
            $holder = $order->custody === Custody::Rider && $order->custody_rider_id === $rider->id;
            $locked->state = $holder ? OrderReturnState::Collected : OrderReturnState::Assigned;
            $locked->collected_at = $holder ? now() : null;
            $this->history->handle($order, $admin, LogisticsEventType::ReturnAssigned, $before, $rider->id, $previous);
            $this->notify->handle($order, 'Restituzione assegnata', $admin->id, refreshRiders: [$previous, $rider->id]);
        });
    }

    public function collect(User $actor, OrderReturn $return, int $version): void
    {
        $this->change($actor, $return, $version, adminOnly: false, change: function (User $operator, OrderReturn $locked, Order $order): void {
            if ($locked->state === OrderReturnState::Collected && $order->custody_rider_id === $locked->rider_id) {
                return;
            }
            $this->ensure($locked->state === OrderReturnState::Assigned);
            $before = RecordLogisticsEvent::snapshot($order);
            $previous = $order->custody_rider_id;
            $order->custody = Custody::Rider;
            $order->custody_rider_id = $locked->rider_id;
            $locked->state = OrderReturnState::Collected;
            $locked->collected_at = now();
            $this->history->handle($order, $operator, LogisticsEventType::ReturnCollected, $before, $locked->rider_id, $previous);
            $this->notify->handle($order, 'Pacco preso per la restituzione', $operator->id, refreshRiders: [$previous, $locked->rider_id]);
        });
    }

    public function complete(User $actor, OrderReturn $return, int $version): void
    {
        $this->change($actor, $return, $version, adminOnly: false, change: function (User $operator, OrderReturn $locked, Order $order): void {
            if ($locked->state === OrderReturnState::Completed) {
                return;
            }
            $this->ensure($locked->state === OrderReturnState::Collected && $order->custody === Custody::Rider && $order->custody_rider_id === $locked->rider_id);
            $before = RecordLogisticsEvent::snapshot($order);
            $order->custody = Custody::Returned;
            $order->custody_rider_id = null;
            $locked->state = OrderReturnState::Completed;
            $locked->completed_at = now();
            $locked->completed_by = $operator->id;
            $this->history->handle($order, $operator, LogisticsEventType::ReturnCompleted, $before, $locked->rider_id);
            $this->notify->handle($order, 'Pacco restituito al mittente', $operator->id, administration: true, refreshRiders: [$locked->rider_id]);
        });
    }

    /** Il pacco annullato era ancora con un Rider: l'Admin registra che è rientrato in magazzino. */
    public function deposit(User $actor, OrderReturn $return, int $version): void
    {
        $this->change($actor, $return, $version, adminOnly: true, change: function (User $admin, OrderReturn $locked, Order $order): void {
            if ($order->custody === Custody::Warehouse) {
                return;
            }
            $this->ensure($order->custody === Custody::Rider);
            $before = RecordLogisticsEvent::snapshot($order);
            $previous = $order->custody_rider_id;
            $order->custody = Custody::Warehouse;
            $order->custody_rider_id = null;
            $order->warehoused_at = now();
            $locked->state = $locked->rider_id ? OrderReturnState::Assigned : OrderReturnState::Pending;
            $locked->collected_at = null;
            $this->history->handle($order, $admin, LogisticsEventType::ReturnedToWarehouse, $before, $previous);
            $this->notify->handle($order, 'Pacco rientrato in magazzino', $admin->id, refreshRiders: [$previous, $locked->rider_id]);
        });
    }

    /** @param callable(User, OrderReturn, Order): void $change */
    private function change(User $actor, OrderReturn $return, int $version, bool $adminOnly, callable $change): void
    {
        DB::transaction(function () use ($actor, $return, $version, $adminOnly, $change): void {
            $operator = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($operator->is_active && $operator->isStaff(), 403);
            $order = Order::query()->lockForUpdate()->findOrFail($return->order_id);
            $locked = OrderReturn::query()->lockForUpdate()->findOrFail($return->id);
            abort_unless($operator->role === UserRole::Admin || (! $adminOnly && $operator->email_verified_at !== null && $locked->rider_id === $operator->id), 404);
            $change($operator, $locked, $order);
            if ($locked->isDirty() || $order->isDirty()) {
                $this->ensure($locked->version === $version);
                $locked->version++;
                $locked->save();
                $order->version++;
                $order->save();
            }
        }, 3);
    }

    private function ensure(bool $condition): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['return' => 'La restituzione è cambiata o l’operazione non è consentita. Ricarica la pagina.']);
        }
    }
}
