<?php

namespace App\Actions;

use App\Custody;
use App\GoodsPayment;
use App\GoodsPickupMode;
use App\LogisticsEventType;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Support\AccountingPeriod;
use App\Support\DeliveryDeadline;
use App\Support\GoodsLedger;
use App\Support\Money;
use App\Support\OperationalAssignees;
use App\Support\OrderPrice;
use App\Support\RecipientRisk;
use App\Support\RiderOperations;
use App\UserRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TransitionOrder
{
    public function __construct(private NotifyOrderParticipants $notify, private RecordOrderMail $mail, private RecordLogisticsEvent $history) {}

    /** @param array<string, mixed> $data */
    public function handle(Order $order, User $user, array $data): void
    {
        DB::transaction(function () use ($order, $user, $data) {
            // Una spedizione a 0 € registra il proprio incasso alla consegna: il controllo contabile si blocca prima di utente e ordine.
            // Anche il ritiro di una merce da pagare alla consegna scrive nel registro della merce: stesso blocco, preso per primo.
            $goodsPickup = ($data['status'] ?? null) === OrderStatus::PickedUp->value && Order::whereKey($order->id)->where('goods_payment', GoodsPayment::CashOnDelivery->value)->whereNull('goods_pickup_mode')->exists();
            $accounting = $goodsPickup || (($data['status'] ?? null) === OrderStatus::Delivered->value && Order::whereKey($order->id)->where('price_cents', 0)->exists())
                ? AccountingPeriod::lock() : null;
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($user->is_active && $user->isStaff(), 403);
            $rider = null;
            $deliveryRider = null;
            if (($data['status'] ?? null) === OrderStatus::Accepted->value) {
                abort_unless($user->role === UserRole::Admin, 403);
                $field = $order->usesLogistics() ? 'pickup_rider_id' : 'rider_id';
                $rider = app(OperationalAssignees::class)->query($user)->lockForUpdate()->find($data[$field] ?? 0);
                if (! $rider) {
                    throw ValidationException::withMessages([$field => $order->usesLogistics() ? 'Seleziona un Rider di ritiro attivo e disponibile.' : 'Seleziona un Rider attivo e disponibile.']);
                }
                if ($order->usesLogistics() && ! empty($data['delivery_rider_id'])) {
                    $deliveryRider = app(OperationalAssignees::class)->query($user)->lockForUpdate()->find($data['delivery_rider_id']);
                    if (! $deliveryRider) {
                        throw ValidationException::withMessages(['delivery_rider_id' => 'Seleziona un Rider di spedizione attivo e disponibile.']);
                    }
                }
            }
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            Gate::forUser($user)->authorize('update', $locked);
            $next = OrderStatus::from($data['status']);
            if ($locked->usesLogistics() && $locked->version === (int) $data['version'] && $locked->isOpen() && in_array($next, [OrderStatus::InTransit, OrderStatus::OutForDelivery, OrderStatus::Delivered], true) && ! $locked->heldByDeliveryRider()) {
                throw ValidationException::withMessages(['status' => $locked->delivery_rider_id === null
                    ? 'Manca il Rider di spedizione: l’ordine attende l’assegnazione dell’amministrazione.'
                    : 'Il pacco non risulta in mano al Rider di spedizione: serve prima la presa in carico.']);
            }
            if ($locked->version !== (int) $data['version'] || ! in_array($next, $locked->allowedTransitions(), true)) {
                throw ValidationException::withMessages(['status' => 'L’ordine è cambiato o il passaggio non è consentito. Ricarica la pagina.']);
            }
            if ($next === OrderStatus::Cancelled && $user->role !== UserRole::Admin) {
                throw ValidationException::withMessages(['status' => 'Solo l’amministrazione può annullare un ordine. Segnala il problema all’Admin.']);
            }
            Validator::make($data, ['estimated_at' => ['prohibited_unless:status,rescheduled', 'required_if:status,rescheduled', 'nullable', 'date_format:Y-m-d\\TH:i', 'after:'.now('Europe/Rome')->format('Y-m-d H:i:s')]])->validate();
            if (! in_array($next, [OrderStatus::Received, OrderStatus::Rejected, OrderStatus::Cancelled, OrderStatus::DeliveryIssue], true)) {
                if ($next !== OrderStatus::Accepted || $locked->pricing_version === 1) {
                    app(OrderPrice::class)->assertApproved($locked, $next === OrderStatus::Accepted, allowUnpricedLegacy: true);
                }
                if ($next !== OrderStatus::Accepted && ($locked->pricing_version === 1 || $locked->usesLogistics())) {
                    abort_unless($locked->rider_id !== null, 409, 'Assegna prima un Rider.');
                }
            }
            if ($locked->status === OrderStatus::Rejected && ! $locked->recoverable()) {
                throw ValidationException::withMessages(['status' => 'Il recupero è consentito soltanto entro un’ora dal rifiuto.']);
            }
            if ($locked->shipping_type === 'external' && $next === OrderStatus::Accepted) {
                abort_unless($locked->quoted_price_cents !== null, 409, 'Configura prima la tariffa fuori regione.');
            }
            if ($next === OrderStatus::PickedUp && $locked->needsGoodsPickupMode()) {
                // Merce da pagare alla consegna: chi ritira dichiara se l'ha pagata al negozio (con quale denaro) o se è in contrassegno.
                $mode = GoodsPickupMode::tryFrom((string) ($data['goods_pickup'] ?? ''));
                if (! $mode) {
                    throw ValidationException::withMessages(['goods_pickup' => 'Indica come prendi la merce: pagata al negozio oppure in contrassegno.']);
                }
                abort_unless($accounting, 409, 'Dati aggiornati da un’altra operazione: ricarica la pagina.');
                $accounting->assertOpen(now());
                app(GoodsLedger::class)->recordPickup($user, $locked, $mode);
            }
            if ($next === OrderStatus::Delivered && $locked->needsGoodsPickupMode()) {
                throw ValidationException::withMessages(['status' => 'Manca la modalità di ritiro della merce: l’amministrazione deve registrarla prima della consegna.']);
            }
            // Il contrassegno proposto dal negozio diventa riscuotibile solo con la conferma esplicita dell'importo esatto.
            if ($next === OrderStatus::Accepted && $locked->awaitsCodConfirmation()) {
                if ((int) ($data['cod_confirmation'] ?? 0) !== $locked->cod_amount_cents) {
                    throw ValidationException::withMessages(['cod_confirmation' => 'Conferma l’importo da riscuotere per la merce proposto dal negozio ('.Money::format($locked->cod_amount_cents).').']);
                }
                $locked->cod_confirmed_at = now();
                $locked->cod_confirmed_by = $user->id;
                app(RecordEconomicAudit::class)->handle($user, $locked, 'goods.cod_confirmed', ['cod_amount_cents' => $locked->cod_amount_cents, 'cod_confirmed' => false], ['cod_amount_cents' => $locked->cod_amount_cents, 'cod_confirmed' => true]);
            }
            if ($locked->shipping_type === 'external' && $next === OrderStatus::Delivered) {
                $locked->carrier_status = 'delivered';
            }
            $logistics = RecordLogisticsEvent::snapshot($locked);
            $operatingRider = $locked->rider_id;
            if ($next === OrderStatus::Accepted) {
                $beforeAssignment = $locked->only(['rider_id', 'assigned_by', 'assigned_at']);
                $locked->rider_id = $rider->id;
                if ($locked->usesLogistics()) {
                    app(AssignOrderRider::class)->initial($user, $locked, $rider, $deliveryRider);
                }
                $operatingRider = $rider->id;
                $locked->assigned_by = $user->id;
                $locked->assigned_at = now();
                app(RecordEconomicAudit::class)->handle($user, $locked, 'rider.assigned', $beforeAssignment, $locked->only(['rider_id', 'assigned_by', 'assigned_at']));
                if ($locked->pricing_version === 1) {
                    $before = ['price_cents' => $locked->price_cents, 'price_state' => $locked->price_state];
                    if ($locked->price_state !== 'agreed') {
                        $locked->price_cents = $locked->quoted_price_cents;
                    }
                    $locked->price_state = 'agreed';
                    app(RecordEconomicAudit::class)->handle($user, $locked, 'price.confirmed', $before, ['price_cents' => $locked->price_cents, 'price_state' => 'agreed']);
                } else {
                    $locked->price_cents = Money::cents($data['price']);
                }
            }
            if ($next === OrderStatus::Rejected) {
                $locked->rejected_at = now();
                $locked->rejected_by = $user->id;
            }
            if ($next === OrderStatus::Received) {
                $locked->rejected_at = null;
                $locked->rejected_by = null;
            }
            if ($next === OrderStatus::RiderArriving && ! $locked->tracking_started_at) {
                $locked->tracking_started_at = now();
            }
            if ($next === OrderStatus::Delivered) {
                $locked->delivered_at = now();
            }
            if ($locked->usesLogistics()) {
                $this->moveCustody($locked, $next);
            }
            $previousEstimate = $locked->estimated_at?->toIso8601String();
            $previousDeadline = $next === OrderStatus::Rescheduled ? app(DeliveryDeadline::class)->forOrder($locked)['at'] : null;
            if ($next === OrderStatus::Rescheduled) {
                $locked->estimated_at = Carbon::parse($data['estimated_at'], 'Europe/Rome')->utc();
            } elseif (! in_array($next->value, OrderStatus::closed(), true)) {
                $locked->estimated_at = null;
            }
            if ($next === OrderStatus::DeliveryAttempted) {
                app(RecipientRisk::class)->record($locked, $user);
            }
            if ($next === OrderStatus::Cancelled && ($data['cancellation_reason'] ?? 'other') === 'recipient_absent') {
                if ($locked->status !== OrderStatus::DeliveryAttempted && ! $locked->events()->whereIn('status', [OrderStatus::OutForDelivery->value, OrderStatus::DeliveryAttempted->value])->exists()) {
                    throw ValidationException::withMessages(['cancellation_reason' => 'Registra prima il tentativo di consegna al destinatario.']);
                }
                app(RecipientRisk::class)->record($locked, $user);
            }
            if ($next === OrderStatus::Cancelled && ($data['cancellation_reason'] ?? null) === 'recipient') {
                app(RecipientRisk::class)->record($locked, $user, 'recipient_cancelled');
            }
            // Il motivo di una sospensione è scritto per il cliente: lo vede nel portale e nella pagina di tracking.
            $publicNote = $data['public_note'] ?? ($next === OrderStatus::DeliveryIssue && filled($data['note'] ?? null) ? Str::limit($data['note'], 500, '…') : null);
            $locked->status = $next;
            if ($next === OrderStatus::Delivered && $accounting?->isOpen(now())) {
                app(ManageReceipt::class)->registerZero($user, $locked);
            }
            $locked->version++;
            $locked->save();
            if ($locked->usesLogistics()) {
                $this->recordLogistics($locked, $user, $next, $logistics, $operatingRider, $data);
            }
            $locked->events()->create(['rider_id' => $operatingRider, 'operational_zone' => app(RiderOperations::class)->zone($locked), 'user_id' => $user->id, 'status' => $next, 'note' => $data['note'] ?? null, 'public_note' => $publicNote, 'schedule_change' => $next === OrderStatus::Rescheduled ? ['before' => ['estimated_at' => $previousEstimate, 'deadline_at' => $previousDeadline], 'after' => ['estimated_at' => $locked->estimated_at->toIso8601String()]] : null]);
            if ($next === OrderStatus::Delivered) {
                $this->mail->handle($locked, 'delivered');
            }
            $this->notify->handle($locked, $next === OrderStatus::DeliveryIssue && $publicNote ? Str::limit($next->label().': '.$publicNote, 160, '…') : $next->label(), $user->id);
        }, 3);
    }

    /** Effetti fisici del passaggio: il pacco si sposta solo con il ritiro e con la consegna. */
    private function moveCustody(Order $order, OrderStatus $next): void
    {
        if ($next === OrderStatus::PickedUp) {
            $order->custody = Custody::Rider;
            $order->custody_rider_id = $order->pickup_rider_id;
            $order->picked_up_at = now();
        } elseif ($next === OrderStatus::InTransit) {
            $order->dispatched_at = now();
        } elseif ($next === OrderStatus::Delivered) {
            $order->custody = Custody::Recipient;
            $order->custody_rider_id = null;
        } elseif ($next === OrderStatus::Cancelled && $order->picked_up_at !== null) {
            // L'annullamento commerciale non sposta il pacco: resta dov'è finché non viene restituito.
            $order->rider_id = null;
            $order->dispatched_at = null;
        }
    }

    /**
     * @param  array{status_before: string, custody_before: ?string, custody_rider_before_id: ?int}  $before
     * @param  array<string, mixed>  $data
     */
    private function recordLogistics(Order $order, User $user, OrderStatus $next, array $before, ?int $riderId, array $data): void
    {
        $type = match ($next) {
            OrderStatus::PickedUp => LogisticsEventType::PickedUp,
            OrderStatus::InTransit => LogisticsEventType::Departed,
            OrderStatus::Delivered => LogisticsEventType::Delivered,
            OrderStatus::Cancelled => LogisticsEventType::Cancelled,
            default => null,
        };
        if ($type) {
            $this->history->handle($order, $user, $type, $before, $riderId, reason: $next === OrderStatus::Cancelled ? ($data['note'] ?? null) : null);
        }
        if ($next === OrderStatus::Cancelled && $order->picked_up_at !== null) {
            $cause = in_array($data['cancellation_reason'] ?? null, ['store', 'recipient'], true) ? $data['cancellation_reason'] : 'other';
            app(ManageOrderReturn::class)->open($user, $order, $cause, (string) ($data['note'] ?? ''), $before);
        }
    }
}
