<?php

namespace App\Actions;

use App\Custody;
use App\GoodsPayment;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Support\BookingRules;
use App\Support\CheckoutReview;
use App\Support\CustomerIdentity;
use App\Support\Money;
use App\Support\RecipientCharge;
use App\Support\ShippingQuote;
use App\UserRole;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateOrder
{
    public function __construct(private NotifyOrderParticipants $notify, private RecordOrderMail $mail) {}

    /** @param array<string,mixed> $data */
    public function handle(User $creator, array $data): Order
    {
        return DB::transaction(function () use ($creator, $data): Order {
            $creator = User::query()->lockForUpdate()->findOrFail($creator->id);
            abort_unless($creator->is_active && in_array($creator->role, [UserRole::Admin, UserRole::Customer], true), 403);
            if ($creator->role === UserRole::Customer) {
                $data = [...$data, ...CustomerIdentity::profile($creator)];
            }
            $review = ($creator->role === UserRole::Customer || ! empty($data['checkout_token'])) ? app(CheckoutReview::class)->confirm($creator, $data) : null;
            if ($review && ($existing = Order::where('checkout_key', $review['key'])->where('created_by', $creator->id)->first())) {
                return $existing;
            }
            $data = ShippingQuote::measurements($data);
            app(BookingRules::class)->validate($data, leadMinutes: $creator->role === UserRole::Customer ? 1 : 0);
            unset($data['checkout_token'], $data['payment_method']);
            $value = $data['parcel_value'] ?? null;
            $goods = Arr::only($data, ['goods_payment']);
            unset($data['parcel_value'], $data['goods_payment'], $data['cod_amount'], $data['shipping_payer']);
            $data = CustomerIdentity::normalize($data, $creator->sender_type ?? 'business');
            $customerId = $data['customer_id'] ?? null;
            unset($data['customer_id']);
            $order = new Order($data);
            if ($creator->isStaff() && $customerId) {
                $customer = User::where('role', UserRole::Customer)->where('is_active', true)->where(is_int($customerId) ? 'id' : 'slug', $customerId)->firstOrFail();
                $order->customer_id = $customer->id;
                $order->contact_email = $customer->email;
            }
            app(ShippingQuote::class)->apply($order, $review['quote'] ?? null);
            if ($order->shipping_type === 'external' && ! ($order->rate_snapshot['available'] ?? false)) {
                throw ValidationException::withMessages(['shipping_type' => 'Configura una tariffa fuori regione compatibile prima di creare la spedizione.']);
            }
            if ($review) {
                $order->checkout_key = $review['key'];
                $order->rate_snapshot = $review['quote'];
                $order->price_cents = $review['quote']['price_cents'];
                $order->price_state = 'agreed';
            }
            $order->parcel_value_cents = $value !== null ? Money::cents((string) $value) : null;
            $order->reference = 'EA-'.Str::ulid();
            $order->tracking_token = Str::random(64);
            $order->created_by = $creator->id;
            $order->status = OrderStatus::Received;
            // Il flusso si decide una sola volta, alla creazione: gli ordini precedenti all'attivazione non cambiano.
            if (config('logistics.split_flow')) {
                $order->logistics_version = Order::LogisticsVersion;
                $order->custody = Custody::Sender;
            }
            if (GoodsPayment::enabled() && $order->logistics_version === Order::LogisticsVersion && isset($goods['goods_payment'])) {
                $this->applyGoodsPayment($order, $creator, $goods);
            }
            if ($creator->role === UserRole::Customer) {
                $order->customer_id = $creator->id;
                $order->store_name = $data['store_name'] ?? $creator->name;
                if ($order->sender_type !== 'private') {
                    $order->business_type = $data['business_type'] ?? $creator->business_type;
                    $order->business_description = $data['business_description'] ?? $creator->business_description;
                }
                $order->contact_email = $creator->email;
            }
            $order->save();
            app(RecordEconomicAudit::class)->handle($creator, $order, 'price.quoted', null, ['quote' => $order->rate_snapshot, 'price_cents' => $order->price_cents, 'parcel_value_cents' => $order->parcel_value_cents, 'total_cents' => $order->price_cents === null ? null : $order->price_cents + ($order->parcel_value_cents ?? 0)]);
            if ($order->goods_payment !== null) {
                app(RecordEconomicAudit::class)->handle($creator, $order, 'goods.terms_set', null, self::goodsTerms($order));
            }
            $order->events()->create(['user_id' => $creator->id, 'status' => OrderStatus::Received, 'schedule_change' => ['before' => null, 'after' => $order->pickupSchedule()]]);
            $this->mail->handle($order, 'scheduled');
            $this->notify->handle($order, 'Nuova richiesta', $creator->id);

            return $order;
        });
    }

    /**
     * Il mittente risponde solo «La merce è già stata pagata?». Pagatore della spedizione e importo della merce li ricava
     * il server dal valore della merce. Il contrassegno proposto dal negozio lo conferma l'admin all'accettazione; quello
     * creato dall'admin nel gestionale è confermato nel riepilogo verificato.
     *
     * @param  array{goods_payment: string}  $goods
     */
    private function applyGoodsPayment(Order $order, User $creator, array $goods): void
    {
        $order->goods_payment = GoodsPayment::from($goods['goods_payment']);
        $order->shipping_payer = $order->goods_payment->shippingPayer();
        $order->cod_amount_cents = RecipientCharge::codCents($order->goods_payment, $order->parcel_value_cents);
        if ($order->goods_payment === GoodsPayment::CashOnDelivery && $creator->role === UserRole::Admin) {
            $order->cod_confirmed_at = now();
            $order->cod_confirmed_by = $creator->id;
        }
    }

    /** @return array{goods_payment: ?string, cod_amount_cents: ?int, shipping_payer: ?string, cod_confirmed: bool} */
    public static function goodsTerms(Order $order): array
    {
        return ['goods_payment' => $order->goods_payment?->value, 'cod_amount_cents' => $order->cod_amount_cents, 'shipping_payer' => $order->shipping_payer?->value, 'cod_confirmed' => $order->cod_confirmed_at !== null];
    }
}
