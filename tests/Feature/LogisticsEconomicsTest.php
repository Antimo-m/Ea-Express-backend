<?php

namespace Tests\Feature;

use App\Models\EconomicAudit;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\ShippingRate;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LogisticsEconomicsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $andrea;

    private User $angelo;

    private ShippingRate $rate;

    protected function setUp(): void
    {
        parent::setUp();
        config(['logistics.split_flow' => true]);
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->andrea = User::factory()->create();
        $this->angelo = User::factory()->create();
        $this->rate = ShippingRate::factory()->create(['city' => 'Giugliano in Campania', 'city_key' => 'giugliano in campania', 'price_cents' => 500]);
    }

    private function payload(array $changes = []): array
    {
        return ['parcel_value' => '50', 'payment_method' => 'cash', 'recipient_name' => 'Cliente test', 'recipient_phone' => '+393331234567', 'pickup_address' => 'Via Roma', 'pickup_city' => 'Napoli', 'pickup_street_number' => '10', 'pickup_postal_code' => '80100', 'delivery_address' => 'Via Milano', 'delivery_city' => 'Giugliano in Campania', 'delivery_street_number' => '20', 'delivery_postal_code' => '80014', 'delivery_province' => 'Napoli', 'delivery_region' => 'Campania', 'pickup_date' => now()->addDay()->toDateString(), 'pickup_from' => '09:00', 'pickup_to' => '12:00', 'parcel_count' => 1, 'packages' => [['length_cm' => '20', 'width_cm' => '20', 'height_cm' => '20', 'weight_kg' => '2']], 'category' => 'other', 'urgency' => 'standard', 'package_type' => 'standard', 'sender_type' => 'online_shop', ...$changes];
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => UserRole::Customer, 'sender_type' => 'online_shop']);
    }

    private function book(User $customer): Order
    {
        $slug = $this->actingAs($customer, 'customer')->postJson('/api/v1/customer/orders', $this->checkoutData($this->payload()))->assertCreated()->json('data.slug');

        return Order::where('slug', $slug)->sole();
    }

    private function changePrice(Order $order, User $customer, string $price, string $reason = 'Accordo con il cliente'): void
    {
        $this->actingAs($this->admin, 'web')->patchJson(route('prices.update', $order), ['action' => 'propose', 'price' => $price, 'reason' => $reason, 'version' => $order->fresh()->version])->assertOk();
        $this->actingAs($customer, 'customer')->patchJson('/api/v1/customer/orders/'.$order->slug.'/price', ['action' => 'accept', 'version' => $order->fresh()->version])->assertOk();
    }

    private function advance(User $actor, Order $order, string $status, array $data = []): void
    {
        $this->actingAs($actor, 'web')->patchJson(route('orders.update', $order), ['status' => $status, 'version' => $order->fresh()->version, ...$data])->assertOk();
    }

    /** Magazzino, sostituzione del Rider e consegna: la tariffa effettiva non cambia in nessun passaggio. */
    private function deliverThroughWarehouse(Order $order, int $expected): void
    {
        $same = fn () => $this->assertSame($expected, $order->fresh()->price_cents);
        $this->advance($this->admin, $order, 'accepted', ['pickup_rider_id' => $this->andrea->slug]);
        $same();
        $this->advance($this->andrea, $order, 'rider_arriving');
        $this->advance($this->andrea, $order, 'picked_up');
        $same();
        $this->postJson(route('orders.deposit', $order), ['version' => $order->fresh()->version])->assertOk();
        $same();
        $this->actingAs($this->admin, 'web')->patchJson(route('orders.assignment', $order), ['role' => 'delivery', 'rider_id' => $this->andrea->slug, 'version' => $order->fresh()->version])->assertOk();
        $this->actingAs($this->andrea, 'web')->postJson(route('orders.collect', $order), ['version' => $order->fresh()->version])->assertOk();
        $same();
        $this->actingAs($this->admin, 'web')->patchJson(route('orders.assignment', $order), ['role' => 'delivery', 'rider_id' => $this->angelo->slug, 'version' => $order->fresh()->version, 'reason' => 'Guasto'])->assertOk();
        $this->actingAs($this->angelo, 'web')->postJson(route('orders.collect', $order), ['version' => $order->fresh()->version])->assertOk();
        $same();
        $this->advance($this->angelo, $order, 'out_for_delivery');
        $this->advance($this->angelo, $order, 'delivered');
        $same();
    }

    private function receive(Order $order)
    {
        return $this->actingAs($this->admin, 'web')->postJson(route('payments.store', $order), ['action' => 'receive', 'version' => $order->fresh()->version]);
    }

    /** @return array<string, array{int, string, int}> */
    public static function tariffs(): array
    {
        return ['5 in 5' => [500, '5', 500], '5 in 6' => [500, '6', 600], '5 in 3' => [500, '3,00', 300], '7 in 10' => [700, '10', 1000], '7 in 0' => [700, '0', 0], '5 in 0' => [500, '0,00', 0]];
    }

    #[DataProvider('tariffs')]
    public function test_receipt_uses_the_order_tariff_and_the_rate_list_never_changes(int $list, string $price, int $expected): void
    {
        $this->rate->update(['price_cents' => $list]);
        $customer = $this->customer();
        $order = $this->book($customer);
        $this->assertSame($list, $order->price_cents);
        $this->changePrice($order, $customer, $price);
        $this->assertSame([$expected, $list, $list, 5000], [$order->fresh()->price_cents, $order->fresh()->quoted_price_cents, $order->fresh()->rate_snapshot['price_cents'], $order->fresh()->parcel_value_cents]);
        $this->assertSame($list, $this->rate->fresh()->price_cents);
        $this->assertSame([$list, $list], [$this->book($customer)->price_cents, $this->book($this->customer())->price_cents], 'Gli altri ordini partono dal listino.');

        $this->deliverThroughWarehouse($order, $expected);
        if ($expected > 0) {
            $this->receive($order)->assertOk();
        }
        $entry = PaymentEntry::where('order_id', $order->id)->sole();
        $this->assertSame([$expected, $expected, 'receipt'], [$entry->amount_cents, $entry->cash_amount_cents, $entry->kind]);
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertSame([5000, 5000 + $expected], [$order->fresh()->parcel_value_cents, $order->fresh()->totalCents()]);
        $this->assertSame($list, $this->rate->fresh()->price_cents);
        $this->receive($order)->assertUnprocessable();
        $this->assertSame(1, PaymentEntry::where('order_id', $order->id)->count());
        $balance = $this->actingAs($this->admin, 'web')->get(route('balance.index'))->assertOk();
        $this->assertSame([$expected, 0], [$balance->viewData('registeredIncome'), $balance->viewData('outstanding')]);
    }

    public function test_zero_tariff_records_a_real_receipt_visible_in_the_history(): void
    {
        $customer = $this->customer();
        $order = $this->book($customer);
        $this->changePrice($order, $customer, '0', 'Spedizione omaggio');
        $this->deliverThroughWarehouse($order, 0);

        $entry = PaymentEntry::sole();
        $this->assertSame([$order->id, 0, 0, 0, 'receipt', $this->angelo->id], [$entry->order_id, $entry->amount_cents, $entry->cash_amount_cents, $entry->ea_amount_cents, $entry->kind, $entry->user_id]);
        $order->refresh();
        $this->assertSame([$this->angelo->id, 'paid', 0, 0], [$order->paid_by, $order->receiptData()['state'], $order->receiptData()['amount_cents'], $order->receiptData()['remaining_cents']]);
        $this->assertDatabaseHas('shipping_price_proposals', ['order_id' => $order->id, 'previous_price_cents' => 500, 'price_cents' => 0, 'reason' => 'Spedizione omaggio', 'state' => 'accepted']);

        $balance = $this->actingAs($this->admin, 'web')->get(route('balance.index', ['ledger' => 'payments']))->assertOk();
        $this->assertSame([0, 0, 0, 1], [$balance->viewData('registeredIncome'), $balance->viewData('outstanding'), $balance->viewData('cashBalance'), $balance->viewData('registerEntries')->total()]);
        $this->assertSame(0, $balance->viewData('orders')->total(), 'Nessun incasso mancante.');
        $balance->assertSee($order->reference);
        $this->actingAs($this->angelo, 'web')->get(route('rider-operations.mine'))->assertOk()->assertSee('Nessun incasso da confermare');
        $this->postJson(route('rider-operations.receipts.declare', $order), ['amount' => '50'])->assertNotFound();
        $this->artisan('receipts:audit')->assertSuccessful();
        $portal = $this->actingAs($customer, 'customer')->getJson('/api/v1/customer/orders/'.$order->slug)->assertOk();
        $portal->assertJsonPath('data.agreed_price_cents', 0)->assertJsonPath('data.price_label', 'Prezzo accettato')->assertJsonPath('data.receipt.state', 'paid')->assertJsonPath('data.total_cents', 5000);
        $statistics = $this->actingAs($this->admin, 'web')->get(route('customers.show', $customer))->assertOk()->viewData('summary');
        $this->assertSame(0, $statistics['delivered_spend_cents']);
    }

    public function test_zero_receipt_can_be_reversed_restored_and_recorded_again(): void
    {
        $customer = $this->customer();
        $order = $this->book($customer);
        $this->changePrice($order, $customer, '0');
        $this->deliverThroughWarehouse($order, 0);
        $act = fn (string $action, array $data = []) => $this->actingAs($this->admin, 'web')->postJson(route('payments.store', $order), ['action' => $action, 'version' => $order->fresh()->version, ...$data]);

        $act('reverse', ['note' => 'Registrato per errore'])->assertOk();
        $this->assertSame('voided', $order->fresh()->receiptData()['state']);
        $act('reverse', ['note' => 'Ancora'])->assertUnprocessable();
        $act('restore', ['note' => 'Era corretto'])->assertOk();
        $this->assertSame('unrecorded', $order->fresh()->receiptData()['state']);
        $act('receive')->assertOk();
        $act('receive')->assertUnprocessable();
        $this->assertSame('paid', $order->fresh()->receiptData()['state']);
        $this->assertSame(0, (int) PaymentEntry::sum('amount_cents') + (int) PaymentEntry::sum('cash_amount_cents'));
    }

    public function test_a_closed_accounting_period_does_not_block_the_delivery(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create(['status' => OrderStatus::OutForDelivery, 'price_cents' => 0, 'quoted_price_cents' => 500]);
        DB::table('accounting_controls')->where('id', 1)->update(['closed_through' => now('Europe/Rome')->toDateString()]);
        $this->advance($this->angelo, $order, 'delivered');
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertDatabaseCount('payment_entries', 0);
    }

    public function test_only_positive_or_zero_amounts_from_the_admin_with_a_reason_are_accepted(): void
    {
        $order = $this->book($this->customer());
        $propose = fn (User $user, array $data) => $this->actingAs($user, 'web')->patchJson(route('prices.update', $order), ['action' => 'propose', 'version' => 1, 'reason' => 'Motivo', ...$data]);
        foreach (['-1', '-0.01', '', '0,001', 'zero', '1e3', null] as $price) {
            $propose($this->admin, ['price' => $price])->assertUnprocessable();
        }
        $propose($this->admin, ['price' => '0', 'reason' => ''])->assertUnprocessable();
        $propose($this->andrea, ['price' => '0'])->assertForbidden();
        $this->assertSame(500, $order->fresh()->price_cents);
        $propose($this->admin, ['price' => '0'])->assertOk();
    }

    public function test_successive_proposals_keep_the_real_previous_tariff(): void
    {
        $customer = $this->customer();
        $order = $this->book($customer);
        $this->changePrice($order, $customer, '3');
        $this->changePrice($order, $customer, '0');
        $this->assertSame([[500, 300], [300, 0]], $order->priceProposals()->orderBy('id')->get()->map(fn ($p) => [$p->previous_price_cents, $p->price_cents])->all());
    }

    public function test_rate_list_changes_and_customer_edits_do_not_recalculate_the_tariff(): void
    {
        $customer = $this->customer();
        $order = $this->book($customer);
        $this->changePrice($order, $customer, '6');
        $this->rate->update(['price_cents' => 900]);
        $this->actingAs($customer, 'customer')->patchJson('/api/v1/customer/orders/'.$order->slug, $this->checkoutData($this->payload(['version' => $order->fresh()->version, 'customer_notes' => 'Citofono al primo piano']), $order->slug))->assertOk();
        $this->assertSame([600, 500, 500], [$order->fresh()->price_cents, $order->fresh()->quoted_price_cents, $order->fresh()->rate_snapshot['price_cents']]);
        $this->assertSame(0, EconomicAudit::where('action', 'price.requoted')->count());
        $this->deliverThroughWarehouse($order, 600);
        $this->receive($order)->assertOk();
        $this->assertSame(600, PaymentEntry::where('order_id', $order->id)->sole()->amount_cents);
    }

    public function test_zero_tariff_on_the_previous_flow_records_the_receipt_on_new_deliveries_only(): void
    {
        $already = Order::factory()->create(['rider_id' => $this->andrea->id, 'status' => OrderStatus::Delivered, 'delivered_at' => now()->subDay(), 'pricing_version' => 1, 'quoted_price_cents' => 500, 'price_cents' => 0, 'price_state' => 'agreed']);
        $open = Order::factory()->create(['rider_id' => $this->andrea->id, 'status' => OrderStatus::OutForDelivery, 'pricing_version' => 1, 'quoted_price_cents' => 500, 'price_cents' => 0, 'price_state' => 'agreed']);
        $this->advance($this->andrea, $open, 'delivered');
        $this->assertSame([$open->id], PaymentEntry::pluck('order_id')->all());
        $this->assertNull($already->fresh()->paid_at, 'Le consegne precedenti non vengono toccate.');
        $this->receive($already)->assertOk();
        $this->assertNotNull($already->fresh()->paid_at);
    }

    public function test_warehouse_steps_and_replacements_create_no_money_movement(): void
    {
        $order = $this->book($this->customer());
        $this->deliverThroughWarehouse($order, 500);
        $this->assertDatabaseCount('payment_entries', 0);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('financial_movements', 0);
        $this->assertSame(1, Order::where('status', OrderStatus::Delivered)->count());
    }
}
