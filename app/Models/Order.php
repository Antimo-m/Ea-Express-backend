<?php

namespace App\Models;

use App\Custody;
use App\GoodsPayment;
use App\GoodsPickupMode;
use App\OrderStatus;
use App\ShippingPayer;
use App\Support\HasPublicSlug;
use App\Support\ReceiptLedger;
use App\Support\RecipientCharge;
use App\UserRole;
use Carbon\CarbonInterface;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

#[Fillable(['shipping_type', 'delivery_province', 'delivery_region', 'weight_kg', 'max_dimension_cm', 'delivery_zone', 'pickup_street_number', 'pickup_postal_code', 'delivery_street_number', 'delivery_postal_code', 'package_type', 'package_description', 'packages', 'store_name', 'contact_email', 'recipient_name', 'recipient_phone', 'pickup_address', 'pickup_city', 'delivery_address', 'delivery_city', 'pickup_date', 'pickup_from', 'pickup_to', 'delivery_window', 'parcel_count', 'content_description', 'category', 'urgency', 'notes', 'customer_notes', 'sender_type', 'business_type', 'business_description'])]
#[Hidden(['delay_reported_at', 'delay_reported_by', 'gps_session_id', 'pickup_point', 'delivery_point', 'tracking_token', 'conversation_token', 'carrier_cost_cents'])]
class Order extends Model
{
    /** Flusso con Rider di ritiro e Rider di spedizione; NULL indica il flusso precedente con un solo Rider. */
    public const int LogisticsVersion = 1;

    public const RiderLockedMessage = 'Il pacco è già stato ritirato: il Rider assegnato non può più essere cambiato.';

    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    use HasPublicSlug;

    /** Dati del destinatario sostituiti nella sola copia in memoria: l'istanza non può essere salvata. */
    private bool $recipientMasked = false;

    protected $attributes = ['version' => 1, 'shipping_type' => 'regional', 'carrier_cost_cents' => 0];

    protected static function booted(): void
    {
        static::saving(function (self $order): void {
            if ($order->recipientMasked) {
                throw new LogicException('Un ordine con i dati del destinatario oscurati serve solo per la visualizzazione.');
            }
        });
    }

    protected function casts(): array
    {
        return ['goods_payment' => GoodsPayment::class, 'goods_pickup_mode' => GoodsPickupMode::class, 'shipping_payer' => ShippingPayer::class, 'cod_amount_cents' => 'integer', 'cod_confirmed_at' => 'datetime', 'logistics_version' => 'integer', 'custody' => Custody::class, 'picked_up_at' => 'datetime', 'warehoused_at' => 'datetime', 'dispatched_at' => 'datetime', 'delay_reported_at' => 'datetime', 'pickup_point' => 'array', 'delivery_point' => 'array', 'assigned_at' => 'datetime', 'carrier_cost_cents' => 'integer', 'carrier_handed_at' => 'datetime', 'estimated_delivery_from' => 'date', 'estimated_delivery_to' => 'date', 'weight_kg' => 'decimal:2', 'max_dimension_cm' => 'decimal:2', 'pickup_reminded_on' => 'date', 'receipt_voided_at' => 'datetime', 'pricing_version' => 'integer', 'quoted_price_cents' => 'integer', 'rate_snapshot' => 'array', 'payment_proposed_at' => 'datetime', 'payment_confirmed_at' => 'datetime', 'packages' => 'array', 'conversation_expires_at' => 'datetime', 'status' => OrderStatus::class, 'pickup_date' => 'date', 'rejected_at' => 'datetime', 'tracking_started_at' => 'datetime', 'delivered_at' => 'datetime', 'paid_at' => 'datetime', 'estimated_at' => 'datetime', 'price_cents' => 'integer', 'parcel_value_cents' => 'integer', 'version' => 'integer'];
    }

    /** @return array{state: string, label: string, paid_at: ?string, amount_cents: int, remaining_cents: ?int} */
    public function receiptData(): array
    {
        if (! array_key_exists('payments_count', $this->getAttributes())) {
            $this->loadCount('payments')->loadSum('payments', 'amount_cents')
                ->loadSum('payments as receipt_cash_cents', DB::raw(ReceiptLedger::CashExpression))
                ->loadExists(['payments as refunded' => fn ($query) => $query->verifiedRefund()]);
        }
        $net = max(0, (int) $this->payments_sum_amount_cents);
        $remaining = $this->price_cents === null ? null : max(0, $this->price_cents - $net);
        $state = match (true) {
            (bool) $this->refunded && (int) $this->receipt_cash_cents <= 0 && $net === 0 => 'refunded',
            $this->receipt_voided_at !== null => 'voided',
            $net > 0 && $remaining > 0 => 'partial',
            $net > 0, $this->price_cents === 0 && $this->paid_at !== null => 'paid',
            default => 'unrecorded',
        };

        return [
            'state' => $state,
            'label' => match ($state) {
                'refunded' => 'Incasso rimborsato', 'voided' => 'Incasso stornato', 'partial' => 'Incasso parziale',
                'paid' => 'Incasso effettivo registrato', default => 'Incasso da registrare',
            },
            'paid_at' => $state === 'paid' ? $this->paid_at?->toIso8601String() : null,
            'amount_cents' => in_array($state, ['voided', 'refunded'], true) ? 0 : $net,
            'remaining_cents' => $remaining,
        ];
    }

    #[Scope]
    protected function withReceiptStatus(Builder $query): void
    {
        $query->withCount('payments')->withSum('payments', 'amount_cents')
            ->withSum('payments as receipt_cash_cents', DB::raw(ReceiptLedger::CashExpression))
            ->withExists(['payments as refunded' => fn ($payments) => $payments->verifiedRefund()]);
    }

    /** Precarica gli imprevisti di consegna usati da customerCanPrintLabel(), evitando una query per ordine. */
    #[Scope]
    protected function withLabelEligibility(Builder $query): void
    {
        $query->withExists(['events as delivery_anomaly' => fn (Builder $events) => $events->whereIn('status', OrderStatus::deliveryAnomalies())]);
    }

    /** Ordini di cui il cliente può stampare l'etichetta: confermati, non ancora consegnati e senza imprevisti registrati. */
    #[Scope]
    protected function labelPrintableByCustomer(Builder $query): void
    {
        $query->where('orders.parcel_count', '>', 0)->whereIn('orders.status', OrderStatus::customerLabelPrintable())
            ->whereDoesntHave('events', fn (Builder $events) => $events->whereIn('status', OrderStatus::deliveryAnomalies()));
    }

    public function customerCanPrintLabel(): bool
    {
        if ($this->parcel_count < 1 || ! in_array($this->status, OrderStatus::customerLabelPrintable(), true)) {
            return false;
        }
        $anomaly = array_key_exists('delivery_anomaly', $this->getAttributes())
            ? (bool) $this->getAttribute('delivery_anomaly')
            : $this->events()->whereIn('status', OrderStatus::deliveryAnomalies())->exists();

        return ! $anomaly;
    }

    /** Lo staff stampa l'etichetta dall'accettazione in poi, anche se l'ordine viene poi annullato. */
    public function staffCanPrintLabel(): bool
    {
        return ! in_array($this->status, [OrderStatus::Received, OrderStatus::Rejected], true);
    }

    public function priceTone(): string
    {
        return match ($this->price_state) {
            'agreed' => 'green', 'rejected', 'cancelled' => 'danger', default => 'blue',
        };
    }

    /** Totale storico (valore dichiarato più tariffa): resta solo per gli ordini creati prima del pagamento della merce. */
    public function totalCents(): ?int
    {
        return $this->price_cents === null ? null : ($this->parcel_value_cents ?? 0) + $this->price_cents;
    }

    /**
     * Quanto paga il destinatario alla consegna, calcolato solo dal server. Null per gli ordini creati prima della funzione.
     *
     * @return array{goods_payment: string, shipping_payer: string, goods_cents: int, tariff_cents: ?int, total_cents: ?int, cod_confirmed: bool}|null
     */
    public function recipientCharge(): ?array
    {
        return RecipientCharge::forOrder($this);
    }

    public function financeOperations(): HasMany
    {
        return $this->hasMany(FinanceOperation::class);
    }

    /** Merce da pagare alla consegna non ancora presa in carico: al ritiro il rider indica se l'ha pagata o se è in contrassegno. */
    public function needsGoodsPickupMode(): bool
    {
        return $this->goods_payment === GoodsPayment::CashOnDelivery && $this->goods_pickup_mode === null;
    }

    public function awaitsCodConfirmation(): bool
    {
        return $this->goods_payment === GoodsPayment::CashOnDelivery && $this->cod_confirmed_at === null;
    }

    public function priceProposals(): HasMany
    {
        return $this->hasMany(ShippingPriceProposal::class);
    }

    /** @return array{pickup_date: string, pickup_from: string, pickup_to: string} */
    public function pickupSchedule(): array
    {
        return ['pickup_date' => $this->pickup_date->toDateString(), 'pickup_from' => substr($this->pickup_from, 0, 5), 'pickup_to' => substr($this->pickup_to, 0, 5)];
    }

    #[Scope]
    protected function awaitingPickup(Builder $query): void
    {
        $query->whereIn('status', [OrderStatus::Received, OrderStatus::Accepted, OrderStatus::PickupScheduled, OrderStatus::RiderArriving, OrderStatus::DeliveryIssue, OrderStatus::Rescheduled])
            ->whereDoesntHave('events', fn ($events) => $events->where('status', OrderStatus::PickedUp));
    }

    public function customerEditable(): bool
    {
        return $this->status === OrderStatus::Received && $this->rider_id === null;
    }

    /**
     * Stato del prezzo mostrato al cliente nel portale.
     *
     * Il prezzo è «concordato» solo quando l'ordine è stato accettato dal rider e la tariffa risulta
     * accettata secondo il flusso esistente (checkout o proposta confermata dal cliente). Prima di
     * allora il prezzo finale è presentato come 0,00 € e la tariffa del listino resta «prevista»:
     * è solo presentazione, price_cents e price_state (usati da incassi e bilancio) non cambiano.
     *
     * @return array{label: string, tone: string, agreed_price_cents: int|null}
     */
    public function customerPriceStatus(): array
    {
        if ($this->pricing_version !== 1) {
            return ['label' => $this->priceLabel(), 'tone' => $this->priceTone(), 'agreed_price_cents' => $this->price_cents];
        }
        // In magazzino o durante una sostituzione nessun Rider può operare: vale comunque l'assegnazione già registrata.
        $acceptedByRider = ($this->rider_id !== null || $this->assigned_at !== null) && ! in_array($this->status, [OrderStatus::Received, OrderStatus::Rejected], true);

        return match (true) {
            $this->price_state === 'awaiting_customer' => ['label' => 'Nuova proposta', 'tone' => 'blue', 'agreed_price_cents' => null],
            $this->price_state === 'rejected' => ['label' => 'Proposta rifiutata', 'tone' => 'danger', 'agreed_price_cents' => null],
            $this->price_state === 'unavailable' => ['label' => 'Tariffa da verificare', 'tone' => 'blue', 'agreed_price_cents' => null],
            $this->price_state === 'agreed' && $acceptedByRider => ['label' => 'Prezzo accettato', 'tone' => 'green', 'agreed_price_cents' => $this->price_cents],
            in_array($this->status, [OrderStatus::Cancelled, OrderStatus::Rejected], true) => ['label' => 'Non concordato', 'tone' => 'danger', 'agreed_price_cents' => null],
            default => ['label' => 'Da confermare', 'tone' => 'warning', 'agreed_price_cents' => null],
        };
    }

    public function priceLabel(): string
    {
        return match ($this->price_state) {
            'awaiting_rider' => 'Prezzo da confermare','awaiting_customer' => 'Nuova proposta','agreed' => 'Prezzo accettato','rejected' => 'Proposta rifiutata','unavailable' => 'Tariffa da verificare',default => $this->price_cents === null ? 'Tariffa da verificare' : 'Prezzo storico'
        };
    }

    public function receiptReversals(): HasMany
    {
        return $this->hasMany(ReceiptReversal::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PaymentEntry::class);
    }

    public function pendingAccount(): HasOne
    {
        return $this->hasOne(PendingAccount::class);
    }

    /** Codice da cercare: senza spazi, il codice visibile (EA-…) in maiuscolo e l'identificativo pubblico in minuscolo. */
    public static function normalizeCode(string $code): string
    {
        $compact = (string) preg_replace('/\s+/u', '', $code);

        return Str::isUuid($compact) ? Str::lower($compact) : Str::upper($compact);
    }

    /** Spedizione dal codice visibile (EA-…) o dall'identificativo pubblico, scritti in qualunque forma. */
    public static function findByCode(string $code): ?self
    {
        $normalized = self::normalizeCode($code);

        return $normalized === '' ? null : self::query()->where(Str::isUuid($normalized) ? 'slug' : 'reference', $normalized)->first();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function displayName(): string
    {
        return trim($this->store_name ?? '') ?: (trim($this->customer?->name ?? '') ?: (trim($this->creator?->name ?? '') ?: $this->reference));
    }

    #[Scope]
    protected function withDisplayIdentity(Builder $query): void
    {
        $query->with(['customer:id,slug,name', 'creator:id,slug,name']);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(OrderMessage::class)->ofMany(['created_at' => 'max', 'id' => 'max']);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(OrderMessage::class);
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function pickupRider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pickup_rider_id');
    }

    public function deliveryRider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivery_rider_id');
    }

    public function custodyRider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'custody_rider_id');
    }

    public function logisticsEvents(): HasMany
    {
        return $this->hasMany(LogisticsEvent::class);
    }

    public function orderReturn(): HasOne
    {
        return $this->hasOne(OrderReturn::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class);
    }

    public function scheduleEvents(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->whereNull('delay_action')->where(fn ($query) => $query->whereNotNull('schedule_change')->orWhere('status', OrderStatus::Rescheduled))->orderBy('created_at')->orderBy('id');
    }

    public function deliveryEvent(): HasOne
    {
        return $this->hasOne(OrderEvent::class)->ofMany(['created_at' => 'max', 'id' => 'max'], fn ($query) => $query->where('status', OrderStatus::Delivered)->whereNull('delay_action'));
    }

    #[Scope]
    protected function withReceiptLedger(Builder $query): void
    {
        $query->with(['pendingAccount', 'receiptReversals.payments'])
            ->withMin(['payments as unverified_refund_at' => fn ($payments) => $payments->where('kind', 'refund')->whereDoesntHave('audits', fn ($audit) => $audit->where(fn ($q) => $q->whereIn('action', ['payment.refund_verified', 'payment.refund_disputed'])->orWhere('after->cash_confirmation', 'explicit_payment')))], 'created_at')
            ->withExists(['payments as unverified_refund_exists' => fn ($payments) => $payments->where('kind', 'refund')->whereDoesntHave('audits', fn ($audit) => $audit->where(fn ($q) => $q->whereIn('action', ['payment.refund_verified', 'payment.refund_disputed'])->orWhere('after->cash_confirmation', 'explicit_payment')))])
            ->withExists(['payments as receipt_review_required' => fn ($payments) => $payments->where('amount_cents', '<', 0)->whereNull('original_entry_id')])
            ->withSum('payments', 'amount_cents')
            ->withSum('payments as payments_sum_cash_cents', DB::raw(ReceiptLedger::CashExpression))
            ->withSum('payments as payments_sum_share_cents', DB::raw(ReceiptLedger::ShareExpression))
            ->withSum('payments as payments_sum_share_cash_cents', DB::raw(ReceiptLedger::ShareCashExpression));
    }

    #[Scope]
    protected function financialFor(Builder $query, User $user): void
    {
        if ($user->role !== UserRole::Admin) {
            $query->where('rider_id', $user->id);
        }
    }

    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->role === UserRole::Admin) {
            return;
        }
        if ($user->role !== UserRole::Rider) {
            $query->whereRaw('1 = 0');

            return;
        }
        $query->where(fn (Builder $orders) => $orders
            ->where(fn (Builder $operating) => $operating->where('orders.rider_id', $user->id)->whereNotIn('orders.status', [OrderStatus::Received, OrderStatus::Rejected]))
            ->orWhere(fn (Builder $awaiting) => $awaiting->awaitingCollectionBy($user->id)));
    }

    /**
     * Pacchi già ritirati che il Rider di spedizione deve ancora prendere in carico: dal magazzino oppure dal Rider
     * precedente dopo una sostituzione. Finché non conferma nessuno può far avanzare l'ordine.
     */
    #[Scope]
    protected function awaitingCollectionBy(Builder $query, int $riderId): void
    {
        $query->where('orders.delivery_rider_id', $riderId)->whereNull('orders.rider_id')
            ->whereIn('orders.custody', [Custody::Warehouse, Custody::Rider])->whereNotIn('orders.status', [...OrderStatus::closed(), OrderStatus::Received->value]);
    }

    /** Pacchi fisicamente in magazzino, compresi quelli di ordini annullati in attesa di restituzione. */
    #[Scope]
    protected function inWarehouse(Builder $query): void
    {
        $query->where('orders.custody', Custody::Warehouse);
    }

    /** Pacchi in custodia di un Rider che non può più operare: vanno recuperati o passati al nuovo incaricato. */
    #[Scope]
    protected function toRecover(Builder $query): void
    {
        $query->where('orders.custody', Custody::Rider)->whereNull('orders.rider_id')->whereNotIn('orders.status', OrderStatus::closed());
    }

    #[Scope]
    protected function withRiders(Builder $query): void
    {
        $query->with(['rider:id,slug,name', 'pickupRider:id,slug,name', 'deliveryRider:id,slug,name']);
    }

    /** Riferimento mostrato al cliente: resta stabile anche mentre il pacco attende in magazzino. */
    public function customerRider(): ?User
    {
        return $this->rider ?? ($this->usesLogistics() ? $this->deliveryRider ?? $this->pickupRider : null);
    }

    /** Chi segue l'ordine e può scrivere adesso al cliente: se manca, risponde l'amministrazione. */
    public function respondingRider(): ?User
    {
        $rider = $this->loadMissing('rider')->rider;

        return $rider?->can('update', $this) ? $rider : null;
    }

    public function usesLogistics(): bool
    {
        return $this->logistics_version !== null;
    }

    /** Minuti dopo la consegna in cui una conversazione già avviata resta scrivibile, per gli ultimi chiarimenti. */
    public const int ConversationGraceMinutes = 30;

    /**
     * La conversazione con il cliente si chiude alla consegna: una chat già avviata resta scrivibile per
     * ConversationGraceMinutes, poi diventa di sola lettura; dopo la consegna non se ne può avviare una nuova.
     * Stato e ora di consegna sono la sola fonte, così gli ordini già consegnati risultano chiusi senza migrare i dati.
     */
    public function acceptsMessages(): bool
    {
        if ($this->status !== OrderStatus::Delivered) {
            return true;
        }

        return $this->conversationClosesAt()?->isFuture() === true && $this->hasMessages();
    }

    /** Quando una chat avviata smette di accettare messaggi (null se l'ordine non è consegnato o manca l'ora). */
    public function conversationClosesAt(): ?CarbonInterface
    {
        return $this->status === OrderStatus::Delivered ? $this->delivered_at?->copy()->addMinutes(self::ConversationGraceMinutes) : null;
    }

    /** Usa il conteggio già caricato dagli elenchi, altrimenti una sola EXISTS servita dall'indice. */
    private function hasMessages(): bool
    {
        $attributes = $this->getAttributes();

        return match (true) {
            array_key_exists('messages_count', $attributes) => (int) $attributes['messages_count'] > 0,
            array_key_exists('messages_exists', $attributes) => (bool) $attributes['messages_exists'],
            default => $this->messages()->exists(),
        };
    }

    public function isOpen(): bool
    {
        return $this->status !== OrderStatus::Received && ! in_array($this->status->value, OrderStatus::closed(), true);
    }

    /** Il pacco è in mano al Rider di spedizione, che è anche l'unico a poter operare. */
    public function heldByDeliveryRider(): bool
    {
        return $this->custody === Custody::Rider && $this->custody_rider_id !== null
            && $this->custody_rider_id === $this->delivery_rider_id && $this->rider_id === $this->custody_rider_id;
    }

    public function awaitingCollection(): bool
    {
        return $this->usesLogistics() && $this->isOpen() && $this->rider_id === null && $this->delivery_rider_id !== null
            && in_array($this->custody, [Custody::Warehouse, Custody::Rider], true);
    }

    /** Il pacco è in mano a un Rider e non è già in consegna (salvo che vada recuperato): può essere depositato in magazzino. */
    public function depositable(): bool
    {
        return $this->usesLogistics() && $this->isOpen() && $this->custody === Custody::Rider
            && ($this->rider_id === null || in_array($this->status, [OrderStatus::PickedUp, OrderStatus::InTransit, OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue, OrderStatus::Rescheduled], true));
    }

    public function pickupRiderReassignable(): bool
    {
        return $this->usesLogistics() && $this->isOpen() && $this->custody === Custody::Sender;
    }

    /** Il Rider incaricato del solo ritiro porta il pacco in magazzino e non riceve i dati del destinatario. */
    public function recipientVisibleTo(User $user): bool
    {
        return $user->role === UserRole::Admin || ! $this->usesLogistics() || $this->delivery_rider_id === $user->id;
    }

    /** Copia di sola lettura senza dati personali del destinatario né indicazioni per la consegna. */
    public function maskRecipient(): static
    {
        $this->recipientMasked = true;
        $this->setRawAttributes([...$this->getAttributes(),
            'recipient_name' => 'Magazzino', 'recipient_phone' => null, 'delivery_address' => 'Magazzino', 'delivery_street_number' => null, 'delivery_postal_code' => null,
            'delivery_city' => null, 'delivery_zone' => null, 'delivery_province' => null, 'delivery_region' => null, 'delivery_window' => null,
            'customer_notes' => null, 'notes' => null, 'delivery_point' => null, 'tracking_token' => null, 'conversation_token' => null,
        ], true);
        $this->unsetRelation('deliveryEvent');

        return $this;
    }

    public function recipientIsMasked(): bool
    {
        return $this->recipientMasked;
    }

    /** @return list<OrderStatus> */
    public function allowedTransitions(): array
    {
        if ($this->usesLogistics()) {
            return $this->logisticsTransitions();
        }
        if ($this->status === OrderStatus::Rescheduled) {
            $pickedUp = $this->events()->where('status', OrderStatus::PickedUp)->exists();

            return [$pickedUp ? OrderStatus::OutForDelivery : OrderStatus::RiderArriving, OrderStatus::DeliveryIssue, OrderStatus::Cancelled];
        }

        return $this->status->next();
    }

    /**
     * Passaggi del nuovo flusso: dopo il ritiro si avanza soltanto con il pacco in mano al Rider di spedizione.
     * Deposito e presa in carico non sono stati dell'ordine: si registrano con MoveCustody.
     *
     * @return list<OrderStatus>
     */
    private function logisticsTransitions(): array
    {
        $held = $this->heldByDeliveryRider();
        $operating = $this->rider_id !== null;

        return match ($this->status) {
            OrderStatus::Received => [OrderStatus::Accepted, OrderStatus::Rejected],
            OrderStatus::Accepted => [OrderStatus::RiderArriving, OrderStatus::Cancelled],
            OrderStatus::RiderArriving => [OrderStatus::PickedUp, OrderStatus::DeliveryIssue, OrderStatus::Cancelled],
            OrderStatus::PickedUp => [...($held ? [OrderStatus::InTransit] : []), ...($operating ? [OrderStatus::DeliveryIssue] : []), OrderStatus::Cancelled],
            OrderStatus::InTransit => [...($held ? [OrderStatus::OutForDelivery, OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue] : []), OrderStatus::Cancelled],
            OrderStatus::OutForDelivery => [...($held ? [OrderStatus::Delivered, OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue] : []), OrderStatus::Cancelled],
            OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue => [...($operating ? [OrderStatus::Rescheduled] : []), OrderStatus::Cancelled],
            OrderStatus::Rescheduled => [
                ...($this->picked_up_at === null ? [OrderStatus::RiderArriving] : ($held ? [$this->dispatched_at ? OrderStatus::OutForDelivery : OrderStatus::InTransit] : [])),
                ...($operating ? [OrderStatus::DeliveryIssue] : []), OrderStatus::Cancelled,
            ],
            OrderStatus::Rejected => [OrderStatus::Received],
            default => [],
        };
    }

    /**
     * The rider can be changed only until the parcel has been collected ("Rider in arrivo" is the last allowed step).
     */
    public function riderReassignable(): bool
    {
        if ($this->usesLogistics() || ! $this->isOpen()) {
            return false;
        }
        // L'account del Rider è stato eliminato: l'Admin deve poter riassegnare anche dopo il ritiro.
        if ($this->rider_id === null) {
            return true;
        }
        if (in_array($this->status, OrderStatus::afterPickup(), true)) {
            return false;
        }

        return ! $this->events()->where('status', OrderStatus::PickedUp)->exists();
    }

    public function recoverable(): bool
    {
        return $this->status === OrderStatus::Rejected && $this->rejected_at?->greaterThanOrEqualTo(now()->subHour());
    }
}
