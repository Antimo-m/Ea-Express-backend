<?php

namespace App\Http\Controllers;

use App\Actions\NotifyAccountingParticipants;
use App\Actions\RecordEconomicAudit;
use App\Http\Requests\PendingAccountRequest;
use App\Http\Requests\PendingAccountUpdateRequest;
use App\Http\Requests\PendingSettlementRequest;
use App\Models\Expense;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\PendingAccount;
use App\Models\User;
use App\OrderStatus;
use App\Support\AccountingPeriod;
use App\Support\Money;
use App\Support\OrderPrice;
use App\Support\PublicReferences;
use App\Support\ShippingEconomics;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PendingAccountController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->role === UserRole::Admin, 403);
        $data = $request->validate(['customer_id' => ['nullable', 'uuid', 'exists:users,slug'], 'slug' => ['nullable', 'uuid'], 'direction' => ['nullable', 'in:incoming,outgoing'], 'state' => ['nullable', 'in:outstanding,all,open,partially_paid,paid,cancelled'], 'q' => ['nullable', 'string', 'max:150'], 'sort' => ['nullable', 'in:recent,due,remaining'], 'order' => ['nullable', 'string', 'max:64']]);
        $selectedState = $data['state'] ?? (isset($data['slug']) ? 'all' : 'outstanding');
        $data = PublicReferences::ids($data);
        $query = PendingAccount::query()->when($data['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))->when($data['slug'] ?? null, fn ($q, $slug) => $q->where('slug', $slug))
            ->when($data['q'] ?? null, fn ($q, $term) => $q->where(fn ($search) => $search->where('subject', 'like', '%'.$term.'%')->orWhere('description', 'like', '%'.$term.'%')->orWhereHas('customer', fn ($customer) => $customer->where(fn ($identity) => $identity->where('name', 'like', '%'.$term.'%')->orWhere('email', 'like', '%'.$term.'%')->orWhere('business_description', 'like', '%'.$term.'%')))))
            ->when($selectedState === 'outstanding', fn ($q) => $q->whereIn('state', ['open', 'partially_paid']))
            ->when(! in_array($selectedState, ['outstanding', 'all']), fn ($q) => $q->where('state', $selectedState));
        $totals = (clone $query)->whereIn('state', ['open', 'partially_paid'])->selectRaw('direction, SUM(amount_cents - settled_cents) AS remaining')->groupBy('direction')->pluck('remaining', 'direction');
        $list = (clone $query)->when($data['direction'] ?? null, fn ($q, $direction) => $q->where('direction', $direction))
            ->with(['customer:id,slug,name,email,business_type,business_description,is_active', 'order:id,slug,reference,shipping_type', 'settlements' => fn ($q) => $q->with('user:id,slug,name')->latest()->orderByDesc('id')]);
        match ($data['sort'] ?? 'recent') {
            'due' => $list->orderByRaw('CASE WHEN due_on IS NULL THEN 1 ELSE 0 END')->orderBy('due_on'),
            'remaining' => $list->orderByRaw('(amount_cents - settled_cents) DESC'),
            default => $list->latest(),
        };
        $accounts = $list->orderByDesc('id')->paginate(20)->withQueryString();
        $customers = User::where('role', UserRole::Customer)->orderBy('name')->get(['id', 'slug', 'name', 'email', 'business_type', 'business_description', 'is_active']);

        $prefill = isset($data['order']) ? $this->orderPrefill($data['order']) : null;

        return view('pending.index', compact('accounts', 'totals', 'customers', 'selectedState', 'prefill'));
    }

    public function store(PendingAccountRequest $request): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::Admin, 403);
        $data = PublicReferences::ids($request->validated());
        $cents = Money::cents($data['amount']);
        abort_unless($cents > 0, 422, 'Importo maggiore di zero richiesto.');
        unset($data['amount']);
        DB::transaction(function () use ($data, $cents, $request): void {
            $period = AccountingPeriod::lock();
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->is_active && $actor->role === UserRole::Admin, 403);
            $period->assertOpen($data['occurred_on']);
            if (! empty($data['order_id'])) {
                $order = Order::query()->lockForUpdate()->findOrFail($data['order_id']);
                app(OrderPrice::class)->assertApproved($order);
                abort_if($order->payments()->where('amount_cents', '<', 0)->whereNull('original_entry_id')->exists(), 409, 'Storni storici senza collegamento: riconcilia i movimenti prima di registrare altri incassi.');
                $remaining = $order->price_cents - (int) PaymentEntry::where('order_id', $order->id)->sum('amount_cents');
                abort_if($order->receiptReversals()->whereNotNull('restored_at')->whereHas('payments', fn ($q) => $q->where('kind', 'refund'))->exists(), 409, 'Registra il nuovo incasso dopo rimborso dal Bilancio.');
                $this->assertLinkable($order, $data, $cents, $remaining);
                $data['customer_id'] = $order->customer_id;
            }
            abort_unless(User::whereKey($data['customer_id'])->where('role', UserRole::Customer)->lockForUpdate()->first(), 422, 'Seleziona un account cliente valido.');
            $account = PendingAccount::create([...$data, 'amount_cents' => $cents, 'created_by' => $request->user()->id]);
            app(RecordEconomicAudit::class)->handle($request->user(), $account, 'pending.created', null, $account->toArray());
        }, 3);

        return $this->response($request, 'Sospeso registrato.');
    }

    public function update(PendingAccountUpdateRequest $request, PendingAccount $account): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::Admin, 403);
        $data = PublicReferences::ids($request->validated());
        DB::transaction(function () use ($request, $account, $data): void {
            $period = AccountingPeriod::lock();
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->is_active && $actor->role === UserRole::Admin, 403);
            $locked = PendingAccount::query()->when($request->filled('id'), fn ($q) => $q->whereKey($request->integer('id')))->lockForUpdate()->findOrFail($account->id);
            abort_unless($locked->version === (int) $data['version'], 409, 'Sospeso aggiornato.');
            if ($data['action'] === 'assign') {
                abort_unless($locked->customer_id === null, 409, 'Il cliente associato non può essere cambiato.');
                abort_unless(User::whereKey($data['customer_id'])->where('role', UserRole::Customer)->lockForUpdate()->first(), 422, 'Seleziona un account cliente valido.');
                abort_if($locked->order_id && $locked->order->customer_id !== (int) $data['customer_id'], 422, 'Il cliente non corrisponde alla spedizione.');
                $before = $locked->toArray();
                $locked->customer_id = $data['customer_id'];
                $locked->version++;
                $locked->save();
                app(RecordEconomicAudit::class)->handle($request->user(), $locked, 'pending.assigned', $before, $locked->toArray());

                return;
            }
            abort_unless(in_array($locked->state, ['open', 'partially_paid']), 409, 'Sospeso chiuso.');
            $period->assertOpen($locked->occurred_on);
            $before = $locked->toArray();
            if ($data['action'] === 'cancel') {
                abort_if($locked->settled_cents > 0, 422, 'Un sospeso con pagamenti conserva i movimenti: non può essere annullato.');
                $locked->state = 'cancelled';
            } else {
                if (isset($data['amount'])) {
                    $amount = Money::cents($data['amount']);
                    abort_unless($amount > $locked->settled_cents && (! $locked->order_id || $amount === $locked->amount_cents), 422, 'L’importo deve superare quanto già saldato. Per gli ordini resta il prezzo concordato.');
                    $locked->amount_cents = $amount;
                }
                $locked->fill(collect($data)->only(['subject', 'description', 'due_on', 'notes'])->all());
            }
            $locked->version++;
            $locked->save();
            app(RecordEconomicAudit::class)->handle($request->user(), $locked, 'pending.'.$data['action'], $before, $locked->toArray());
        }, 3);

        return $this->response($request, 'Sospeso aggiornato.');
    }

    public function settle(PendingSettlementRequest $request, PendingAccount $account): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::Admin, 403);
        $data = PublicReferences::ids($request->validated());
        $data['note'] = '';
        $data['method'] = 'cash';
        $cents = Money::cents($data['amount']);
        DB::transaction(function () use ($request, $account, $data, $cents): void {
            $period = AccountingPeriod::lock();
            $actor = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($actor->is_active && $actor->role === UserRole::Admin, 403);
            $period->assertOpen(now());
            // Use the same lock order as direct receipts: order, then pending account.
            $order = $account->order_id ? Order::query()->lockForUpdate()->findOrFail($account->order_id) : null;
            $locked = PendingAccount::query()->lockForUpdate()->findOrFail($account->id);
            $existing = $locked->settlements()->where('submission_key', $data['submission_key'])->first();
            if ($existing) {
                abort_unless($existing->amount_cents === $cents && $existing->method === $data['method'] && (! $order || ($previous = PaymentEntry::where('pending_settlement_id', $existing->id)->first(['id', 'ea_amount_cents'])) && $previous->ea_amount_cents === app(ShippingEconomics::class)->retainedAmount($order, $cents, $data['ea_amount'] ?? null, $previous->id)) && $existing->note === $data['note'], 409, 'Chiave già utilizzata con dati diversi.');

                return;
            }
            abort_unless($locked->version === (int) $data['version'] && in_array($locked->state, ['open', 'partially_paid']), 409, 'Sospeso aggiornato o chiuso.');
            abort_unless($cents > 0 && $cents <= $locked->amount_cents - $locked->settled_cents, 422, 'Importo non valido o superiore al residuo.');
            $before = $locked->toArray();
            $settlement = $locked->settlements()->create(['user_id' => $request->user()->id, 'amount_cents' => $cents, 'method' => $data['method'], 'note' => $data['note'], 'submission_key' => $data['submission_key']]);
            if ($order) {
                app(OrderPrice::class)->assertApproved($order);
                abort_if($order->payments()->where('amount_cents', '<', 0)->whereNull('original_entry_id')->exists(), 409, 'Storni storici senza collegamento: riconcilia i movimenti prima di registrare altri incassi.');
                abort_unless($order->status === OrderStatus::Delivered && ! $order->paid_at && ! $order->receipt_voided_at, 409, 'La spedizione non è saldabile.');
                $entry = new PaymentEntry;
                $entry->order_id = $order->id;
                $entry->user_id = $request->user()->id;
                $entry->amount_cents = $cents;
                $entry->kind = 'receipt';
                $entry->cash_amount_cents = $cents;
                $entry->ea_amount_cents = app(ShippingEconomics::class)->retainedAmount($order, $cents, $data['ea_amount'] ?? null);
                $entry->method = $data['method'];
                $entry->note = $data['note'];
                $entry->pending_settlement_id = $settlement->id;
                $entry->save();
                app(RecordEconomicAudit::class)->handle($request->user(), $entry, 'payment.received', null, $entry->toArray());
                $paid = (int) PaymentEntry::where('order_id', $order->id)->sum('amount_cents');
                abort_if($paid > $order->price_cents, 409, 'Il totale supererebbe il prezzo concordato.');
                if ($paid === $order->price_cents) {
                    $order->paid_at = now();
                    $order->paid_by = $request->user()->id;
                }
                $order->version++;
                $order->save();
                app(NotifyAccountingParticipants::class)->handle($order, 'Pagamento registrato: '.Money::format($cents), $request->user()->id);
            } elseif ($locked->direction === 'outgoing') {
                $expense = new Expense(['description' => mb_substr($locked->subject.' — '.$locked->description, 0, 200), 'spent_on' => now('Europe/Rome')->toDateString()]);
                $expense->user_id = $request->user()->id;
                $expense->amount_cents = $cents;
                $expense->pending_settlement_id = $settlement->id;
                $expense->save();
                app(RecordEconomicAudit::class)->handle($request->user(), $expense, 'expense.created', null, $expense->toArray());
            }
            app(RecordEconomicAudit::class)->handle($request->user(), $settlement, 'settlement.created', null, $settlement->toArray());
            $locked->refreshSettlementState();
            $locked->version++;
            $locked->save();
            app(RecordEconomicAudit::class)->handle($request->user(), $locked, 'pending.settled', $before, [...$locked->toArray(), 'settlement_id' => $settlement->id]);
        }, 3);

        return $this->response($request, 'Pagamento registrato una sola volta nel bilancio.');
    }

    /**
     * Regole approvate per collegare un sospeso a una spedizione, ciascuna con il proprio messaggio:
     * in entrata, consegna effettuata, non incassata né stornata, un solo sospeso, stesso cliente, residuo esatto.
     * Tariffa approvata e presente sono già verificate da OrderPrice::assertApproved().
     *
     * @param  array<string, mixed>  $data
     */
    private function assertLinkable(Order $order, array $data, int $cents, int $remaining): void
    {
        $reference = $order->reference;
        $fail = fn (string $field, string $message): never => throw ValidationException::withMessages([$field => $message]);
        if ($data['direction'] !== 'incoming') {
            $fail('direction', 'Un sospeso collegato a una spedizione è sempre in entrata: è il cliente a dover pagare la tariffa.');
        }
        if ($order->status !== OrderStatus::Delivered) {
            $fail('order_id', 'La spedizione '.$reference.' non è ancora consegnata (stato: '.$order->status->label().'). Il sospeso si collega solo a una consegna effettuata e non incassata.');
        }
        if ($order->receipt_voided_at) {
            $fail('order_id', 'L’incasso della spedizione '.$reference.' è stornato: ripristinalo dal Bilancio prima di creare un sospeso.');
        }
        if ($order->paid_at) {
            $fail('order_id', 'La spedizione '.$reference.' risulta già incassata: non c’è un residuo da seguire.');
        }
        abort_if(PendingAccount::where('order_id', $order->id)->exists(), 409, 'Esiste già un sospeso per questa spedizione.');
        if ((int) $data['customer_id'] !== $order->customer_id) {
            $fail('customer_id', 'Il cliente scelto non corrisponde alla spedizione '.$reference.'.');
        }
        if ($remaining !== $cents) {
            $fail('amount', 'L’importo deve essere il residuo esatto della spedizione '.$reference.': '.Money::format($remaining).'.'
                .($order->shipping_type === 'external' ? ' Per le spedizioni fuori regione è la tariffa pagata dal cliente, non il margine EA-Express.' : ''));
        }
    }

    /**
     * Dati per «Crea sospeso» dalla riga del Bilancio: cliente, codice e residuo della spedizione. Il controllo resta alla registrazione.
     * Una spedizione che ha già il suo sospeso non riapre il modulo (per esempio ricaricando la pagina dopo averlo registrato).
     *
     * @return array{customer: ?string, order: string, amount: ?string, subject: string, description: string}|null
     */
    private function orderPrefill(string $code): ?array
    {
        $order = Order::findByCode($code);
        if (! $order || PendingAccount::where('order_id', $order->id)->exists()) {
            return null;
        }
        $remaining = $order->price_cents === null ? null : $order->price_cents - (int) PaymentEntry::where('order_id', $order->id)->sum('amount_cents');
        $delivered = $order->delivered_at ? ' consegnata il '.$order->delivered_at->timezone('Europe/Rome')->format('d/m/Y') : '';

        return [
            'customer' => $order->customer?->slug,
            'order' => $order->reference,
            'amount' => $remaining !== null && $remaining > 0 ? number_format($remaining / 100, 2, '.', '') : null,
            'subject' => 'Spedizione '.$order->reference,
            'description' => 'Residuo della tariffa della spedizione '.$order->reference.$delivered.'.',
        ];
    }

    /** @return array<string,array<mixed>> */
    private function response(Request $request, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['message' => $message, 'redirect' => route('pending.index')]) : redirect()->route('pending.index')->with('status', $message);
    }
}
