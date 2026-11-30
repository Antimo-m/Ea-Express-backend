<?php

namespace App\Events;

use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

class WorkspaceUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public string $eventId;

    public int $tries = 5;

    public array $backoff = [1, 3, 10, 30];

    /** @param list<int> $riderIds Rider da aggiornare anche se non operano (o non operano più) sull'ordine: nessun dato nell'avviso. */
    public function __construct(public int $orderId, public string $kind, public array $riderIds = [])
    {
        $this->eventId = (string) Str::uuid();
    }

    public function broadcastOn(): array
    {
        $order = Order::find($this->orderId);
        if (! $order) {
            return [];
        }

        if ($this->kind === 'accounting') {
            return User::where('is_active', true)->where('role', UserRole::Admin)->pluck('slug')
                ->map(fn (string $id) => new PrivateChannel('staff.'.$id))->all();
        }

        if ($this->kind === 'logistics') {
            // Assegnazioni e custodia sono interne: il cliente e il tracking pubblico non ricevono nulla.
            return User::where('is_active', true)->where(fn ($users) => $users->where('role', UserRole::Admin)
                ->orWhere(fn ($riders) => $riders->where('role', UserRole::Rider)->whereIn('id', array_filter([...$this->riderIds, $order->rider_id, $order->delivery_rider_id]))))
                ->pluck('slug')->map(fn (string $slug) => new PrivateChannel('staff.'.$slug))->all();
        }

        $channels = User::where('is_active', true)->where(function ($query) use ($order): void {
            $query->where('role', UserRole::Admin)
                ->orWhere(fn ($customer) => $customer->where('role', UserRole::Customer)->where('id', $order->customer_id));
            if (! in_array($order->status, [OrderStatus::Received, OrderStatus::Rejected], true)) {
                $riderIds = [$order->rider_id];
                if ($this->kind === 'order' && $order->usesLogistics()) {
                    $riderIds[] = $order->delivery_rider_id;
                }
                $query->orWhere(fn ($rider) => $rider->where('role', UserRole::Rider)->whereIn('id', array_filter($riderIds)));
            }
        })->get(['id', 'slug', 'role'])->map(fn (User $user) => new PrivateChannel(($user->role === UserRole::Customer ? 'customer.' : 'staff.').$user->slug))->all();
        if ($this->kind === 'order' && $order->tracking_started_at) {
            $channels[] = new PrivateChannel('tracking.'.hash('sha256', $order->tracking_token));
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'workspace.updated';
    }

    public function broadcastWith(): array
    {
        if (in_array($this->kind, ['order', 'logistics'], true)) {
            return ['event_id' => $this->eventId, 'kind' => $this->kind];
        }

        return ['event_id' => $this->eventId, 'order_slug' => Order::whereKey($this->orderId)->value('slug'), 'kind' => $this->kind];
    }
}
