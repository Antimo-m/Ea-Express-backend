<?php

namespace App\Http\Controllers\Api;

use App\Actions\CreateOrder;
use App\Actions\NotifyOrderParticipants;
use App\Actions\RecordEconomicAudit;
use App\GoodsPayment;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerOrderRequest;
use App\Http\Resources\CustomerOrderResource;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Support\AccessGuard;
use App\Support\CheckoutReview;
use App\Support\CustomerIdentity;
use App\Support\CustomerOrderSelection;
use App\Support\Money;
use App\Support\RecipientCharge;
use App\Support\RiderOperations;
use App\Support\ShippingQuote;
use App\Support\TextFields;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CustomerOrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = app(CustomerOrderSelection::class)->query($request)->withDisplayIdentity()->withReceiptStatus()->withLabelEligibility()->withRiders()
            ->withCount(['messages', 'messages as unread_messages_count' => fn ($q) => $q->whereNotNull('user_id')->whereNull('read_at')]);

        return CustomerOrderResource::collection($query->latest()->orderByDesc('id')->paginate(12)->withQueryString());
    }

    public function show(Request $request, Order $order): CustomerOrderResource
    {
        $this->authorizeOwner($request, $order);

        return new CustomerOrderResource($order->loadCount('messages')->load(['customer:id,slug,name', 'creator:id,slug,name', 'rider', 'pickupRider:id,slug,name', 'deliveryRider:id,slug,name', 'priceProposals' => fn ($q) => $q->latest(), 'events' => fn ($q) => $q->whereNull('delay_action')->orderBy('id')]));
    }

    public function review(CustomerOrderRequest $request, CheckoutReview $review, ?Order $order = null): JsonResponse
    {
        if ($order) {
            $this->authorizeOwner($request, $order);
            abort_unless($order->customerEditable(), 409);
        }

        return response()->json($review->preview($request->user(), $request->validated(), $order));
    }

    public function store(CustomerOrderRequest $request, CreateOrder $create): CustomerOrderResource
    {
        return new CustomerOrderResource($create->handle($request->user(), $request->validated())->load('rider'));
    }

    public function update(CustomerOrderRequest $request, Order $order, NotifyOrderParticipants $notify): CustomerOrderResource
    {
        $this->authorizeOwner($request, $order);
        $updated = DB::transaction(function () use ($request, $order, $notify): Order {
            $customer = User::lockForUpdate()->findOrFail($request->user('customer')->id);
            abort_unless($customer->is_active && $customer->role === UserRole::Customer, 403);
            $validated = [...$request->validated(), ...CustomerIdentity::profile($customer)];
            $locked = Order::where('customer_id', $request->user()->id)->lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->customerEditable() && $locked->version === $request->integer('version'), 409, 'La richiesta è stata aggiornata o già accettata. Ricarica i dettagli.');
            $review = app(CheckoutReview::class)->confirm($customer, $validated, $locked);
            $economicBefore = $locked->only(['price_cents', 'parcel_value_cents', 'shipping_rate_id', 'rate_snapshot']);
            $goodsBefore = CreateOrder::goodsTerms($locked);
            $data = CustomerIdentity::normalize(Arr::except($validated, ['version', 'parcel_value', 'checkout_token', 'payment_method', 'goods_payment', 'cod_amount', 'shipping_payer']), $locked->sender_type);
            $scheduleBefore = $locked->pickupSchedule();
            $locked->fill($data);
            foreach (['pickup', 'delivery'] as $kind) {
                if ($locked->isDirty([$kind.'_address', $kind.'_street_number', $kind.'_postal_code', $kind.'_city'])) {
                    $locked->{$kind.'_point'} = null;
                }
            }
            $scheduleAfter = $locked->pickupSchedule();
            $scheduleChange = $scheduleBefore === $scheduleAfter ? null : ['before' => $scheduleBefore, 'after' => $scheduleAfter];
            if ($scheduleChange) {
                $locked->pickup_reminded_on = null;
            }
            // Il prezzo già salvato sull'ordine non si ricalcola dal listino se tratta e misure non sono cambiate.
            if (! ($review['quote']['saved_price'] ?? false) && ($locked->price_cents === null || $locked->isDirty(['shipping_type', 'weight_kg', 'max_dimension_cm', 'delivery_city', 'delivery_postal_code', 'delivery_zone', 'delivery_address', 'delivery_province', 'delivery_region', 'parcel_count', 'packages']))) {
                $before = $locked->rate_snapshot;
                app(ShippingQuote::class)->apply($locked, $review['quote']);
                $locked->price_cents = $review['quote']['price_cents'];
                $locked->price_state = 'agreed';
                app(RecordEconomicAudit::class)->handle($request->user(), $locked, 'price.requoted', $before, $locked->rate_snapshot);
            }
            if ($request->exists('parcel_value')) {
                $locked->parcel_value_cents = $request->input('parcel_value') !== null ? Money::cents((string) $request->input('parcel_value')) : null;
            }
            // Solo gli ordini nati con il pagamento della merce. Pagatore e importo li ricava il server dal valore della merce.
            if ($locked->goods_payment !== null && isset($validated['goods_payment'])) {
                $locked->goods_payment = GoodsPayment::from($validated['goods_payment']);
                $locked->shipping_payer = $locked->goods_payment->shippingPayer();
                $locked->cod_amount_cents = RecipientCharge::codCents($locked->goods_payment, $locked->parcel_value_cents);
                // Un contrassegno modificato dal negozio torna da confermare, anche se l'admin lo aveva già confermato.
                if ($locked->isDirty(['goods_payment', 'cod_amount_cents'])) {
                    $locked->cod_confirmed_at = null;
                    $locked->cod_confirmed_by = null;
                }
            }
            app(ShippingQuote::class)->estimate($locked);
            $locked->version++;
            $locked->save();
            $economicAfter = $locked->only(['price_cents', 'parcel_value_cents', 'shipping_rate_id', 'rate_snapshot']);
            if ($economicBefore !== $economicAfter) {
                app(RecordEconomicAudit::class)->handle($request->user(), $locked, 'order.economics_updated', $economicBefore, $economicAfter);
            }
            $goodsAfter = CreateOrder::goodsTerms($locked);
            if ($goodsBefore !== $goodsAfter) {
                app(RecordEconomicAudit::class)->handle($request->user(), $locked, 'goods.terms_set', $goodsBefore, $goodsAfter);
            }
            $locked->events()->create(['rider_id' => $locked->rider_id, 'operational_zone' => app(RiderOperations::class)->zone($locked), 'user_id' => $request->user()->id, 'status' => $locked->status, 'public_note' => $scheduleChange ? 'Data o fascia del ritiro aggiornata dal cliente.' : 'Richiesta aggiornata dal cliente.', 'schedule_change' => $scheduleChange]);
            $notify->handle($locked, 'Richiesta modificata dal cliente', $request->user()->id);

            return $locked;
        }, 3);

        return new CustomerOrderResource($updated->load('rider'));
    }

    public function cancel(Request $request, Order $order, NotifyOrderParticipants $notify): JsonResponse
    {
        $this->authorizeOwner($request, $order);
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:500', ...TextFields::description(multiline: true)]]);
        DB::transaction(function () use ($request, $order, $data, $notify): void {
            $locked = Order::where('customer_id', $request->user()->id)->lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->customerEditable() && $locked->version === (int) $data['version'], 409, 'La richiesta è già stata gestita dal rider. Contattalo dalla conversazione.');
            $locked->status = OrderStatus::Cancelled;
            app(ShippingQuote::class)->estimate($locked);
            $locked->version++;
            $locked->save();
            $locked->events()->create(['rider_id' => $locked->rider_id, 'operational_zone' => app(RiderOperations::class)->zone($locked), 'user_id' => $request->user()->id, 'status' => OrderStatus::Cancelled, 'public_note' => $data['reason']]);
            $notify->handle($locked, 'Richiesta annullata dal cliente', $request->user()->id);
        }, 3);

        return response()->json(['message' => 'Richiesta annullata.']);
    }

    private function authorizeOwner(Request $request, Order $order): void
    {
        AccessGuard::hideUnless($order->customer_id === $request->user()->id);
    }
}
