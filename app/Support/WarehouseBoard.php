<?php

namespace App\Support;

use App\Custody;
use App\LogisticsEventType;
use App\Models\LogisticsEvent;
use App\Models\Order;
use App\OrderReturnState;
use App\OrderStatus;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pagina Magazzino: pacchi fisicamente presenti, operazioni della giornata e restituzioni.
 *
 * - Oggi e giorni futuri: presenza letta dalla custodia attuale (un pacco resta finché non viene preso in carico).
 * - Giorni passati: presenza a fine giornata ricostruita dall'ultimo spostamento registrato fino a quel momento.
 */
class WarehouseBoard
{
    /** Ore di permanenza oltre le quali un pacco in attesa viene evidenziato. */
    public const int LateAfterHours = 48;

    /** @return array{present: int, unassigned: int, assigned: int, returns: int, recover: int, scheduled_today: int} */
    public function summary(): array
    {
        $closed = "'".implode("','", OrderStatus::closed())."'";
        $row = Order::query()->inWarehouse()->toBase()->selectRaw("COUNT(*) AS present,
            COALESCE(SUM(CASE WHEN status NOT IN ({$closed}) AND delivery_rider_id IS NULL THEN 1 ELSE 0 END), 0) AS unassigned,
            COALESCE(SUM(CASE WHEN status NOT IN ({$closed}) AND delivery_rider_id IS NOT NULL THEN 1 ELSE 0 END), 0) AS assigned,
            COALESCE(SUM(CASE WHEN status IN ({$closed}) THEN 1 ELSE 0 END), 0) AS returns")->first();
        [$from, $to] = $this->range(now('Europe/Rome')->startOfDay());

        return [
            'present' => (int) $row->present, 'unassigned' => (int) $row->unassigned, 'assigned' => (int) $row->assigned, 'returns' => (int) $row->returns,
            'recover' => Order::query()->toRecover()->count(),
            'scheduled_today' => Order::query()->inWarehouse()->whereBetween('estimated_at', [$from, $to])->count(),
        ];
    }

    /** @return Builder<Order> Pacchi presenti nella giornata, dal più vecchio. */
    public function present(Carbon $day): Builder
    {
        $today = now('Europe/Rome')->startOfDay();
        if ($day->greaterThanOrEqualTo($today)) {
            return Order::query()->inWarehouse();
        }
        $end = $day->copy()->endOfDay()->utc();
        $latest = DB::table('logistics_events')->selectRaw('order_id, MAX(id) AS event_id')->where('created_at', '<=', $end)
            ->whereIn('type', array_column(LogisticsEventType::movements(), 'value'))->groupBy('order_id');
        $presentIds = DB::query()->fromSub($latest, 'latest')->join('logistics_events AS event', 'event.id', '=', 'latest.event_id')
            ->where('event.custody_after', Custody::Warehouse->value)->select('event.order_id');

        return Order::query()->whereIn('orders.id', $presentIds);
    }

    /** @param array<string, mixed> $filters @return Builder<Order> */
    public function filter(Builder $query, array $filters): Builder
    {
        $like = fn (string $value): string => '%'.addcslashes($value, '%_\\').'%';

        return $query
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($match) => $match->where('reference', 'like', $like($term))->orWhere('store_name', 'like', $like($term))
                ->orWhereHas('customer', fn ($account) => $account->where('name', 'like', $like($term)))))
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
            ->when($filters['city'] ?? null, fn ($q, $city) => $q->where('delivery_city', 'like', $like($city)))
            ->when($filters['postal_code'] ?? null, fn ($q, $code) => $q->where('delivery_postal_code', 'like', addcslashes($code, '%_\\').'%'))
            ->when($filters['pickup_rider_id'] ?? null, fn ($q, $id) => $q->where('pickup_rider_id', $id))
            ->when($filters['delivery_rider_id'] ?? null, fn ($q, $id) => $q->where('delivery_rider_id', $id))
            ->when($filters['urgency'] ?? null, fn ($q, $urgency) => $q->where('urgency', $urgency))
            ->when($filters['deposited'] ?? null, fn ($q, $date) => $q->whereBetween('warehoused_at', $this->range(Carbon::createFromFormat('!Y-m-d', $date, 'Europe/Rome'))))
            ->when($filters['scheduled'] ?? null, fn ($q, $date) => $q->whereBetween('estimated_at', $this->range(Carbon::createFromFormat('!Y-m-d', $date, 'Europe/Rome'))))
            ->when($filters['late'] ?? null, fn ($q) => $q->where('warehoused_at', '<', now()->subHours(self::LateAfterHours)))
            ->when(($filters['assignment'] ?? null) === 'assigned', fn ($q) => $q->whereNotIn('status', OrderStatus::closed())->whereNotNull('delivery_rider_id'))
            ->when(($filters['assignment'] ?? null) === 'missing', fn ($q) => $q->whereNotIn('status', OrderStatus::closed())->whereNull('delivery_rider_id'))
            ->when(($filters['assignment'] ?? null) === 'returns', fn ($q) => $q->whereIn('status', OrderStatus::closed()));
    }

    /** @return LengthAwarePaginator<int, Order> */
    public function page(Builder $query): LengthAwarePaginator
    {
        return $query->withDisplayIdentity()->withRiders()->with(['orderReturn.rider:id,slug,name', 'custodyRider:id,slug,name,closed_at'])
            ->orderByRaw("CASE WHEN urgency = 'urgent' THEN 0 ELSE 1 END")->orderBy('warehoused_at')->orderBy('orders.id')
            ->paginate(20)->withQueryString();
    }

    /** @return LengthAwarePaginator<int, LogisticsEvent> Spostamenti registrati nella giornata. */
    public function movements(Carbon $day): LengthAwarePaginator
    {
        return LogisticsEvent::query()->whereIn('type', [LogisticsEventType::Deposited, LogisticsEventType::ReturnedToWarehouse, LogisticsEventType::Collected, LogisticsEventType::ReturnCollected])
            ->whereBetween('created_at', $this->range($day))
            ->with(['order' => fn ($order) => $order->select(['id', 'slug', 'reference', 'customer_id', 'created_by', 'store_name', 'delivery_city', 'delivery_postal_code'])->withDisplayIdentity(), 'rider:id,slug,name', 'actor:id,slug,name'])
            ->latest('id')->paginate(10, ['*'], 'movements_page')->withQueryString();
    }

    /** @return Builder<Order> Consegne programmate per un giorno futuro, già presenti in magazzino. */
    public function scheduled(Carbon $day): Builder
    {
        return Order::query()->inWarehouse()->whereBetween('estimated_at', $this->range($day));
    }

    /** @return Builder<Order> */
    public function openReturns(): Builder
    {
        return Order::query()->whereHas('orderReturn', fn ($return) => $return->where('state', '!=', OrderReturnState::Completed));
    }

    public static function elapsed(?Carbon $since, ?Carbon $until = null): string
    {
        if (! $since) {
            return '—';
        }
        $hours = max(0, (int) floor($since->diffInHours($until ?? now())));
        $days = intdiv($hours, 24);

        return match (true) {
            $days > 0 => $days.($days === 1 ? ' giorno' : ' giorni').($hours % 24 ? ' e '.($hours % 24).' h' : ''),
            $hours > 0 => $hours.($hours === 1 ? ' ora' : ' ore'),
            default => 'Meno di un’ora',
        };
    }

    /** @return array{Carbon, Carbon} */
    private function range(Carbon $day): array
    {
        return [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()];
    }
}
