<?php

namespace App\Support;

use App\Custody;
use App\Models\Order;
use App\Models\OrderReturn;
use App\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Compiti ancora aperti di un Rider, nei due flussi. Ogni ordine compare una sola volta per compito. */
class RiderWorkload
{
    /** @return Builder<Order> Ritiri ancora da effettuare (nuovo flusso). */
    public function pickups(int $riderId): Builder
    {
        return $this->open()->whereNotNull('logistics_version')->where('pickup_rider_id', $riderId)->where('custody', Custody::Sender);
    }

    /** @return Builder<Order> Spedizioni ancora da completare (nuovo flusso). */
    public function deliveries(int $riderId): Builder
    {
        return $this->open()->whereNotNull('logistics_version')->where('delivery_rider_id', $riderId);
    }

    /** @return Builder<Order> Pacchi in mano al Rider, compresi quelli di ordini annullati non ancora restituiti. */
    public function held(int $riderId): Builder
    {
        return Order::query()->where('custody_rider_id', $riderId)->where('custody', Custody::Rider);
    }

    /** @return Builder<Order> Ordini aperti con l'assegnazione unica precedente. */
    public function legacy(int $riderId): Builder
    {
        return $this->open()->whereNull('logistics_version')->where('rider_id', $riderId);
    }

    /** @return Builder<OrderReturn> */
    public function returns(int $riderId): Builder
    {
        return OrderReturn::query()->open()->where('rider_id', $riderId);
    }

    public function exists(int $riderId): bool
    {
        return $this->pickups($riderId)->exists() || $this->deliveries($riderId)->exists() || $this->held($riderId)->exists()
            || $this->legacy($riderId)->exists() || $this->returns($riderId)->exists();
    }

    /**
     * Conteggi per più Rider con una query per compito.
     *
     * @param  list<int>  $riderIds
     * @return array<int, array{pickups: int, deliveries: int, held: int, legacy: int, returns: int}>
     */
    public function counts(array $riderIds): array
    {
        $counts = array_fill_keys($riderIds, ['pickups' => 0, 'deliveries' => 0, 'held' => 0, 'legacy' => 0, 'returns' => 0]);
        $sources = [
            'pickups' => [$this->open()->whereNotNull('logistics_version')->where('custody', Custody::Sender), 'pickup_rider_id'],
            'deliveries' => [$this->open()->whereNotNull('logistics_version'), 'delivery_rider_id'],
            'held' => [Order::query()->where('custody', Custody::Rider), 'custody_rider_id'],
            'legacy' => [$this->open()->whereNull('logistics_version'), 'rider_id'],
            'returns' => [OrderReturn::query()->open(), 'rider_id'],
        ];
        foreach ($sources as $key => [$query, $column]) {
            $rows = $query->whereIn($column, $riderIds)->toBase()->groupBy($column)->select($column.' AS rider', DB::raw('COUNT(*) AS total'))->get();
            foreach ($rows as $row) {
                $counts[(int) $row->rider][$key] = (int) $row->total;
            }
        }

        return $counts;
    }

    /** @param array{pickups: int, deliveries: int, held: int, legacy: int, returns: int} $counts */
    public function deletionWarning(array $counts): ?string
    {
        $tasks = array_filter([
            $this->plural($counts['pickups'], 'ritiro', 'ritiri'),
            $this->plural($counts['deliveries'], 'spedizione', 'spedizioni'),
            $this->plural($counts['legacy'], 'ordine del flusso precedente', 'ordini del flusso precedente'),
            $this->plural($counts['returns'], 'restituzione', 'restituzioni'),
        ]);
        if ($tasks === [] && $counts['held'] === 0) {
            return null;
        }
        $last = array_pop($tasks);
        $list = $tasks === [] ? $last : implode(', ', $tasks).' e '.$last;
        $warning = $list ? "Questo rider ha ancora {$list} da completare. Eliminando l’account, gli ordini torneranno in attesa di assegnazione." : '';

        return trim($warning.($counts['held'] ? ' Ha in mano '.$this->plural($counts['held'], 'pacco', 'pacchi').' da recuperare: la custodia resta registrata finché non viene ripresa.' : ''));
    }

    private function plural(int $count, string $one, string $many): ?string
    {
        return $count ? $count.' '.($count === 1 ? $one : $many) : null;
    }

    /** @return Builder<Order> */
    private function open(): Builder
    {
        return Order::query()->whereNotIn('status', [...OrderStatus::closed(), OrderStatus::Received->value]);
    }
}
