<?php

namespace Tests\Feature;

use App\GoodsPayment;
use App\Models\EconomicAudit;
use App\Models\FinanceOperation;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\ShippingRate;
use App\Models\User;
use App\OrderStatus;
use App\ShippingPayer;
use App\Support\RecipientCharge;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P1 · «La merce è già stata pagata?». Merce già pagata: il destinatario non paga nulla, la spedizione resta dovuta dal
 * mittente. Pagamento alla consegna: il destinatario paga valore della merce più tariffa. Esempi del cliente: 10 € + 7 €.
 */
class GoodsPaymentOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private User $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutAccessPauses();
        config(['finance.goods_flow' => true, 'logistics.split_flow' => true]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->customer = User::factory()->create(['role' => UserRole::Customer, 'sender_type' => 'online_shop']);
        $this->rider = User::factory()->create();
        ShippingRate::factory()->create(['city' => 'Caserta', 'city_key' => 'caserta', 'price_cents' => 700]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [...['parcel_value' => '10', 'recipient_name' => 'Cliente test', 'recipient_phone' => '+393331234567', 'pickup_address' => 'Via Roma', 'pickup_city' => 'Napoli', 'pickup_street_number' => '10', 'pickup_postal_code' => '80100', 'delivery_address' => 'Via Milano', 'delivery_city' => 'Caserta', 'delivery_street_number' => '20', 'delivery_postal_code' => '81100', 'delivery_province' => 'Caserta', 'delivery_region' => 'Campania', 'pickup_date' => now()->addDay()->toDateString(), 'pickup_from' => '09:00', 'pickup_to' => '12:00', 'parcel_count' => 1, 'category' => 'other', 'urgency' => 'standard', 'package_type' => 'standard', 'sender_type' => 'online_shop',
            'goods_payment' => 'cod'], ...$overrides];
    }

    /** @param array<string, mixed> $overrides */
    private function customerOrder(array $overrides = []): Order
    {
        $this->actingAs($this->customer, 'customer');
        $slug = $this->postJson('/api/v1/customer/orders', $this->checkoutData($this->payload($overrides)))->assertCreated()->json('data.slug');

        return Order::where('slug', $slug)->sole();
    }

    /** @param array<string, mixed> $data */
    private function accept(Order $order, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->patchJson(route('orders.update', $order), ['status' => 'accepted', 'version' => $order->fresh()->version, 'pickup_rider_id' => $this->rider->slug, ...$data]);
    }

    /** @return array<string, array{string, string, int, int}> */
    public static function scenarios(): array
    {
        return [
            'merce già pagata' => ['prepaid', 'store', 0, 0],
            'pagamento alla consegna' => ['cod', 'recipient', 1000, 1700],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_the_server_derives_payer_and_amounts_from_the_single_answer(string $payment, string $payer, int $goods, int $total): void
    {
        $this->actingAs($this->customer, 'customer');
        $this->postJson('/api/v1/customer/orders/checkout', $this->payload(['goods_payment' => $payment]))->assertOk()
            ->assertJsonPath('parcel_value_cents', 1000)->assertJsonPath('shipping_price_cents', 700)
            ->assertJsonPath('recipient_charge.goods_payment', $payment)->assertJsonPath('recipient_charge.shipping_payer', $payer)
            ->assertJsonPath('recipient_charge.goods_cents', $goods)->assertJsonPath('recipient_charge.tariff_cents', $payment === 'cod' ? 700 : 0)
            ->assertJsonPath('recipient_charge.total_cents', $total);

        $order = $this->customerOrder(['goods_payment' => $payment]);
        $this->assertSame(GoodsPayment::from($payment), $order->goods_payment);
        $this->assertSame(ShippingPayer::from($payer), $order->shipping_payer);
        $this->assertSame($payment === 'cod' ? 1000 : null, $order->cod_amount_cents);
        // La tariffa resta quella del listino anche quando la paga il mittente: nessun azzeramento.
        $this->assertSame(700, $order->price_cents);
        $this->assertSame(1000, $order->parcel_value_cents);
        $this->assertEquals(['goods_payment' => $payment, 'cod_amount_cents' => $payment === 'cod' ? 1000 : null, 'shipping_payer' => $payer, 'cod_confirmed' => false], EconomicAudit::where('action', 'goods.terms_set')->sole()->after);
    }

    public function test_prepaid_goods_print_already_paid_and_the_recipient_pays_nothing(): void
    {
        $order = $this->customerOrder(['goods_payment' => 'prepaid']);
        $this->accept($order)->assertOk();
        $this->actingAs($this->customer, 'customer')->getJson('/api/v1/customer/orders/'.$order->slug)->assertOk()
            ->assertJsonPath('data.total_cents', 0)->assertJsonPath('data.price_cents', 700)->assertJsonPath('data.recipient_charge.goods_payment', 'prepaid');
        $this->actingAs($this->admin)->get(route('labels.index', ['ids' => [$order->slug]]))->assertOk()
            ->assertSee('GIÀ PAGATO')->assertSee('Non riscuotere denaro dal destinatario')->assertDontSee('Da riscuotere alla consegna')->assertDontSee('€ 17,00')->assertDontSee('Totale finale');
        $this->get(route('orders.show', $order))->assertOk()->assertSee('Merce già pagata')->assertSee('Già pagato');
    }

    public function test_cash_on_delivery_prints_goods_plus_tariff(): void
    {
        $order = $this->customerOrder();
        $this->accept($order, ['cod_confirmation' => 1000])->assertOk();
        $this->actingAs($this->admin)->get(route('labels.index', ['ids' => [$order->slug]]))->assertOk()
            ->assertSeeInOrder(['Da riscuotere alla consegna', '€ 17,00', 'Merce € 10,00 + spedizione € 7,00'])->assertDontSee('GIÀ PAGATO');
        $this->actingAs($this->customer, 'customer')->getJson('/api/v1/customer/orders/'.$order->slug)->assertJsonPath('data.total_cents', 1700)
            ->assertJsonPath('data.recipient_charge.tariff_cents', 700)->assertJsonPath('data.recipient_charge.cod_confirmed', true);
    }

    public function test_the_admin_review_shows_value_tariff_and_total_and_confirms_the_amount(): void
    {
        $this->actingAs($this->admin);
        $data = [...$this->payload(['store_name' => 'Negozio test']), 'customer_id' => $this->customer->slug];
        $review = $this->post('/orders', $data)->assertOk()->assertViewIs('orders.checkout')
            ->assertSeeInOrder(['Valore della merce', '€ 10,00', 'Tariffa di spedizione', '€ 7,00', 'Da riscuotere alla consegna', '€ 17,00'])->assertDontSee('Totale finale')->viewData('review');
        $this->post('/orders', [...$review['data'], 'checkout_token' => $review['checkout_token']])->assertRedirect();
        $this->post('/orders', [...$review['data'], 'checkout_token' => $review['checkout_token']])->assertRedirect();
        $order = Order::sole();
        $this->assertSame(1000, $order->cod_amount_cents);
        $this->assertSame($this->admin->id, $order->cod_confirmed_by);
        $this->accept($order)->assertOk();

        $this->post('/orders', [...$data, 'goods_payment' => 'prepaid'])->assertOk()
            ->assertSeeInOrder(['Da riscuotere alla consegna', '€ 0,00', 'Merce già pagata: il destinatario non paga nulla.', 'è a carico del mittente']);
        $this->get(route('orders.create'))->assertOk()->assertSee('La merce è già stata pagata?')->assertSee('Sì, la merce è già stata pagata')
            ->assertSee('No, paga il destinatario alla consegna')->assertDontSee('name="cod_amount"', false)->assertDontSee('name="shipping_payer"', false);
    }

    public function test_changing_the_payment_mode_before_sending_requires_a_new_review(): void
    {
        $this->actingAs($this->customer, 'customer');
        $prepaid = $this->postJson('/api/v1/customer/orders/checkout', $this->payload(['goods_payment' => 'prepaid']))->assertOk()->assertJsonPath('recipient_charge.total_cents', 0)->json();
        // Il riepilogo firmato vale solo per la scelta mostrata: cambiarla senza un nuovo riepilogo è rifiutato.
        $this->postJson('/api/v1/customer/orders', [...$prepaid['data'], 'goods_payment' => 'cod', 'checkout_token' => $prepaid['checkout_token']])->assertConflict();
        $this->assertDatabaseCount('orders', 0);
        $cod = $this->postJson('/api/v1/customer/orders/checkout', $this->payload(['goods_payment' => 'cod']))->assertOk()->assertJsonPath('recipient_charge.total_cents', 1700)->json();
        $this->postJson('/api/v1/customer/orders', [...$cod['data'], 'checkout_token' => $cod['checkout_token']])->assertCreated()->assertJsonPath('data.total_cents', 1700);
        $this->postJson('/api/v1/customer/orders', [...$cod['data'], 'checkout_token' => $cod['checkout_token']])->assertOk();
        $this->assertDatabaseCount('orders', 1);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function manipulations(): array
    {
        return [
            'importo merce scelto dal browser' => [['cod_amount' => '1']],
            'spedizione spostata sul mittente' => [['shipping_payer' => 'store']],
            'totali e tariffa inventati' => [['total_cents' => 1, 'price_cents' => 1, 'recipient_charge' => ['total_cents' => 1], 'cod_confirmed_at' => now()->toIso8601String()]],
        ];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('manipulations')]
    public function test_amounts_sent_by_an_altered_client_are_ignored(array $extra): void
    {
        $this->actingAs($this->customer, 'customer');
        $review = $this->postJson('/api/v1/customer/orders/checkout', $this->payload($extra))->assertOk()->assertJsonPath('recipient_charge.total_cents', 1700)->json();
        $this->assertArrayNotHasKey('cod_amount', $review['data']);
        $this->assertArrayNotHasKey('shipping_payer', $review['data']);
        $this->postJson('/api/v1/customer/orders', [...$review['data'], ...$extra, 'checkout_token' => $review['checkout_token']])->assertCreated();
        $order = Order::sole();
        $this->assertSame([1000, ShippingPayer::Recipient, 700, null], [$order->cod_amount_cents, $order->shipping_payer, $order->price_cents, $order->cod_confirmed_at]);
        $this->assertSame(1700, $order->recipientCharge()['total_cents']);
    }

    public function test_the_shop_proposes_payment_on_delivery_and_only_the_admin_confirms_the_exact_amount(): void
    {
        $order = $this->customerOrder();
        $this->actingAs($this->admin)->get(route('orders.show', $order))->assertOk()
            ->assertSee('Confermo l’importo da riscuotere per la merce')->assertSee('name="cod_confirmation" value="1000"', false)->assertSee('Da confermare all’accettazione')->assertSee('€ 17,00');
        $this->accept($order)->assertUnprocessable()->assertJsonValidationErrors('cod_confirmation');
        $this->accept($order, ['cod_confirmation' => 999])->assertUnprocessable()->assertJsonValidationErrors('cod_confirmation');
        $this->assertSame(OrderStatus::Received, $order->fresh()->status);

        $this->accept($order, ['cod_confirmation' => 1000])->assertOk();
        $order->refresh();
        $this->assertSame([OrderStatus::Accepted, $this->admin->id], [$order->status, $order->cod_confirmed_by]);
        $this->assertEquals(['cod_amount_cents' => 1000, 'cod_confirmed' => true], EconomicAudit::where('action', 'goods.cod_confirmed')->sole()->after);
        // Dopo l'accettazione il negozio non può più modificare la richiesta.
        $this->actingAs($this->customer, 'customer')->patchJson('/api/v1/customer/orders/'.$order->slug, [...$this->payload(['parcel_value' => '1']), 'version' => $order->version, 'checkout_token' => 'x'])->assertConflict();
        $this->assertSame(1000, $order->fresh()->cod_amount_cents);
    }

    public function test_changing_value_or_mode_before_acceptance_requires_a_new_confirmation(): void
    {
        $this->actingAs($this->admin);
        $review = $this->post('/orders', [...$this->payload(['store_name' => 'Negozio test']), 'customer_id' => $this->customer->slug])->viewData('review');
        $this->post('/orders', [...$review['data'], 'checkout_token' => $review['checkout_token']])->assertRedirect();
        $order = Order::sole();
        $this->assertNotNull($order->cod_confirmed_at);

        $this->actingAs($this->customer, 'customer');
        $edited = $this->payload(['parcel_value' => '12', 'version' => $order->version]);
        $this->patchJson('/api/v1/customer/orders/'.$order->slug, $this->checkoutData($edited, $order->slug))->assertOk()
            ->assertJsonPath('data.recipient_charge.goods_cents', 1200)->assertJsonPath('data.recipient_charge.total_cents', 1900)->assertJsonPath('data.recipient_charge.cod_confirmed', false);
        $order->refresh();
        $this->assertSame([1200, null], [$order->cod_amount_cents, $order->cod_confirmed_by]);

        $prepaid = $this->payload(['parcel_value' => '12', 'goods_payment' => 'prepaid', 'version' => $order->version]);
        $this->patchJson('/api/v1/customer/orders/'.$order->slug, $this->checkoutData($prepaid, $order->slug))->assertOk()->assertJsonPath('data.recipient_charge.total_cents', 0);
        $order->refresh();
        $this->assertSame([GoodsPayment::Prepaid, ShippingPayer::Store, null], [$order->goods_payment, $order->shipping_payer, $order->cod_amount_cents]);
        $this->accept($order)->assertOk();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidTerms(): array
    {
        return [
            'risposta mancante' => [['goods_payment' => null], 'goods_payment'],
            'risposta sconosciuta' => [['goods_payment' => 'advance'], 'goods_payment'],
            'pagamento alla consegna fuori regione' => [['shipping_type' => 'external'], 'goods_payment'],
            'pagamento alla consegna senza valore' => [['parcel_value' => '0'], 'parcel_value'],
            'pagamento alla consegna con valore 0,00' => [['parcel_value' => '0,00'], 'parcel_value'],
        ];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidTerms')]
    public function test_invalid_answers_are_rejected_with_italian_messages(array $overrides, string $field): void
    {
        $this->actingAs($this->customer, 'customer')->postJson('/api/v1/customer/orders/checkout', array_filter($this->payload($overrides), fn ($value) => $value !== null))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_prepaid_goods_may_have_no_declared_value(): void
    {
        $order = $this->customerOrder(['goods_payment' => 'prepaid', 'parcel_value' => '0']);
        $this->assertSame(0, $order->recipientCharge()['total_cents']);
    }

    /** @return array<string, array{string, int}> */
    public static function receipts(): array
    {
        return ['merce già pagata' => ['prepaid', 0], 'pagamento alla consegna' => ['cod', 1000]];
    }

    #[DataProvider('receipts')]
    public function test_the_company_books_only_the_tariff_never_the_goods_value(string $payment, int $cod): void
    {
        $order = $this->customerOrder(['goods_payment' => $payment]);
        $this->accept($order, $cod ? ['cod_confirmation' => $cod] : [])->assertOk();
        $order->refresh()->forceFill(['status' => OrderStatus::Delivered, 'delivered_at' => now()])->save();
        if ($cod) {
            // Senza modalità di ritiro la riscossione della merce è rifiutata: l'admin la registra, poi incassa.
            $this->actingAs($this->admin)->postJson(route('payments.store', $order), ['action' => 'receive', 'version' => $order->version])->assertConflict();
            $this->postJson(route('goods.order', $order), ['action' => 'record_pickup', 'version' => $order->fresh()->version, 'goods_pickup' => 'consignment'])->assertOk();
            $order->refresh();
        }
        $this->actingAs($this->admin)->postJson(route('payments.store', $order), ['action' => 'receive', 'version' => $order->version, 'method' => 'cash'])->assertOk();
        $this->assertSame(700, PaymentEntry::sole()->amount_cents);
        $this->assertSame(700, $order->fresh()->price_cents);
        // Il valore della merce riscosso per conto del negozio non è un ricavo: nel Bilancio entra solo la tariffa.
        $this->get('/balance')->assertOk()->assertViewHas('grossIncome', 700);
        $this->assertDatabaseCount('pending_accounts', 0);
        $this->assertSame($cod, (int) FinanceOperation::where('kind', 'goods_collected')->sum('amount_cents'));
    }

    public function test_with_the_flag_off_orders_and_labels_stay_exactly_as_before(): void
    {
        config(['finance.goods_flow' => false]);
        $this->actingAs($this->customer, 'customer')->getJson('/api/v1/customer/auth/me')->assertOk()->assertJsonPath('user.goods_payment_enabled', false);
        $review = $this->postJson('/api/v1/customer/orders/checkout', $this->payload())->assertOk()->assertJsonPath('recipient_charge', null)->assertJsonPath('total_cents', 1700)->json();
        $this->assertArrayNotHasKey('goods_payment', $review['data']);
        $order = $this->customerOrder();
        $this->assertSame([null, null, null], [$order->goods_payment, $order->cod_amount_cents, $order->shipping_payer]);
        $this->assertNull($order->recipientCharge());
        $this->accept($order)->assertOk();
        $this->actingAs($this->customer, 'customer')->getJson('/api/v1/customer/orders/'.$order->slug)->assertJsonPath('data.recipient_charge', null)->assertJsonPath('data.total_cents', 1700);
        $this->actingAs($this->admin)->get(route('labels.index', ['ids' => [$order->slug]]))->assertOk()->assertSee('Totale finale · spedizione inclusa')->assertSee('€ 17,00')->assertDontSee('Da riscuotere alla consegna')->assertDontSee('GIÀ PAGATO');
        $this->get(route('orders.create'))->assertOk()->assertDontSee('name="goods_payment"', false);
    }

    public function test_orders_created_before_the_feature_keep_their_terms_when_the_shop_edits_them(): void
    {
        config(['finance.goods_flow' => false]);
        $order = $this->customerOrder();
        config(['finance.goods_flow' => true]);
        $this->actingAs($this->customer, 'customer')->getJson('/api/v1/customer/auth/me')->assertJsonPath('user.goods_payment_enabled', true);
        $edited = array_diff_key($this->payload(['recipient_name' => 'Nuovo nome', 'version' => $order->version]), array_flip(['goods_payment']));
        $this->patchJson('/api/v1/customer/orders/'.$order->slug, $this->checkoutData($edited, $order->slug))->assertOk()->assertJsonPath('data.recipient_charge', null);
        $this->assertNull($order->fresh()->goods_payment);
        $this->assertSame('Nuovo nome', $order->fresh()->recipient_name);
    }

    public function test_the_feature_requires_the_split_logistics_flow(): void
    {
        config(['logistics.split_flow' => false]);
        $this->assertFalse(GoodsPayment::enabled());
        $this->assertNull($this->customerOrder()->goods_payment);
    }

    public function test_admin_and_rider_dashboards_show_what_to_collect(): void
    {
        $cod = $this->customerOrder();
        $prepaid = $this->customerOrder(['goods_payment' => 'prepaid', 'recipient_name' => 'Altro destinatario']);
        $this->actingAs($this->admin)->get(route('orders.incoming'))->assertOk()->assertSee('Da riscuotere € 17,00')->assertSee('Già pagato');
        $this->accept($cod, ['cod_confirmation' => 1000])->assertOk();
        $this->accept($prepaid)->assertOk();
        $this->actingAs($this->rider)->get(route('dashboard'))->assertOk()->assertSee('Da riscuotere € 17,00')->assertSee('Già pagato');
        $this->get(route('orders.show', $cod))->assertOk()->assertSee('Riscuoti € 17,00')->assertSee('Merce € 10,00 + spedizione € 7,00');
        $this->get(route('orders.show', $prepaid))->assertOk()->assertSee('Non riscuotere denaro dal destinatario');
        $other = User::factory()->create(['role' => UserRole::Customer]);
        $this->actingAs($other, 'customer')->getJson('/api/v1/customer/orders/'.$cod->slug)->assertNotFound();
    }

    public function test_the_calculation(): void
    {
        $this->assertSame(['goods_payment' => 'prepaid', 'shipping_payer' => 'store', 'goods_cents' => 0, 'tariff_cents' => 0, 'total_cents' => 0, 'cod_confirmed' => true], RecipientCharge::forCheckout(['goods_payment' => 'prepaid', 'parcel_value' => '10'], 700));
        $this->assertSame(1700, RecipientCharge::forCheckout(['goods_payment' => 'cod', 'parcel_value' => '10,00', 'cod_amount' => '1', 'shipping_payer' => 'store'], 700)['total_cents']);
        $this->assertNull(RecipientCharge::forCheckout(['goods_payment' => 'cod', 'parcel_value' => '10'], null)['total_cents']);
        $this->assertNull(RecipientCharge::forCheckout(['parcel_value' => '10'], 700));
    }
}
