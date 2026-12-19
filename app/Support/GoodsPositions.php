<?php

namespace App\Support;

use App\Custody;
use App\GoodsPayment;
use App\GoodsPickupMode;
use App\Models\FinanceEntry;
use App\Models\FinanceOperation;
use App\Models\Order;
use App\OrderStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lettura del registro della merce: situazione di un ordine, saldi dei rider, posizioni verso i negozi.
 * Nessun calcolo nelle viste: gestionale, rider e portale leggono da qui.
 */
class GoodsPositions
{
    /** Stati delle posizioni, nell'ordine in cui avanzano. */
    public const States = [
        'awaiting_pickup' => 'In attesa del ritiro',
        'awaiting_delivery' => 'In attesa di consegna',
        'awaiting_registration' => 'Consegnato, in attesa di registrazione dell’incasso',
        'to_settle' => 'Incassato, da saldare al negozio',
        'partially_settled' => 'Incassato, saldato in parte',
        'settled' => 'Saldato',
        'advance_open' => 'Anticipo da recuperare alla consegna',
        'advance_recovered' => 'Anticipo recuperato',
        'advance_to_recover' => 'Merce non consegnata: anticipo da recuperare dal negozio',
        'returned' => 'Merce restituita al negozio: nulla da saldare',
        'cancelled' => 'Annullato prima del ritiro',
    ];

    public function __construct(private GoodsLedger $ledger) {}

    /**
     * Situazione finanziaria della merce di un ordine con pagamento alla consegna. Null per gli altri ordini.
     *
     * @return array{mode: ?GoodsPickupMode, mode_label: string, rider_id: ?int, goods_cents: int, tariff_cents: ?int, to_collect_cents: ?int, collected_cents: int, collected_at: ?CarbonInterface, holder_id: ?int, advance_residual_cents: int, store_due_cents: int, store_paid_cents: int, store_paid_at: ?CarbonInterface, store_paid_by: ?string, state: string, state_label: string, operations: Collection<int, FinanceOperation>}|null
     */
    public function forOrder(Order $order): ?array
    {
        if ($order->goods_payment !== GoodsPayment::CashOnDelivery) {
            return null;
        }
        $operations = FinanceOperation::where('order_id', $order->id)->with(['reversedBy', 'registrar:id,name'])->orderBy('id')->get();
        $live = $operations->filter(fn (FinanceOperation $operation): bool => $operation->kind !== 'reversal' && $operation->reversedBy === null);
        $pickup = $live->first(fn (FinanceOperation $operation): bool => in_array($operation->kind, ['advance_paid', 'consignment_taken'], true));
        $collection = $live->firstWhere('kind', 'goods_collected');
        $payments = $live->where('kind', 'store_paid');
        $advance = $this->ledger->advanceResidual($order);
        $storeDue = $this->ledger->storeDebt($order);
        $mode = $order->goods_pickup_mode;
        $closedWithoutDelivery = in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Rejected], true) || $order->custody === Custody::Returned;
        $state = match (true) {
            $mode === null && $closedWithoutDelivery => 'cancelled',
            $mode === null => 'awaiting_pickup',
            $mode->isAdvance() && $collection !== null => 'advance_recovered',
            $mode->isAdvance() && $advance === 0 => 'advance_recovered',
            $mode->isAdvance() && $closedWithoutDelivery => 'advance_to_recover',
            $collection === null && $order->status === OrderStatus::Delivered => 'awaiting_registration',
            $mode->isAdvance() => 'advance_open',
            $collection === null && $closedWithoutDelivery => 'returned',
            $collection === null => 'awaiting_delivery',
            $storeDue === 0 => 'settled',
            $payments->isNotEmpty() => 'partially_settled',
            default => 'to_settle',
        };
        $lastPayment = $payments->last();

        return [
            'mode' => $mode, 'mode_label' => $mode?->label() ?? 'Modalità di ritiro non ancora registrata', 'rider_id' => $pickup?->rider_id,
            'goods_cents' => (int) $order->cod_amount_cents, 'tariff_cents' => $order->price_cents,
            'to_collect_cents' => $order->price_cents === null ? null : (int) $order->cod_amount_cents + $order->price_cents,
            'collected_cents' => $collection ? $collection->amount_cents : 0, 'collected_at' => $collection?->created_at, 'holder_id' => $collection?->rider_id,
            'advance_residual_cents' => $advance, 'store_due_cents' => $storeDue, 'store_paid_cents' => (int) $payments->sum('amount_cents'),
            'store_paid_at' => $state === 'settled' ? $lastPayment?->created_at : null, 'store_paid_by' => $state === 'settled' ? $lastPayment?->registrar?->name : null,
            'state' => $state, 'state_label' => self::States[$state], 'operations' => $operations,
        ];
    }

    /** @return array{company: int, store: int, owed: int} Denaro aziendale e dei negozi presso il rider, anticipi personali da rimborsargli. */
    public function rider(int $riderId): array
    {
        $cash = FinanceEntry::where('holder_id', $riderId)->whereIn('account', [GoodsLedger::CashCompany, GoodsLedger::CashStore])
            ->selectRaw('account, SUM(amount_cents) AS total')->groupBy('account')->pluck('total', 'account');

        return ['company' => (int) ($cash[GoodsLedger::CashCompany] ?? 0), 'store' => (int) ($cash[GoodsLedger::CashStore] ?? 0), 'owed' => $this->ledger->riderDebt($riderId)];
    }

    /** @return array{company: int, store: int} Denaro registrato in sede. */
    public function office(): array
    {
        return ['company' => $this->ledger->cash(null, GoodsLedger::CashCompany), 'store' => $this->ledger->cash(null, GoodsLedger::CashStore)];
    }

    /**
     * Ordini ritirati in contrassegno, con il residuo da restituire al negozio calcolato in una sola query.
     *
     * @return Builder<Order>
     */
    public function consignments(): Builder
    {
        $due = FinanceEntry::query()->selectRaw('COALESCE(-SUM(amount_cents), 0)')->where('account', GoodsLedger::StoreDebt)->whereColumn('finance_entries.order_id', 'orders.id');
        $collected = FinanceOperation::query()->select(DB::raw(1))->where('kind', 'goods_collected')->whereColumn('finance_operations.order_id', 'orders.id')->whereDoesntHave('reversedBy');

        return Order::query()->where('goods_pickup_mode', GoodsPickupMode::Consignment->value)
            ->select('orders.*')->selectSub($due, 'store_due_cents')->selectRaw('EXISTS ('.$collected->toSql().') AS goods_collected', $collected->getBindings());
    }

    /** @return array{awaiting: int, to_settle: int, stores: int} Totali delle posizioni aperte verso i negozi, in una sola query. */
    public function consignmentTotals(?int $customerId = null): array
    {
        $positions = $this->consignments()->when($customerId, fn (Builder $query, int $id) => $query->where('customer_id', $id));
        $open = "goods_collected = 0 AND status NOT IN ('cancelled', 'rejected')";
        $row = DB::query()->fromSub($positions, 'positions')->selectRaw("COALESCE(SUM(CASE WHEN {$open} THEN cod_amount_cents ELSE 0 END), 0) AS awaiting, COALESCE(SUM(store_due_cents), 0) AS to_settle, COUNT(DISTINCT CASE WHEN store_due_cents > 0 OR ({$open}) THEN customer_id END) AS stores")->first();

        return ['awaiting' => (int) $row->awaiting, 'to_settle' => (int) $row->to_settle, 'stores' => (int) $row->stores];
    }
}
