<?php

namespace App\Actions;

use App\Events\WorkspaceUpdated;
use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderActivity;
use App\UserRole;

/**
 * Avvisi interni di assegnazione e custodia: mai al cliente, mai email. Chi ha eseguito l'operazione non viene avvisato.
 */
class NotifyLogistics
{
    /** @param list<int|null> $refreshRiders Rider le cui pagine vanno aggiornate anche se non vedono più l'ordine. */
    public function handle(Order $order, string $title, ?int $actorId, ?int $riderId = null, bool $administration = false, array $refreshRiders = []): void
    {
        WorkspaceUpdated::dispatch($order->id, 'logistics', array_values(array_unique(array_filter([$riderId, ...$refreshRiders]))));
        if ($riderId === null && ! $administration) {
            return;
        }
        User::query()->where('is_active', true)->where('notify_orders', true)->when($actorId, fn ($users) => $users->where('id', '!=', $actorId))
            ->where(fn ($users) => $users->where('id', $riderId)->when($administration, fn ($query) => $query->orWhere('role', UserRole::Admin)))
            ->each(function (User $user) use ($order, $title): void {
                if ($user->can('view', $order)) {
                    $user->notify(new OrderActivity($order->id, $order->reference, $title, false, $order->displayName()));
                }
            });
    }
}
