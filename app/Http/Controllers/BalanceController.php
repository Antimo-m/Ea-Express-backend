<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\FinancialMovement;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\PendingAccount;
use App\Models\PendingSettlement;
use App\Models\ReceiptReversal;
use App\Models\User;
use App\OrderStatus;
use App\Support\BalanceStatement;
use App\Support\FinancialRegister;
use App\Support\PendingPositionSnapshot;
use App\Support\PublicReferences;
use App\Support\ReceiptLedger;
use App\Support\ReportingPeriod;
use App\Support\ShippingEconomics;
use App\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BalanceController extends Controller
{
    public function index(Request $request): View
    {
        $customerReference = Rule::exists('users', 'slug')->where('role', UserRole::Customer->value);
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100'], 'month' => ['nullable', 'date_format:Y-m'], 'customer_id' => ['nullable', 'uuid', $customerReference], 'customer_ids' => ['sometimes', 'array', 'list', 'max:200'], 'customer_ids.*' => ['required', 'uuid', $customerReference], 'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'], 'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'], 'ledger' => ['nullable', 'in:payments,expenses,cash,recorded,reversed,pending,refunds,history'], 'receipt_sort' => ['nullable', 'in:recent,oldest,amount_high,amount_low'], 'receipts_scope' => ['nullable', 'in:period,all'], 'period' => ['nullable', 'in:today,week,month,year,custom'], 'pending_state' => ['nullable', 'in:outstanding,open,partially_paid,paid,cancelled,all'], 'pending_origin' => ['nullable', 'in:all,prior,period'], 'pending_direction' => ['nullable', 'in:incoming,outgoing'], 'q' => ['nullable', 'string', 'max:150']]);
        $ledger = $data['ledger'] ?? collect(['recorded_page' => 'recorded', 'reversed_page' => 'reversed', 'reversals_page' => 'reversed', 'legacy_reversals_page' => 'reversed', 'expenses_page' => 'expenses', 'cash_page' => 'cash', 'pending_page' => 'pending'])->first(fn (string $view, string $page): bool => $request->has($page)) ?? 'payments';
        $ledger = $ledger === 'recorded' ? 'payments' : $ledger;
        $receiptSort = $data['receipt_sort'] ?? 'recent';
        $search = trim($data['q'] ?? '');
        $term = '%'.$search.'%';
        [$receiptColumn, $receiptDirection] = match ($receiptSort) {
            'oldest' => ['delivered_at', 'asc'], 'amount_high' => ['price_cents', 'desc'], 'amount_low' => ['price_cents', 'asc'], default => ['delivered_at', 'desc'],
        };
        $selectedCustomerSlugs = array_values(array_unique([...($data['customer_ids'] ?? []), ...(! empty($data['customer_id']) ? [$data['customer_id']] : [])]));
        $data['customer_ids'] = $selectedCustomerSlugs;
        $data = PublicReferences::ids($data);
        $start = Carbon::parse($data['from'] ?? now('Europe/Rome')->startOfMonth()->toDateString(), 'Europe/Rome')->startOfDay();
        $end = Carbon::parse($data['to'] ?? now('Europe/Rome')->toDateString(), 'Europe/Rome')->endOfDay();
        if (! empty($data['period']) && $data['period'] !== 'custom') {
            $start = match ($data['period']) {
                'year' => ReportingPeriod::year((int) ($data['year'] ?? now('Europe/Rome')->year))->start,
                'today' => now('Europe/Rome')->startOfDay(),
                'week' => now('Europe/Rome')->startOfWeek(),
                default => now('Europe/Rome')->startOfMonth(),
            };
            $end = $data['period'] === 'year' ? $start->copy()->endOfYear() : now('Europe/Rome')->endOfDay();
        } elseif (($data['period'] ?? null) !== 'custom' && ! empty($data['year'])) {
            $annual = ReportingPeriod::year((int) $data['year']);
            $start = $annual->start;
            $end = $annual->end;
        } elseif (($data['period'] ?? null) !== 'custom' && ! empty($data['month'])) {
            $month = ReportingPeriod::month($data['month']);
            $start = $month->start;
            $end = $month->end;
        }
        if ($end->lessThan($start) || $start->diffInDays($end) > 366) {
            throw ValidationException::withMessages(['to' => 'Scegli un intervallo ordinato, lungo al massimo un anno.']);
        }
        $period = new ReportingPeriod($start, $end);
        $customerIds = $data['customer_ids'];
        $referenceDate = $period->reference();
        $cutoff = $referenceDate->copy()->utc();
        $orders = Order::financialFor($request->user())->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds))->when($search !== '', fn (Builder $q) => $this->searchOrder($q, $term));
        $completed = (clone $orders)->where('status', OrderStatus::Delivered)->whereNull('receipt_voided_at')->whereBetween('delivered_at', $period->utcRange());
        $reversed = (clone $orders)->where('status', OrderStatus::Delivered)->whereBetween('receipt_voided_at', $period->utcRange());
        $payments = $this->paymentsQuery($request->user(), $customerIds, $search, $term)->whereBetween('created_at', $period->utcRange());
        $expenses = $this->expensesQuery($request->user(), $customerIds, $search, $term)->whereDate('spent_on', '>=', $start->toDateString())->whereDate('spent_on', '<=', $end->toDateString());
        $ledgerTotals = app(ReceiptLedger::class)->shareTotals($payments);
        $cash = $ledgerTotals['cash'];
        $generalQuery = $this->generalReceiptsQuery($request->user(), $customerIds, $search, $term)->whereBetween('created_at', $period->utcRange());
        $generalReceipts = (int) (clone $generalQuery)->sum('amount_cents');
        $cash += (int) $generalReceipts;
        $delivered = (clone $orders)->where('status', OrderStatus::Delivered)->whereBetween('delivered_at', $period->utcRange())
            // Senza filtri l'indice di copertura evita di leggere le righe; MySQL non lo sceglie da solo sui periodi lunghi.
            ->when($request->user()->role === UserRole::Admin && $customerIds === [] && $search === '', function (Builder $q): void {
                $q->getQuery()->forceIndex('orders_financial_delivered_index');
            })
            ->toBase()->selectRaw(
                'COUNT(*) AS delivered_count, COALESCE(SUM(CASE WHEN receipt_voided_at IS NULL THEN 1 ELSE 0 END), 0) AS completed_count, '
                .'COALESCE(SUM(CASE WHEN receipt_voided_at IS NULL THEN price_cents END), 0) AS earned, '
                .'COALESCE(SUM(CASE WHEN receipt_voided_at IS NULL AND paid_at IS NULL THEN '.ShippingEconomics::PriceShareExpression.' END), 0) AS unpaid, '
                .ShippingEconomics::sumColumns('receipt_voided_at IS NULL')
            )->first();
        $receivableIds = (clone $completed)->whereNull('paid_at')->whereNull('receipt_voided_at')->select('id');
        $outstanding = (int) $delivered->unpaid - app(ReceiptLedger::class)->shareCash(PaymentEntry::whereIn('order_id', $receivableIds));
        // Arretrati: consegne dei periodi precedenti ancora senza incasso registrato, calcolate con le stesse regole del residuo del periodo.
        $arrears = (clone $orders)->where('status', OrderStatus::Delivered)->whereNull('receipt_voided_at')->whereNull('paid_at')->where('delivered_at', '<', $period->utcRange()[0]);
        $arrearsSummary = (clone $arrears)->toBase()->selectRaw('COUNT(*) AS receivable_count, COALESCE(SUM('.ShippingEconomics::PriceShareExpression.'), 0) AS receivable_due')->first();
        $arrearsOutstanding = (int) $arrearsSummary->receivable_due - app(ReceiptLedger::class)->shareCash(PaymentEntry::whereIn('order_id', (clone $arrears)->select('id')));
        $periodReceivableCount = (clone $completed)->whereNull('paid_at')->count();
        // Vista predefinita: tutte le consegne da registrare fino alla fine del periodo, arretrati compresi.
        $receiptScope = $data['receipts_scope'] ?? 'all';
        $receivables = $receiptScope === 'all'
            ? (clone $orders)->where('status', OrderStatus::Delivered)->whereNull('receipt_voided_at')->where('delivered_at', '<=', $period->utcRange()[1])
            : $completed;
        $spent = (int) (clone $expenses)->whereNull('voided_at')->sum('amount_cents');
        $manual = $this->manualQuery($request->user(), $customerIds, $search, $term)->whereDate('occurred_on', '>=', $start->toDateString())->whereDate('occurred_on', '<=', $end->toDateString());
        $manualTotals = (clone $manual)->whereNull('voided_at')->selectRaw('kind, SUM(amount_cents) AS cents')->groupBy('kind')->pluck('cents', 'kind');
        $extraIncome = (int) ($manualTotals['income'] ?? 0);
        $extraExpenses = -(int) ($manualTotals['extra_expense'] ?? 0);
        $adjustments = (int) ($manualTotals['adjustment_in'] ?? 0) + (int) ($manualTotals['adjustment_out'] ?? 0);
        $cashAdditions = (int) ($manualTotals['cash'] ?? 0);
        $reversalTotal = (int) ReceiptReversal::where(fn ($q) => $q->whereNull('restored_at')->orWhere('restored_at', '>', $cutoff))->where('created_at', '<=', $cutoff)
            ->whereHas('order', fn (Builder $query) => $query->financialFor($request->user())->when($customerIds, fn (Builder $query) => $query->whereIn('customer_id', $customerIds)))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match->where('reason', 'like', $term)->orWhereHas('order', fn (Builder $order) => $this->searchOrder($order, $term))))
            ->sum('corrected_cents');
        $restorationTotal = $ledgerTotals['restorations'];
        $refundTotal = $ledgerTotals['refunds'];
        $grossIncome = $ledgerTotals['net'] + $generalReceipts + $extraIncome + $adjustments;
        $registeredIncome = $grossIncome;
        $totalExpenses = $spent + $extraExpenses;
        $receiptEconomics = app(ShippingEconomics::class)->receipts($payments);
        $operatingNet = $registeredIncome - $totalExpenses;
        $pendingQuery = PendingAccount::query()->when($request->user()->role !== UserRole::Admin, fn ($q) => $q->whereHas('order', fn ($o) => $o->financialFor($request->user())))->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds))->when($search !== '', fn (Builder $q) => $this->searchPending($q, $term));
        $snapshot = app(PendingPositionSnapshot::class)->at($pendingQuery, $referenceDate);
        $pendingIncoming = $snapshot['incoming'];
        $pendingOutgoing = $snapshot['outgoing'];
        $pendingImpact = $pendingIncoming - $pendingOutgoing;
        $openIds = array_keys(array_filter($snapshot['positions'], fn (array $position): bool => in_array($position['state'], ['open', 'partially_paid'])));
        $pendingState = $data['pending_state'] ?? 'outstanding';
        $pendingIds = array_keys(array_filter($snapshot['positions'], fn (array $position): bool => match ($pendingState) {
            'all' => true, 'outstanding' => in_array($position['state'], ['open', 'partially_paid']), default => $position['state'] === $pendingState,
        }));
        $pendingEntries = $ledger === 'pending' ? (clone $pendingQuery)->whereIn('id', $pendingIds)
            ->when($data['pending_direction'] ?? null, fn ($q, $direction) => $q->where('direction', $direction))
            ->when(($data['pending_origin'] ?? 'all') !== 'all', fn ($q) => $q->whereDate('occurred_on', ($data['pending_origin'] === 'prior' ? '<' : '>='), $start->toDateString()))
            ->with(['customer:id,slug,name', 'order:id,slug,reference', 'settlements' => fn ($q) => $q->where('created_at', '<=', $cutoff)->with('user:id,slug,name')])
            ->latest('occurred_on')->orderByDesc('id')->paginate(10, ['*'], 'pending_page')->withQueryString()
            ->through(fn (PendingAccount $account): PendingAccount => app(PendingPositionSnapshot::class)->apply($account, $snapshot['positions'][$account->id])) : null;
        $refundsDueQuery = ReceiptReversal::where('created_at', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNull('restored_at')->orWhere('restored_at', '>', $cutoff))
            ->whereHas('order', fn ($q) => $q->financialFor($request->user())->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds))->when($search !== '', fn ($q) => $this->searchOrder($q, $term)))
            ->withSum(['payments as refunded_cash' => fn ($q) => $q->whereIn('kind', ['refund', 'cash_reconciliation'])->where('created_at', '<=', $cutoff)], 'cash_amount_cents');
        $refundsDue = 0;
        $refundsDueQuery->chunkById(200, function ($reversals) use (&$refundsDue): void {
            foreach ($reversals as $reversal) {
                $refundsDue += max(0, $reversal->collected_cents + (int) $reversal->refunded_cash);
            }
        });
        $cashBalance = $cash - $spent + (int) $manualTotals->sum();
        $manualFlows = $this->manualFlows($manual);
        $statement = BalanceStatement::make(
            ['receipts' => $cash, 'expenses' => $spent, ...$manualFlows],
            $this->flows(
                $this->paymentsQuery($request->user(), $customerIds, $search, $term)->where('created_at', '<', $start->copy()->utc()),
                $this->generalReceiptsQuery($request->user(), $customerIds, $search, $term)->where('created_at', '<', $start->copy()->utc()),
                $this->expensesQuery($request->user(), $customerIds, $search, $term)->whereDate('spent_on', '<', $start->toDateString()),
                $this->manualQuery($request->user(), $customerIds, $search, $term)->whereDate('occurred_on', '<', $start->toDateString()),
            ),
            $snapshot['uncertain'] ? null : $pendingIncoming,
            $snapshot['uncertain'] ? null : $pendingOutgoing,
        );
        // L'attestazione «rimborso non pagato» esiste solo sui rimborsi (ReconcileReceipt): gli altri incassi non la cercano.
        $monetaryPayments = (clone $payments)->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', 'cash_reconciliation'))
            ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', 'refund')->orWhereDoesntHave('audits', fn ($q) => $q->where('action', 'payment.refund_disputed')));
        $monetaryFlows = (clone $monetaryPayments)->toBase()->selectRaw(
            'COALESCE(SUM(CASE WHEN '.ReceiptLedger::ShareCashExpression.' > 0 THEN '.ReceiptLedger::ShareCashExpression.' ELSE 0 END), 0) AS cash_in, '
            .'COALESCE(SUM(CASE WHEN '.ReceiptLedger::ShareCashExpression.' < 0 THEN '.ReceiptLedger::ShareCashExpression.' ELSE 0 END), 0) AS cash_out'
        )->first();
        $cashIn = (int) $monetaryFlows->cash_in + $generalReceipts + $manualFlows['manual_in'];
        $cashOut = -(int) $monetaryFlows->cash_out + $spent + $manualFlows['manual_out'];
        $registerEntries = in_array($ledger, ['payments', 'expenses', 'cash', 'refunds', 'history'])
            ? app(FinancialRegister::class)->page($ledger, $payments, $expenses, $manual, $generalQuery, $referenceDate) : null;
        $customers = User::where('role', UserRole::Customer)->when($request->user()->role !== UserRole::Admin, fn ($q) => $q->whereIn('id', (clone $orders)->select('customer_id')))->orderBy('name')->get(['id', 'slug', 'name', 'email']);

        return view('balance.index', [
            'uncertainRefunds' => PaymentEntry::where('kind', 'refund')->where('created_at', '<=', $cutoff)
                ->whereHas('order', fn ($q) => $q->financialFor($request->user())->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds))->when($search !== '', fn ($q) => $this->searchOrder($q, $term)))
                ->whereDoesntHave('audits', fn ($q) => $q->where('created_at', '<=', $cutoff)->where(fn ($q) => $q->whereIn('action', ['payment.refund_verified', 'payment.refund_disputed'])->orWhere('after->cash_confirmation', 'explicit_payment')))->count(), 'ledgerTotals' => $ledgerTotals, 'referenceDate' => $referenceDate, 'pendingUncertain' => $snapshot['uncertain'], 'pendingState' => $pendingState, 'refundsDue' => $refundsDue, 'cashIn' => $cashIn, 'cashOut' => $cashOut, 'registerEntries' => $registerEntries,
            'restorationTotal' => $restorationTotal, 'refundTotal' => $refundTotal,
            'reversalEntries' => ReceiptReversal::where('created_at', '<=', $cutoff)
                ->where(fn ($q) => $q->whereNull('restored_at')->orWhere('restored_at', '>', $cutoff))
                ->whereHas('order', fn ($q) => $q->financialFor($request->user())->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds)))
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('reason', 'like', $term)->orWhereHas('order', fn ($q) => $this->searchOrder($q, $term))))
                ->with(['order' => fn ($q) => $q->withDisplayIdentity()->withReceiptLedger(), 'user:id,slug,name', 'restoredBy:id,slug,name', 'payments' => fn ($q) => $q->where('created_at', '<=', $cutoff)->with('originalEntry')])
                ->latest()->orderByDesc('id')->paginate(10, ['*'], 'reversals_page')->withQueryString(),
            'statement' => $statement,
            'ledger' => $ledger, 'receiptSort' => $receiptSort, 'search' => $search, 'cashBalance' => $cashBalance,
            'cashMovementBalance' => $cashAdditions, 'operatingResult' => $operatingNet, 'finalNet' => $operatingNet,
            'pendingBalance' => $snapshot['uncertain'] ? null : $pendingImpact,
            'deliveredCount' => (int) $delivered->delivered_count,
            'pendingEntries' => $pendingEntries,
            'selectedCustomerSlugs' => $selectedCustomerSlugs, 'reversalTotal' => $reversalTotal, 'registeredIncome' => $registeredIncome,
            'reversedCount' => (clone $reversed)->count(),
            'grossIncome' => $grossIncome, 'totalExpenses' => $totalExpenses, 'cashAdditions' => $cashAdditions,
            'receiptEconomics' => $receiptEconomics, 'shippingEconomics' => app(ShippingEconomics::class)->fromSums($delivered), 'period' => $period, 'customers' => $customers, 'extraIncome' => $extraIncome, 'extraExpenses' => $extraExpenses, 'adjustments' => $adjustments, 'operatingNet' => $operatingNet, 'pendingIncoming' => $pendingIncoming, 'pendingOutgoing' => $pendingOutgoing, 'pendingImpact' => $pendingImpact,
            'pendingCount' => count($openIds),
            'earned' => (int) $delivered->earned, 'completedCount' => (int) $delivered->completed_count,
            // Data effettiva dell'annullamento (evento registrato); senza evento resta la data dell'ultima modifica.
            'cancelledCount' => (clone $orders)->where('status', OrderStatus::Cancelled)->where(fn (Builder $cancelled) => $cancelled
                ->whereHas('events', fn (Builder $events) => $events->where('status', OrderStatus::Cancelled)->whereNull('delay_action')->whereBetween('created_at', $period->utcRange()))
                ->orWhere(fn (Builder $legacy) => $legacy->whereDoesntHave('events', fn (Builder $events) => $events->where('status', OrderStatus::Cancelled))->whereBetween('updated_at', $period->utcRange())))->count(),
            'outstanding' => $outstanding, 'generalReceipts' => (int) $generalReceipts, 'cash' => $cash, 'spent' => $spent, 'net' => $cash - $spent,
            'receiptScope' => $receiptScope, 'periodReceivableCount' => $periodReceivableCount,
            'arrearsOutstanding' => $arrearsOutstanding, 'arrearsCount' => (int) $arrearsSummary->receivable_count,
            'receivableTotal' => $outstanding + $arrearsOutstanding, 'receivableCount' => $periodReceivableCount + (int) $arrearsSummary->receivable_count,
            'orders' => (clone $receivables)->whereNull('paid_at')->whereNull('receipt_voided_at')->withDisplayIdentity()->withReceiptLedger()->with(['rider:id,slug,name', 'pickupRider:id,slug,name', 'deliveryEvent.rider:id,slug,name'])->orderBy($receiptColumn, $receiptDirection)->orderByDesc('id')->paginate(10, ['*'], 'orders_page')->withQueryString(),
            'reversedOrders' => (clone $orders)->where('status', OrderStatus::Delivered)->where('receipt_voided_at', '<=', $cutoff)->whereDoesntHave('receiptReversals')->withDisplayIdentity()->withReceiptLedger()->latest('receipt_voided_at')->orderByDesc('id')->paginate(10, ['*'], 'reversed_page')->withQueryString(),
        ]);
    }

    /** @param list<int> $customerIds */
    private function paymentsQuery(User $user, array $customerIds, string $search, string $term): Builder
    {
        return PaymentEntry::query()->where(fn ($q) => $q->where('amount_cents', '!=', 0)->orWhere('cash_amount_cents', '!=', 0)->orWhereIn('kind', ['restoration', 'receipt']))
            // La chiave esterna garantisce che ogni incasso abbia un ordine: il controllo serve solo quando filtra davvero.
            ->when($user->role !== UserRole::Admin || $customerIds !== [], fn ($q) => $q->whereHas('order', fn ($q) => $q->financialFor($user)->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds))))->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $match) => $match->where('note', 'like', $term)->orWhereHas('order', fn (Builder $order) => $this->searchOrder($order, $term))));
    }

    /** @param list<int> $customerIds */
    private function expensesQuery(User $user, array $customerIds, string $search, string $term): Builder
    {
        return Expense::visibleTo($user)->when($customerIds, fn ($q) => $q->whereHas('pendingSettlement.account', fn ($account) => $account->whereIn('customer_id', $customerIds)))->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $match) => $match->where('description', 'like', $term)->orWhereHas('pendingSettlement.account', fn (Builder $account) => $this->searchPending($account, $term))));
    }

    /** @param list<int> $customerIds */
    private function generalReceiptsQuery(User $user, array $customerIds, string $search, string $term): Builder
    {
        return PendingSettlement::where('amount_cents', '>', 0)->whereHas('account', fn ($q) => $q->where('direction', 'incoming')->whereNull('order_id')->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds)))->when($user->role !== UserRole::Admin, fn ($q) => $q->where('user_id', $user->id))->when($search !== '', fn (Builder $q) => $q->whereHas('account', fn (Builder $account) => $this->searchPending($account, $term)));
    }

    /** @param list<int> $customerIds */
    private function manualQuery(User $user, array $customerIds, string $search, string $term): Builder
    {
        return FinancialMovement::query()->when($user->role !== UserRole::Admin, fn ($q) => $q->whereRaw('1=0'))->when($customerIds, fn ($q) => $q->whereIn('customer_id', $customerIds))->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $match) => $match->where('description', 'like', $term)->orWhere('notes', 'like', $term)->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $term))->orWhereHas('order', fn (Builder $order) => $this->searchOrder($order, $term))));
    }

    /**
     * Monetary flows with the same rules as «Saldo dei movimenti registrati».
     *
     * @return array{receipts: int, expenses: int, manual_in: int, manual_out: int}
     */
    private function flows(Builder $payments, Builder $generalReceipts, Builder $expenses, Builder $manual): array
    {
        return [
            'receipts' => app(ReceiptLedger::class)->shareCash($payments) + (int) (clone $generalReceipts)->sum('amount_cents'),
            'expenses' => (int) (clone $expenses)->whereNull('voided_at')->sum('amount_cents'),
            ...$this->manualFlows($manual),
        ];
    }

    /** @return array{manual_in: int, manual_out: int} */
    private function manualFlows(Builder $manual): array
    {
        $totals = (clone $manual)->whereNull('voided_at')->toBase()
            ->selectRaw('COALESCE(SUM(CASE WHEN amount_cents > 0 THEN amount_cents ELSE 0 END), 0) AS cents_in, COALESCE(SUM(CASE WHEN amount_cents < 0 THEN -amount_cents ELSE 0 END), 0) AS cents_out')->first();

        return ['manual_in' => (int) ($totals->cents_in ?? 0), 'manual_out' => (int) ($totals->cents_out ?? 0)];
    }

    private function searchOrder(Builder $query, string $term): Builder
    {
        return $query->where(fn (Builder $match) => $match->where('reference', 'like', $term)
            ->orWhere('store_name', 'like', $term)->orWhere('recipient_name', 'like', $term)
            ->orWhere('pickup_address', 'like', $term)->orWhere('pickup_city', 'like', $term)
            ->orWhere('delivery_address', 'like', $term)->orWhere('delivery_city', 'like', $term)
            ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $term)->orWhere('email', 'like', $term)));
    }

    private function searchPending(Builder $query, string $term): Builder
    {
        return $query->where(fn (Builder $match) => $match->where('subject', 'like', $term)
            ->orWhere('description', 'like', $term)->orWhere('notes', 'like', $term)
            ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $term)->orWhere('email', 'like', $term))
            ->orWhereHas('order', fn (Builder $order) => $this->searchOrder($order, $term)));
    }
}
