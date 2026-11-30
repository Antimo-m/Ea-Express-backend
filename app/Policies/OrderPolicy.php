<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Auth\Access\Response;

class OrderPolicy
{
    public function view(User $user, Order $order): Response
    {
        return Order::visibleTo($user)->whereKey($order->id)->exists() ? Response::allow() : Response::denyAsNotFound();
    }

    /** Solo il Rider di spedizione incaricato (o l'Admin) conferma di avere preso il pacco; per gli altri l'ordine non esiste. */
    public function collect(User $user, Order $order): Response
    {
        $allowed = $user->is_active && $order->usesLogistics() && ($user->role === UserRole::Admin
            || ($user->role === UserRole::Rider && $user->email_verified_at !== null && $order->delivery_rider_id === $user->id && $order->awaitingCollection()));

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Chat con il cliente. L'Admin legge ogni conversazione, ma risponde (e fa risultare letti i messaggi) solo se ritira
     * o consegna lui, oppure se in questo momento nessun Rider può rispondere.
     */
    public function converse(User $user, Order $order): bool
    {
        if ($user->role !== UserRole::Admin) {
            return $this->update($user, $order);
        }

        return $user->is_active && (in_array($user->id, [$order->rider_id, $order->pickup_rider_id, $order->delivery_rider_id], true) || $order->respondingRider() === null);
    }

    public function update(User $user, Order $order): bool
    {
        return $user->is_active && ($user->role === UserRole::Admin || ($user->role === UserRole::Rider && $user->email_verified_at && $order->rider_id === $user->id && ! in_array($order->status, [OrderStatus::Received, OrderStatus::Rejected], true)));
    }
}
