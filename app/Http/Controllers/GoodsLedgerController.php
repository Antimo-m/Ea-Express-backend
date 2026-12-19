<?php

namespace App\Http\Controllers;

use App\GoodsPickupMode;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Rules\PlainText;
use App\Support\AccountingPeriod;
use App\Support\GoodsLedger;
use App\Support\Money;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Operazioni dell'admin sul registro della merce: per ordine (modalità di ritiro, riscossione, recupero dell'anticipo,
 * pagamento al negozio) e per rider (fondo aziendale, versamenti, rimborsi). Ogni operazione è atomica e idempotente.
 */
class GoodsLedgerController extends Controller
{
    private const Amount = ['required', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'];

    public function order(Request $request, Order $order, GoodsLedger $ledger): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:record_pickup,reverse_pickup,collect,recover_advance,pay_store'],
            'version' => ['required', 'integer', 'min:1'],
            'goods_pickup' => ['exclude_unless:action,record_pickup', 'required', Rule::enum(GoodsPickupMode::class)],
            'note' => ['exclude_unless:action,reverse_pickup', 'required', 'string', 'min:5', 'max:500', new PlainText(multiline: true)],
            'holder' => ['exclude_unless:action,collect,recover_advance,pay_store', 'required', 'string', 'max:40'],
            'amount' => ['exclude_unless:action,pay_store', ...self::Amount],
            'submission_key' => ['exclude_unless:action,recover_advance,pay_store', 'required', 'uuid'],
        ], ['note.min' => 'Indica il motivo della rettifica (almeno :min caratteri).']);
        $message = DB::transaction(function () use ($request, $order, $ledger, $data): string {
            AccountingPeriod::lock()->assertOpen(now());
            $admin = User::lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($admin->is_active && $admin->role === UserRole::Admin, 403);
            $holder = $this->holder($data['holder'] ?? null);
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            // Le operazioni con chiave di invio restano idempotenti anche se la versione è già cambiata dopo il primo invio.
            if ($locked->version !== (int) $data['version'] && ! in_array($data['action'], ['recover_advance', 'pay_store'], true)) {
                abort(409, 'Dati aggiornati da un’altra operazione: ricarica la pagina.');
            }
            $message = match ($data['action']) {
                'record_pickup' => $this->recordPickup($ledger, $admin, $locked, GoodsPickupMode::from($data['goods_pickup'])),
                'reverse_pickup' => $this->reversePickup($ledger, $admin, $locked, $data['note']),
                'collect' => $ledger->recordCollection($admin, $locked, $holder) ? 'Riscossione della merce registrata.' : 'La riscossione della merce era già registrata.',
                'recover_advance' => 'Anticipo restituito dal negozio: '.Money::format($ledger->recoverAdvance($admin, $locked, $holder, $data['submission_key'])->amount_cents).'.',
                'pay_store' => 'Pagamento al negozio registrato: '.Money::format($ledger->payStore($admin, $locked, Money::cents((string) $data['amount']), $holder, $data['submission_key'])->amount_cents).'.',
            };
            $locked->version++;
            $locked->save();

            return $message;
        }, 3);

        return $request->expectsJson() ? response()->json(['message' => $message, 'redirect' => route('orders.show', $order)]) : redirect()->route('orders.show', $order)->with('status', $message);
    }

    public function rider(Request $request, User $rider, GoodsLedger $ledger): RedirectResponse|JsonResponse
    {
        abort_unless(in_array($rider->role, [UserRole::Rider, UserRole::Admin], true), 404);
        $data = $request->validate([
            'action' => ['required', 'in:assign_fund,return_fund,deposit,reimburse'],
            'amount' => ['exclude_if:action,deposit', ...self::Amount],
            'company_amount' => ['exclude_unless:action,deposit', 'nullable', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'],
            'store_amount' => ['exclude_unless:action,deposit', 'nullable', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'],
            'method' => ['exclude_unless:action,reimburse', 'required', 'in:cash,offset'],
            'submission_key' => ['required', 'uuid'],
        ]);
        $message = DB::transaction(function () use ($request, $rider, $ledger, $data): string {
            AccountingPeriod::lock()->assertOpen(now());
            [$admin, $lockedRider] = $this->lockUsers($request->user()->id, $rider->id);
            abort_unless($admin->is_active && $admin->role === UserRole::Admin, 403);
            $amount = isset($data['amount']) ? Money::cents((string) $data['amount']) : 0;

            return match ($data['action']) {
                'assign_fund' => 'Fondo aziendale consegnato: '.Money::format($ledger->assignFund($admin, $lockedRider, $amount, $data['submission_key'])->amount_cents).'.',
                'return_fund' => 'Fondo aziendale restituito: '.Money::format($ledger->returnFund($admin, $lockedRider, $amount, $data['submission_key'])->amount_cents).'.',
                'deposit' => 'Versamento registrato: '.Money::format($ledger->receiveDeposit($admin, $lockedRider, Money::cents((string) (($data['company_amount'] ?? null) ?: '0')), Money::cents((string) (($data['store_amount'] ?? null) ?: '0')), $data['submission_key'])->amount_cents).'.',
                'reimburse' => 'Rimborso registrato: '.Money::format($ledger->reimburseRider($admin, $lockedRider, $amount, $data['method'], $data['submission_key'])->amount_cents).'.',
            };
        }, 3);
        $back = route('rider-operations.show', $rider);

        return $request->expectsJson() ? response()->json(['message' => $message, 'redirect' => $back]) : redirect($back)->with('status', $message);
    }

    private function recordPickup(GoodsLedger $ledger, User $admin, Order $order, GoodsPickupMode $mode): string
    {
        abort_if(in_array($order->status, [OrderStatus::Received, OrderStatus::Accepted, OrderStatus::PickupScheduled, OrderStatus::RiderArriving], true), 409, 'La modalità si indica al ritiro: il pacco non risulta ancora ritirato.');
        $ledger->recordPickup($admin, $order, $mode);

        return 'Modalità di ritiro registrata: '.$mode->label().'.';
    }

    private function reversePickup(GoodsLedger $ledger, User $admin, Order $order, string $reason): string
    {
        $ledger->reversePickup($admin, $order, $reason);

        return 'Modalità di ritiro rettificata: registrala di nuovo con quella corretta.';
    }

    /** Detentore del denaro: «office» per la sede, altrimenti lo slug di un rider o dell'admin. */
    private function holder(?string $choice): ?int
    {
        if ($choice === null || $choice === 'office') {
            return null;
        }
        $holder = User::where('slug', $choice)->whereIn('role', [UserRole::Rider->value, UserRole::Admin->value])->value('id');
        if (! $holder) {
            throw ValidationException::withMessages(['holder' => 'Scegli un rider oppure la sede.']);
        }

        return $holder;
    }

    /** Blocca gli utenti per id crescente, come nell'ordine globale dei blocchi. @return array{User, User} */
    private function lockUsers(int $adminId, int $riderId): array
    {
        $users = User::whereIn('id', [$adminId, $riderId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$users[$adminId], $users[$riderId]];
    }
}
