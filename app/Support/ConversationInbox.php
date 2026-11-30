<?php

namespace App\Support;

use App\Models\Order;
use App\Models\OrderMessage;
use App\OrderStatus;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Elenco delle conversazioni condiviso da gestionale e portale: compaiono solo gli ordini con almeno un messaggio,
 * dal più recente scambio, senza caricare gli altri ordini dell'account.
 */
class ConversationInbox
{
    /**
     * @param  Builder<Order>  $orders  ordini che l'account può vedere, già filtrati
     * @param  bool  $staff  true se legge lo staff: per lui sono «da leggere» i messaggi del cliente, altrimenti quelli del team
     * @param  Closure(Builder<Order>): Builder<Order>  $hydrate  relazioni e aggregati per gli ordini della pagina mostrata
     * @param  'all'|'unread'|'open'|'closed'  $filter
     * @return LengthAwarePaginator<int, Order>
     */
    public function paginate(Builder $orders, bool $staff, Closure $hydrate, int $perPage, string $pageName = 'page', string $filter = 'all'): LengthAwarePaginator
    {
        $unread = 'CASE WHEN user_id IS '.($staff ? '' : 'NOT ').'NULL AND read_at IS NULL THEN 1 ELSE 0 END';
        // Un solo aggregato sui messaggi (servito dall'indice order_id, created_at) invece di sottoquery per ogni ordine.
        $conversations = OrderMessage::query()->toBase()->select('order_id')
            ->selectRaw("MAX(created_at) AS messages_max_created_at, COUNT(*) AS messages_count, CAST(SUM({$unread}) AS UNSIGNED) AS unread_count")
            // Per cliente e Rider l'aggregato si limita ai loro ordini; per l'Admin senza filtri coincide con tutti.
            ->when($orders->getQuery()->wheres !== [], fn ($query) => $query->whereIn('order_id', (clone $orders)->select('orders.id')))
            ->when($filter === 'unread', fn ($query) => $query->havingRaw("SUM({$unread}) > 0"))
            ->groupBy('order_id');

        $closedBefore = now()->subMinutes(Order::ConversationGraceMinutes);
        // Si ordinano solo gli identificativi; gli ordini completi si caricano per la pagina visualizzata.
        $page = (clone $orders)->joinSub($conversations, 'conversations', 'conversations.order_id', '=', 'orders.id')
            // Stessa regola di Order::acceptsMessages: qui ogni ordine ha già dei messaggi, conta solo l'ora di consegna.
            ->when($filter === 'open', fn ($query) => $query->where(fn ($open) => $open->where('orders.status', '!=', OrderStatus::Delivered)->orWhere('orders.delivered_at', '>', $closedBefore)))
            ->when($filter === 'closed', fn ($query) => $query->where('orders.status', OrderStatus::Delivered)->where(fn ($closed) => $closed->whereNull('orders.delivered_at')->orWhere('orders.delivered_at', '<=', $closedBefore)))
            ->select('orders.id', 'conversations.messages_max_created_at', 'conversations.messages_count', 'conversations.unread_count')
            ->orderByDesc('conversations.messages_max_created_at')->orderByDesc('orders.id')
            ->paginate($perPage, ['*'], $pageName)->withQueryString();
        $loaded = $hydrate(Order::query()->whereKey($page->getCollection()->modelKeys()))->get()->keyBy('id');

        return $page->setCollection($page->getCollection()->map(fn (Order $row): Order => $loaded[$row->id]->setRawAttributes([
            ...$loaded[$row->id]->getAttributes(),
            'messages_max_created_at' => $row->messages_max_created_at,
            'messages_count' => (int) $row->messages_count,
            'unread_count' => (int) $row->unread_count,
        ], true)));
    }
}
