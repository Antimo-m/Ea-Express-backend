<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;

/**
 * Minimizzazione dei dati: il Rider incaricato del solo ritiro porta il pacco in magazzino e non riceve i dati del
 * destinatario. Si applica sul server, prima che l'ordine raggiunga una pagina o una risposta JSON.
 */
class RecipientPrivacy
{
    public static function apply(Order $order, User $user): Order
    {
        return $order->recipientVisibleTo($user) ? $order : $order->maskRecipient();
    }

    /** @param iterable<Order> $orders */
    public static function applyAll(iterable $orders, User $user): void
    {
        foreach ($orders as $order) {
            self::apply($order, $user);
        }
    }
}
