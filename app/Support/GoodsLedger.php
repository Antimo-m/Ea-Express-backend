<?php

namespace App\Support;

use App\Actions\RecordEconomicAudit;
use App\GoodsPayment;
use App\GoodsPickupMode;
use App\Models\FinanceEntry;
use App\Models\FinanceOperation;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Unico punto di scrittura del registro della merce (anticipi, contrassegni, fondi, riscossioni, rimborsi, pagamenti ai
 * negozi). Ogni operazione bilancia a zero, non si modifica e si corregge solo con un'operazione inversa.
 *
 * Conti (importi positivi in dare):
 * - cash_company / cash_store: denaro aziendale / dei negozi presso un detentore (rider, oppure sede se holder_id è vuoto);
 * - advance: capitale pagato ai negozi da recuperare, per ordine;
 * - rider_debt: debito di EA-Express verso il rider per anticipi con denaro personale (saldo in avere);
 * - store_debt: denaro riscosso da restituire al negozio, per ordine (saldo in avere);
 * - treasury: cassa generale dell'azienda, fuori da questo registro (contropartita di fondi e rimborsi).
 *
 * Tutti i metodi di scrittura vanno chiamati in una transazione che ha già il blocco del periodo contabile
 * (AccountingPeriod::lock()): il blocco serializza le scritture finanziarie, quindi i saldi letti qui sono definitivi.
 */
class GoodsLedger
{
    public const CashCompany = 'cash_company';

    public const CashStore = 'cash_store';

    public const Advance = 'advance';

    public const RiderDebt = 'rider_debt';

    public const StoreDebt = 'store_debt';

    public const Treasury = 'treasury';

    public function __construct(private RecordEconomicAudit $audit) {}

    // ---------------------------------------------------------------- ritiro e consegna

    /** Il rider prende in carico una merce da pagare alla consegna: pagandola al negozio oppure in contrassegno. */
    public function recordPickup(User $actor, Order $order, GoodsPickupMode $mode): FinanceOperation
    {
        $this->assertLocked();
        abort_unless($order->goods_payment === GoodsPayment::CashOnDelivery && (int) $order->cod_amount_cents > 0, 409, 'Questa merce non è da pagare alla consegna.');
        abort_if($order->goods_pickup_mode !== null, 409, 'La modalità di ritiro è già registrata.');
        $rider = (int) ($order->pickup_rider_id ?? $order->rider_id);
        abort_unless($rider > 0, 409, 'Manca il Rider di ritiro.');
        $amount = (int) $order->cod_amount_cents;
        $entries = match ($mode) {
            GoodsPickupMode::AdvancePersonal => [$this->line(self::Advance, $amount, order: $order), $this->line(self::RiderDebt, -$amount, rider: $rider)],
            GoodsPickupMode::AdvanceCompany => [$this->line(self::Advance, $amount, order: $order), $this->line(self::CashCompany, -$amount, holder: $rider)],
            GoodsPickupMode::Consignment => [],
        };
        if ($mode === GoodsPickupMode::AdvanceCompany && ($available = $this->cash($rider, self::CashCompany)) < $amount) {
            throw ValidationException::withMessages(['goods_pickup' => 'Fondo aziendale insufficiente: disponibili '.Money::format($available).' su '.Money::format($amount).'. Scegli un’altra modalità o chiedi un fondo all’amministrazione.']);
        }
        $operation = $this->write($actor, $mode === GoodsPickupMode::Consignment ? 'consignment_taken' : 'advance_paid', 'order:'.$order->id.':pickup:'.$order->version, $amount, $entries,
            ['order_id' => $order->id, 'rider_id' => $rider, 'customer_id' => $order->customer_id, 'money_source' => $mode->isAdvance() ? ($mode === GoodsPickupMode::AdvancePersonal ? 'personal' : 'company') : null]);
        $order->goods_pickup_mode = $mode;

        return $operation;
    }

    /** Rettifica dell'admin: la modalità di ritiro era sbagliata. Solo prima della riscossione e senza rimborsi già pagati. */
    public function reversePickup(User $admin, Order $order, string $reason): void
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        $pickup = $this->live($order, ['advance_paid', 'consignment_taken']);
        abort_unless($pickup, 409, 'Nessuna modalità di ritiro da rettificare.');
        abort_if($this->live($order, ['goods_collected']), 409, 'La merce è già stata riscossa: rettifica prima l’incasso.');
        if ($pickup->kind === 'advance_paid') {
            abort_if($this->advanceResidual($order) !== $pickup->amount_cents, 409, 'L’anticipo è già stato recuperato: la modalità non si può più rettificare.');
            if ($pickup->money_source === 'personal') {
                abort_if($this->riderDebt($pickup->rider_id) < $pickup->amount_cents, 409, 'Il rider è già stato rimborsato per questo anticipo: registra prima la restituzione del rimborso.');
            }
        }
        $this->reverse($admin, $pickup, $reason);
        $order->goods_pickup_mode = null;
    }

    /**
     * Riscossione della merce, registrata dall'admin insieme all'incasso della tariffa. Merce anticipata: rientra il
     * capitale aziendale. Contrassegno: il denaro è del negozio e nasce il debito da saldare. Nessun ricavo in entrambi i casi.
     */
    public function recordCollection(User $admin, Order $order, ?int $holderId): ?FinanceOperation
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        if ($order->goods_payment !== GoodsPayment::CashOnDelivery || $this->live($order, ['goods_collected'])) {
            return null;
        }
        abort_unless($order->status === OrderStatus::Delivered, 409, 'La merce si riscuote solo dopo la consegna.');
        abort_if($order->goods_pickup_mode === null, 409, 'Registra prima la modalità di ritiro della merce (pagata al negozio o in contrassegno).');
        $amount = (int) $order->cod_amount_cents;
        if ($order->goods_pickup_mode->isAdvance()) {
            abort_if($this->advanceResidual($order) !== $amount, 409, 'L’anticipo di questa spedizione risulta già recuperato.');
            $entries = [$this->line(self::CashCompany, $amount, holder: $holderId), $this->line(self::Advance, -$amount, order: $order)];
        } else {
            $entries = [$this->line(self::CashStore, $amount, holder: $holderId), $this->line(self::StoreDebt, -$amount, order: $order, customer: $order->customer_id)];
        }

        return $this->write($admin, 'goods_collected', 'order:'.$order->id.':collection:'.$order->version, $amount, $entries,
            ['order_id' => $order->id, 'rider_id' => $holderId, 'customer_id' => $order->customer_id]);
    }

    /** Storno dell'incasso: la riscossione della merce si annulla solo se il denaro è ancora dove era stato registrato. */
    public function reverseCollection(User $admin, Order $order, string $reason): void
    {
        $this->assertLocked();
        $collection = $this->live($order, ['goods_collected']);
        if (! $collection) {
            return;
        }
        $account = $order->goods_pickup_mode?->isAdvance() ? self::CashCompany : self::CashStore;
        abort_if($this->cash($collection->rider_id, $account) < $collection->amount_cents, 409, 'Il denaro della merce è già stato versato, usato o restituito: correggi prima quei movimenti.');
        abort_if($account === self::CashStore && $this->storeDebt($order) !== $collection->amount_cents, 409, 'Il negozio è già stato pagato per questa spedizione: lo storno non è possibile.');
        $this->reverse($admin, $collection, $reason);
    }

    /** Merce non consegnata e restituita: il negozio restituisce l'anticipo, che rientra come denaro aziendale. */
    public function recoverAdvance(User $admin, Order $order, ?int $holderId, string $submissionKey): FinanceOperation
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        if ($done = $this->replay('advance_recovered:'.$submissionKey, $admin, 'advance_recovered')) {
            return $done;
        }
        abort_unless($order->goods_pickup_mode?->isAdvance(), 409, 'Per questa spedizione non risulta un anticipo al negozio.');
        abort_if($order->status === OrderStatus::Delivered || $this->live($order, ['goods_collected']), 409, 'La merce è stata consegnata: l’anticipo rientra con la riscossione.');
        $amount = $this->advanceResidual($order);
        abort_unless($amount > 0, 409, 'L’anticipo è già stato recuperato.');

        return $this->write($admin, 'advance_recovered', 'advance_recovered:'.$submissionKey, $amount,
            [$this->line(self::CashCompany, $amount, holder: $holderId), $this->line(self::Advance, -$amount, order: $order)],
            ['order_id' => $order->id, 'rider_id' => $holderId, 'customer_id' => $order->customer_id]);
    }

    /** Pagamento al negozio del denaro riscosso in contrassegno, anche in più volte, mai oltre il residuo. */
    public function payStore(User $admin, Order $order, int $amount, ?int $holderId, string $submissionKey): FinanceOperation
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        if ($done = $this->replay('store_paid:'.$submissionKey, $admin, 'store_paid')) {
            return $done;
        }
        $residual = $this->storeDebt($order);
        abort_unless($residual > 0, 409, $this->live($order, ['goods_collected']) ? 'Il negozio è già stato saldato per questa spedizione.' : 'Il denaro non è ancora stato riscosso: il negozio si paga dopo la registrazione dell’incasso.');
        if ($amount < 1 || $amount > $residual) {
            throw ValidationException::withMessages(['amount' => 'L’importo deve essere compreso tra 0,01 € e il residuo da restituire ('.Money::format($residual).').']);
        }
        if (($available = $this->cash($holderId, self::CashStore)) < $amount) {
            throw ValidationException::withMessages(['holder' => 'Il denaro dei negozi presso '.($holderId ? 'questo rider' : 'la sede').' è '.Money::format($available).': registra prima il versamento in sede.']);
        }

        return $this->write($admin, 'store_paid', 'store_paid:'.$submissionKey, $amount,
            [$this->line(self::StoreDebt, $amount, order: $order, customer: $order->customer_id), $this->line(self::CashStore, -$amount, holder: $holderId)],
            ['order_id' => $order->id, 'rider_id' => $holderId, 'customer_id' => $order->customer_id]);
    }

    // ---------------------------------------------------------------- fondi, versamenti e rimborsi dei rider

    public function assignFund(User $admin, User $rider, int $amount, string $submissionKey): FinanceOperation
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        if ($done = $this->replay('fund_assigned:'.$submissionKey, $admin, 'fund_assigned')) {
            return $done;
        }
        $this->assertPositive($amount);

        return $this->write($admin, 'fund_assigned', 'fund_assigned:'.$submissionKey, $amount,
            [$this->line(self::CashCompany, $amount, holder: $rider->id), $this->line(self::Treasury, -$amount)], ['rider_id' => $rider->id]);
    }

    public function returnFund(User $admin, User $rider, int $amount, string $submissionKey): FinanceOperation
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        if ($done = $this->replay('fund_returned:'.$submissionKey, $admin, 'fund_returned')) {
            return $done;
        }
        $this->assertPositive($amount);
        $this->assertCash($rider->id, self::CashCompany, $amount, 'amount', 'Il rider ha '.Money::format($this->cash($rider->id, self::CashCompany)).' di denaro aziendale.');

        return $this->write($admin, 'fund_returned', 'fund_returned:'.$submissionKey, $amount,
            [$this->line(self::Treasury, $amount), $this->line(self::CashCompany, -$amount, holder: $rider->id)], ['rider_id' => $rider->id]);
    }

    /** Versamento in sede contato dall'admin: denaro aziendale e denaro dei negozi restano separati anche in sede. */
    public function receiveDeposit(User $admin, User $rider, int $companyCents, int $storeCents, string $submissionKey): FinanceOperation
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        if ($done = $this->replay('deposit_received:'.$submissionKey, $admin, 'deposit_received')) {
            return $done;
        }
        abort_if($companyCents < 0 || $storeCents < 0 || $companyCents + $storeCents < 1, 422, 'Indica almeno un importo versato.');
        $this->assertCash($rider->id, self::CashCompany, $companyCents, 'company_amount', 'Denaro aziendale presso il rider: '.Money::format($this->cash($rider->id, self::CashCompany)).'.');
        $this->assertCash($rider->id, self::CashStore, $storeCents, 'store_amount', 'Denaro dei negozi presso il rider: '.Money::format($this->cash($rider->id, self::CashStore)).'.');
        $entries = array_merge(
            $companyCents ? [$this->line(self::CashCompany, $companyCents), $this->line(self::CashCompany, -$companyCents, holder: $rider->id)] : [],
            $storeCents ? [$this->line(self::CashStore, $storeCents), $this->line(self::CashStore, -$storeCents, holder: $rider->id)] : [],
        );

        return $this->write($admin, 'deposit_received', 'deposit_received:'.$submissionKey, $companyCents + $storeCents, $entries, ['rider_id' => $rider->id]);
    }

    /**
     * Rimborso degli anticipi personali, anche prima delle consegne, solo fino al residuo dovuto. In contanti dalla cassa
     * generale, oppure trattenendo denaro aziendale che il rider ha già (compensazione autorizzata dall'admin).
     */
    public function reimburseRider(User $admin, User $rider, int $amount, string $method, string $submissionKey): FinanceOperation
    {
        $this->assertLocked();
        $this->assertAdmin($admin);
        if ($done = $this->replay('rider_reimbursed:'.$submissionKey, $admin, 'rider_reimbursed')) {
            return $done;
        }
        $this->assertPositive($amount);
        $owed = $this->riderDebt($rider->id);
        if ($amount > $owed) {
            throw ValidationException::withMessages(['amount' => $owed > 0 ? 'Il residuo da rimborsare è '.Money::format($owed).'.' : 'Non ci sono anticipi da rimborsare a questo rider.']);
        }
        if ($method === 'offset') {
            $this->assertCash($rider->id, self::CashCompany, $amount, 'amount', 'Il rider ha '.Money::format($this->cash($rider->id, self::CashCompany)).' di denaro aziendale da trattenere.');
        }
        $credit = $method === 'offset' ? $this->line(self::CashCompany, -$amount, holder: $rider->id) : $this->line(self::Treasury, -$amount);

        return $this->write($admin, 'rider_reimbursed', 'rider_reimbursed:'.$submissionKey, $amount, [$this->line(self::RiderDebt, $amount, rider: $rider->id), $credit],
            ['rider_id' => $rider->id, 'money_source' => $method === 'offset' ? 'offset' : 'cash']);
    }

    // ---------------------------------------------------------------- saldi

    /** Denaro presso un detentore (null = sede) in un conto di cassa. */
    public function cash(?int $holderId, string $account): int
    {
        return (int) FinanceEntry::where('account', $account)->where('holder_id', $holderId)->sum('amount_cents');
    }

    public function riderDebt(?int $riderId): int
    {
        return $riderId ? -(int) FinanceEntry::where('account', self::RiderDebt)->where('rider_id', $riderId)->sum('amount_cents') : 0;
    }

    public function advanceResidual(Order $order): int
    {
        return (int) FinanceEntry::where('account', self::Advance)->where('order_id', $order->id)->sum('amount_cents');
    }

    public function storeDebt(Order $order): int
    {
        return -(int) FinanceEntry::where('account', self::StoreDebt)->where('order_id', $order->id)->sum('amount_cents');
    }

    /** Ultima operazione ancora valida (non rettificata) di uno dei tipi indicati per l'ordine. */
    public function live(Order $order, array $kinds): ?FinanceOperation
    {
        return FinanceOperation::where('order_id', $order->id)->whereIn('kind', $kinds)->whereDoesntHave('reversedBy')->latest('id')->first();
    }

    // ---------------------------------------------------------------- scrittura

    /**
     * Stessa chiave di invio già registrata: doppio clic o richiesta ripetuta. Restituisce il risultato precedente prima
     * di ogni altro controllo, così la ripetizione non viene scambiata per un secondo pagamento.
     */
    private function replay(string $key, User $actor, string $kind): ?FinanceOperation
    {
        $existing = FinanceOperation::where('operation_key', $key)->first();
        abort_if($existing && ($existing->registered_by !== $actor->id || $existing->kind !== $kind), 409, 'Operazione già registrata.');

        return $existing;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  array<string, mixed>  $attributes
     */
    private function write(User $actor, string $kind, string $key, int $amount, array $entries, array $attributes): FinanceOperation
    {
        if (($existing = FinanceOperation::where('operation_key', $key)->first()) !== null) {
            // Doppio clic o richiesta ripetuta: stesso evento, stesso risultato, nessuna nuova riga.
            abort_unless($existing->registered_by === $actor->id && $existing->kind === $kind && $existing->amount_cents === $amount, 409, 'Operazione già registrata.');

            return $existing;
        }
        if (array_sum(array_column($entries, 'amount_cents')) !== 0 || collect($entries)->contains(fn (array $line): bool => $line['amount_cents'] === 0)) {
            throw new LogicException('Operazione non bilanciata: nessuna scrittura.');
        }
        $operation = new FinanceOperation;
        $operation->forceFill([...$attributes, 'kind' => $kind, 'amount_cents' => $amount, 'registered_by' => $actor->id, 'operation_key' => $key, 'effective_on' => now('Europe/Rome')->toDateString()])->save();
        foreach ($entries as $line) {
            (new FinanceEntry)->forceFill([...$line, 'operation_id' => $operation->id])->save();
        }
        $this->audit->handle($actor, $operation->order_id ? Order::findOrFail($operation->order_id) : $operation, 'goods.'.$kind, null,
            ['operation' => $operation->slug, 'amount_cents' => $amount, 'money_source' => $operation->money_source, 'note' => $operation->note]);

        return $operation;
    }

    private function reverse(User $admin, FinanceOperation $original, string $reason): FinanceOperation
    {
        $entries = $original->entries()->get()->map(fn (FinanceEntry $line): array => [...$line->only(['account', 'holder_id', 'order_id', 'customer_id', 'rider_id']), 'amount_cents' => -$line->amount_cents])->all();

        return $this->write($admin, 'reversal', 'reversal:'.$original->id, $original->amount_cents, $entries,
            ['order_id' => $original->order_id, 'rider_id' => $original->rider_id, 'customer_id' => $original->customer_id, 'reverses_id' => $original->id, 'note' => $reason]);
    }

    /** @return array<string, mixed> */
    private function line(string $account, int $amount, ?int $holder = null, ?Order $order = null, ?int $customer = null, ?int $rider = null): array
    {
        return ['account' => $account, 'amount_cents' => $amount, 'holder_id' => $holder, 'order_id' => $order?->id, 'customer_id' => $customer, 'rider_id' => $rider];
    }

    private function assertLocked(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Il registro della merce si scrive solo in una transazione con il periodo contabile bloccato.');
        }
    }

    private function assertAdmin(User $user): void
    {
        abort_unless($user->is_active && $user->role === UserRole::Admin, 403);
    }

    private function assertPositive(int $amount): void
    {
        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Inserisci un importo maggiore di zero.']);
        }
    }

    private function assertCash(?int $holderId, string $account, int $amount, string $field, string $message): void
    {
        if ($amount > 0 && $this->cash($holderId, $account) < $amount) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
