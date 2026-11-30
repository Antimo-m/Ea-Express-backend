<?php

namespace App\Actions;

use App\Events\WorkspaceUpdated;
use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderActivity;
use App\OrderStatus;
use App\UserRole;

class NotifyOrderParticipants
{
    public function handle(Order $order, string $title, ?int $actorId, bool $message = false, bool $requiresAdministration = false): void
    {
        $requiresAdministration = $requiresAdministration || $order->rider_id === null || ($message && $order->respondingRider() === null) || (! $message && in_array($order->status, [
            OrderStatus::Received, OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue, OrderStatus::Rescheduled, OrderStatus::Cancelled,
        ], true));
        WorkspaceUpdated::dispatch($order->id, $message ? 'messages' : 'order');
        if ($order->customer_id && $order->customer_id !== $actorId) {
            $customer = User::whereKey($order->customer_id)->where('role', UserRole::Customer)->where('is_active', true)->where($message ? 'notify_messages' : 'notify_orders', true)->first();
            $customer?->notify(new OrderActivity($order->id, $order->reference, $title, $message, $order->displayName()));
        }
        $recipients = User::query()->where('is_active', true)->whereIn('role', [UserRole::Admin, UserRole::Rider])->where($message ? 'notify_messages' : 'notify_orders', true);
        if ($actorId !== null) {
            $recipients->where('id', '!=', $actorId);
        }
        $recipients->where(function ($query) use ($order, $requiresAdministration): void {
            $query->where('id', $order->rider_id);
            if ($requiresAdministration) {
                $query->orWhere('role', UserRole::Admin);
            }
        });
        $recipients->each(function (User $user) use ($order, $title, $message) {
            if ($user->can('view', $order)) {
                $user->notify(new OrderActivity($order->id, $order->reference, $title, $message, $order->displayName()));
            }
        });
    }
}
