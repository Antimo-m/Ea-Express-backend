<?php

namespace Tests\Feature;

use App\GoodsPickupMode;
use App\Models\FinanceEntry;
use App\Models\FinanceOperation;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\ShippingRate;
use App\Models\User;
use App\OrderStatus;
use App\Support\GoodsPositions;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/**
 * P2 · Modalità di ritiro e registro della merce. Esempio del cliente: merce 50 €, tariffa 7 €.
 * Merce già pagata: si incassano 7 € dal mittente. Anticipo del rider o contrassegno: il destinatario paga 57 €,
 * di cui 7 € sono il ricavo e 50 € rientrano come capitale anticipato oppure si restituiscono al negozio.
 */
class GoodsPickupLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private User $andrea;

    private User $angelo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutAccessPauses();
        config(['finance.goods_flow' => true, 'logistics.split_flow' => true]);
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->customer = User::factory()->create(['role' => UserRole::Customer, 'sender_type' => 'online_shop']);
        $this->andrea = User::factory()->create(['name' => 'Andrea Prova']);
        $this->angelo = User::factory()->create(['name' => 'Angelo Prova']);
        ShippingRate::factory()->create(['city' => 'Caserta', 'city_key' => 'caserta', 'price_cents' => 700]);
    }

    private function order(string $payment = 'cod', ?User $delivery = null): Order
    {
        $this->actingAs($this->customer, 'customer');
        $data = ['parcel_value' => '50', 'recipient_name' => 'Cliente test', 'recipient_phone' => '+393331234567', 'pickup_address' => 'Via Roma', 'pickup_city' => 'Napoli', 'pickup_street_number' => '10', 'pickup_postal_code' => '80100', 'delivery_address' => 'Via Milano', 'delivery_city' => 'Caserta', 'delivery_street_number' => '20', 'delivery_postal_code' => '81100', 'delivery_province' => 'Caserta', 'delivery_region' => 'Campania', 'pickup_date' => now()->addDay()->toDateString(), 'pickup_from' => '09:00', 'pickup_to' => '12:00', 'parcel_count' => 1, 'category' => 'other', 'urgency' => 'standard', 'package_type' => 'standard', 'sender_type' => 'online_shop', 'goods_payment' => $payment];
        $slug = $this->postJson('/api/v1/customer/orders', $this->checkoutData($data))->assertCreated()->json('data.slug');
        $order = Order::where('slug', $slug)->sole();
        $this->advance($this->admin, $order, 'accepted', ['pickup_rider_id' => $this->andrea->slug, 'delivery_rider_id' => ($delivery ?? $this->andrea)->slug, ...($payment === 'cod' ? ['cod_confirmation' => 5000] : [])])->assertOk();

        return $order->fresh();
    }

    /** @param array<string, mixed> $data */
    private function advance(User $actor, Order $order, string $status, array $data = []): TestResponse
    {
        return $this->actingAs($actor)->patchJson(route('orders.update', $order), ['status' => $status, 'version' => $order->fresh()->version, ...$data]);
    }

    private function pickUp(Order $order, ?string $mode): TestResponse
    {
        $this->advance($this->andrea, $order, 'rider_arriving')->assertOk();

        return $this->advance($this->andrea, $order, 'picked_up', $mode ? ['goods_pickup' => $mode] : []);
    }

    private function deliver(Order $order, ?User $rider = null): void
    {
        $rider ??= $this->andrea;
        if ($rider->isNot($this->andrea)) {
            $this->actingAs($this->andrea)->postJson(route('orders.deposit', $order), ['version' => $order->fresh()->version])->assertOk();
            $this->actingAs($rider)->postJson(route('orders.collect', $order), ['version' => $order->fresh()->version])->assertOk();
        } else {
            $this->advance($rider, $order, 'in_transit')->assertOk();
        }
        $this->advance($rider, $order, 'out_for_delivery')->assertOk();
        $this->advance($rider, $order, 'delivered')->assertOk();
    }

    private function receive(Order $order, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('payments.store', $order), ['action' => 'receive', 'version' => $order->fresh()->version, ...$data]);
    }

    /** @param array<string, mixed> $data */
    private function goods(Order $order, string $action, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('goods.order', $order), ['action' => $action, 'version' => $order->fresh()->version, ...$data]);
    }

    /** @param array<string, mixed> $data */
    private function riderAction(User $rider, string $action, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('goods.rider', $rider), ['action' => $action, 'submission_key' => (string) Str::uuid(), ...$data]);
    }

    private function position(Order $order): ?array
    {
        return app(GoodsPositions::class)->forOrder($order->fresh());
    }

    private function rider(User $rider): array
    {
        return app(GoodsPositions::class)->rider($rider->id);
    }

    private function assertLedgerBalanced(): void
    {
        $this->assertSame(0, (int) FinanceEntry::sum('amount_cents'));
        foreach (FinanceOperation::with('entries')->get() as $operation) {
            $this->assertSame(0, (int) $operation->entries->sum('amount_cents'), $operation->kind);
        }
    }

    public function test_prepaid_goods_need_no_choice_and_the_shop_owes_only_the_tariff(): void
    {
        $order = $this->order('prepaid');
        $this->actingAs($this->admin)->get(route('orders.show', $order))->assertOk()->assertSee('Incasso da registrare')->assertSee('€ 7,00');
        $this->pickUp($order, null)->assertOk();
        $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertDontSee('Ho pagato la merce al negozio');
        $this->deliver($order);
        $this->receive($order)->assertOk();
        $this->assertSame(700, PaymentEntry::sole()->amount_cents);
        $this->assertDatabaseCount('finance_operations', 0);
        $this->assertNull($this->position($order));
    }

    public function test_the_choice_is_mandatory_at_pickup_of_goods_to_be_paid(): void
    {
        $order = $this->order();
        $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertOk()->assertDontSee('Ho pagato la merce al negozio');
        $this->advance($this->andrea, $order, 'rider_arriving')->assertOk();
        $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertSee('Ho pagato la merce al negozio')->assertSee('Ritiro in contrassegno')->assertSee('Con denaro mio')->assertSee('Con il fondo aziendale');
        $this->advance($this->andrea, $order, 'picked_up')->assertUnprocessable()->assertJsonValidationErrors('goods_pickup');
        $this->advance($this->andrea, $order, 'picked_up', ['goods_pickup' => 'partial'])->assertUnprocessable()->assertJsonValidationErrors('goods_pickup');
        $this->assertSame(OrderStatus::RiderArriving, $order->fresh()->status);
        $this->assertDatabaseCount('finance_operations', 0);
    }

    public function test_consignment_opens_the_shop_position_and_only_the_admin_payment_settles_it(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'consignment')->assertOk();
        $this->assertSame(GoodsPickupMode::Consignment, $order->fresh()->goods_pickup_mode);
        $this->assertSame(['awaiting_delivery', 5000, 0, 5700], [$this->position($order)['state'], $this->position($order)['goods_cents'], $this->position($order)['store_due_cents'], $this->position($order)['to_collect_cents']]);
        $this->assertDatabaseCount('finance_entries', 0);

        $this->deliver($order);
        $this->assertSame('awaiting_registration', $this->position($order)['state']);
        $this->actingAs($this->admin)->get(route('orders.show', $order))->assertSee('Incasso da registrare')->assertSee('€ 57,00');
        $this->receive($order, ['goods_holder' => $this->andrea->slug])->assertOk();
        $this->receive($order, ['goods_holder' => $this->andrea->slug])->assertUnprocessable();
        $this->assertSame(700, (int) PaymentEntry::sum('amount_cents'));
        $this->assertSame(['to_settle', 5000, 5000], [$this->position($order)['state'], $this->position($order)['store_due_cents'], $this->position($order)['collected_cents']]);
        $this->assertSame(['company' => 0, 'store' => 5000, 'owed' => 0], $this->rider($this->andrea));
        // Il valore della merce non è un ricavo: nel Bilancio entra solo la tariffa.
        $this->get('/balance')->assertOk()->assertViewHas('grossIncome', 700);
        $this->get(route('pending.goods'))->assertOk()->assertSee($order->reference)->assertSee('Incassato, da saldare al negozio')->assertSee('€ 50,00');

        // Il denaro va prima in sede, poi al negozio: in due pagamenti, mai oltre il residuo, mai due volte.
        $this->riderAction($this->andrea, 'deposit', ['store_amount' => '50'])->assertOk();
        $this->goods($order, 'pay_store', ['holder' => $this->andrea->slug, 'amount' => '20', 'submission_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('holder');
        $key = (string) Str::uuid();
        $this->goods($order, 'pay_store', ['holder' => 'office', 'amount' => '20', 'submission_key' => $key])->assertOk();
        $this->goods($order, 'pay_store', ['holder' => 'office', 'amount' => '20', 'submission_key' => $key])->assertOk();
        $this->assertSame(['partially_settled', 3000, 2000], [$this->position($order)['state'], $this->position($order)['store_due_cents'], $this->position($order)['store_paid_cents']]);
        $this->goods($order, 'pay_store', ['holder' => 'office', 'amount' => '31', 'submission_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->goods($order, 'pay_store', ['holder' => 'office', 'amount' => '30', 'submission_key' => (string) Str::uuid()])->assertOk();
        $this->goods($order, 'pay_store', ['holder' => 'office', 'amount' => '1', 'submission_key' => (string) Str::uuid()])->assertConflict();
        $position = $this->position($order);
        $this->assertSame(['settled', 0, 5000, $this->admin->name], [$position['state'], $position['store_due_cents'], $position['store_paid_cents'], $position['store_paid_by']]);
        $this->assertSame(['company' => 0, 'store' => 0], app(GoodsPositions::class)->office());
        $this->get(route('pending.goods'))->assertOk()->assertDontSee($order->reference);
        $this->get(route('pending.goods', ['state' => 'settled']))->assertOk()->assertSee($order->reference);
        $this->assertLedgerBalanced();
    }

    public function test_personal_advance_creates_a_debt_to_the_rider_reimbursable_before_delivery_only_once(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'advance_personal')->assertOk();
        $this->assertSame(['advance_open', 5000], [$this->position($order)['state'], $this->position($order)['advance_residual_cents']]);
        $this->assertSame(['company' => 0, 'store' => 0, 'owed' => 5000], $this->rider($this->andrea));

        $key = (string) Str::uuid();
        $this->actingAs($this->admin)->postJson(route('goods.rider', $this->andrea), ['action' => 'reimburse', 'amount' => '50', 'method' => 'cash', 'submission_key' => $key])->assertOk();
        $this->actingAs($this->admin)->postJson(route('goods.rider', $this->andrea), ['action' => 'reimburse', 'amount' => '50', 'method' => 'cash', 'submission_key' => $key])->assertOk();
        $this->riderAction($this->andrea, 'reimburse', ['amount' => '1', 'method' => 'cash'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertSame(0, $this->rider($this->andrea)['owed']);
        $this->assertSame(1, FinanceOperation::where('kind', 'rider_reimbursed')->count());

        // Alla consegna i 50 € rientrano come denaro aziendale presso il rider: nessun debito verso il negozio.
        $this->deliver($order);
        $this->receive($order)->assertOk();
        $this->assertSame(['advance_recovered', 0, 0], [$this->position($order)['state'], $this->position($order)['advance_residual_cents'], $this->position($order)['store_due_cents']]);
        $this->assertSame(['company' => 5000, 'store' => 0, 'owed' => 0], $this->rider($this->andrea));
        $this->get('/balance')->assertOk()->assertViewHas('grossIncome', 700);
        $this->assertLedgerBalanced();
    }

    public function test_a_retained_collection_offsets_the_personal_advance_without_double_payment(): void
    {
        // 500 € anticipati, 200 € già recuperati dal rider: il rimborso residuo è 300 €.
        $orders = collect(range(1, 2))->map(fn () => $this->order());
        foreach ($orders as $order) {
            $this->pickUp($order, 'advance_personal')->assertOk();
        }
        $this->assertSame(10000, $this->rider($this->andrea)['owed']);
        $this->deliver($orders[0]);
        $this->receive($orders[0])->assertOk();
        $this->assertSame(['company' => 5000, 'store' => 0, 'owed' => 10000], $this->rider($this->andrea));
        $this->riderAction($this->andrea, 'reimburse', ['amount' => '60', 'method' => 'offset'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->riderAction($this->andrea, 'reimburse', ['amount' => '50', 'method' => 'offset'])->assertOk();
        $this->assertSame(['company' => 0, 'store' => 0, 'owed' => 5000], $this->rider($this->andrea));
        $this->riderAction($this->andrea, 'reimburse', ['amount' => '50', 'method' => 'cash'])->assertOk();
        $this->assertSame(0, $this->rider($this->andrea)['owed']);
        $this->assertLedgerBalanced();
    }

    public function test_company_fund_advance_requires_enough_fund_and_returns_to_it_on_delivery(): void
    {
        $order = $this->order();
        $this->advance($this->andrea, $order, 'rider_arriving')->assertOk();
        $this->advance($this->andrea, $order, 'picked_up', ['goods_pickup' => 'advance_company'])->assertUnprocessable()->assertJsonValidationErrors('goods_pickup');
        $this->assertSame(OrderStatus::RiderArriving, $order->fresh()->status);
        $this->riderAction($this->andrea, 'assign_fund', ['amount' => '60'])->assertOk();
        $this->advance($this->andrea, $order, 'picked_up', ['goods_pickup' => 'advance_company'])->assertOk();
        $this->assertSame(['company' => 1000, 'store' => 0, 'owed' => 0], $this->rider($this->andrea));
        $this->deliver($order);
        $this->receive($order)->assertOk();
        $this->assertSame(['company' => 6000, 'store' => 0, 'owed' => 0], $this->rider($this->andrea));
        $this->riderAction($this->andrea, 'deposit', ['company_amount' => '61'])->assertUnprocessable()->assertJsonValidationErrors('company_amount');
        $this->riderAction($this->andrea, 'deposit', ['company_amount' => '60'])->assertOk();
        $this->assertSame(['company' => 6000, 'store' => 0], app(GoodsPositions::class)->office());
        $this->assertLedgerBalanced();
    }

    public function test_pickup_and_delivery_by_two_riders_keep_each_attribution(): void
    {
        $order = $this->order('cod', $this->angelo);
        $this->pickUp($order, 'advance_personal')->assertOk();
        $this->deliver($order, $this->angelo);
        $this->receive($order)->assertOk();
        // Il debito resta verso chi ha anticipato; il denaro riscosso è presso chi ha consegnato.
        $this->assertSame(['company' => 0, 'store' => 0, 'owed' => 5000], $this->rider($this->andrea));
        $this->assertSame(['company' => 5000, 'store' => 0, 'owed' => 0], $this->rider($this->angelo));
        $this->assertLedgerBalanced();
    }

    public function test_cancellation_after_an_advance_keeps_the_capital_until_the_shop_returns_it(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'advance_personal')->assertOk();
        $this->advance($this->admin, $order, 'cancelled', ['cancellation_reason' => 'store', 'note' => 'Il negozio ha annullato la vendita'])->assertOk();
        $this->assertSame(['advance_to_recover', 5000], [$this->position($order)['state'], $this->position($order)['advance_residual_cents']]);
        $this->assertSame(5000, $this->rider($this->andrea)['owed']);
        $key = (string) Str::uuid();
        $this->goods($order, 'recover_advance', ['holder' => $this->andrea->slug, 'submission_key' => $key])->assertOk();
        $this->goods($order, 'recover_advance', ['holder' => $this->andrea->slug, 'submission_key' => $key])->assertOk();
        $this->goods($order, 'recover_advance', ['holder' => $this->andrea->slug, 'submission_key' => (string) Str::uuid()])->assertConflict();
        $this->assertSame(['advance_recovered', 0], [$this->position($order)['state'], $this->position($order)['advance_residual_cents']]);
        // Il rider ha in mano i 50 € restituiti e resta creditore: l'admin compensa.
        $this->assertSame(['company' => 5000, 'store' => 0, 'owed' => 5000], $this->rider($this->andrea));
        $this->riderAction($this->andrea, 'reimburse', ['amount' => '50', 'method' => 'offset'])->assertOk();
        $this->assertSame(['company' => 0, 'store' => 0, 'owed' => 0], $this->rider($this->andrea));
        $this->assertLedgerBalanced();
    }

    public function test_consignment_returned_to_the_shop_leaves_nothing_to_settle(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'consignment')->assertOk();
        $this->advance($this->admin, $order, 'cancelled', ['cancellation_reason' => 'store', 'note' => 'Merce restituita al negozio'])->assertOk();
        $this->assertSame(['returned', 0], [$this->position($order)['state'], $this->position($order)['store_due_cents']]);
        $this->goods($order, 'pay_store', ['holder' => 'office', 'amount' => '50', 'submission_key' => (string) Str::uuid()])->assertConflict();
        $this->actingAs($this->admin)->get(route('pending.goods'))->assertDontSee($order->reference);
    }

    public function test_storno_reverses_the_collection_only_while_the_money_is_still_there(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'consignment')->assertOk();
        $this->deliver($order);
        $this->receive($order)->assertOk();
        $storno = fn () => $this->actingAs($this->admin)->postJson(route('payments.store', $order), ['action' => 'reverse', 'version' => $order->fresh()->version, 'note' => 'Incasso registrato per errore']);
        $this->riderAction($this->andrea, 'deposit', ['store_amount' => '50'])->assertOk();
        $this->goods($order, 'pay_store', ['holder' => 'office', 'amount' => '50', 'submission_key' => (string) Str::uuid()])->assertOk();
        $storno()->assertConflict();
        $this->assertNull($order->fresh()->receipt_voided_at);

        $second = $this->order();
        $this->pickUp($second, 'consignment')->assertOk();
        $this->deliver($second);
        $this->receive($second)->assertOk();
        $this->actingAs($this->admin)->postJson(route('payments.store', $second), ['action' => 'reverse', 'version' => $second->fresh()->version, 'note' => 'Incasso registrato per errore'])->assertOk();
        $this->assertSame(['awaiting_registration', 0], [$this->position($second)['state'], $this->position($second)['store_due_cents']]);
        $this->assertSame(0, $this->rider($this->andrea)['store']);
        $this->assertLedgerBalanced();
    }

    public function test_the_admin_corrects_a_wrong_pickup_mode_only_before_money_moves(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'advance_personal')->assertOk();
        $this->goods($order, 'reverse_pickup', ['note' => 'no'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->goods($order, 'reverse_pickup', ['note' => 'Il rider ha preso la merce in contrassegno'])->assertOk();
        $this->assertNull($order->fresh()->goods_pickup_mode);
        $this->assertSame(0, $this->rider($this->andrea)['owed']);
        $this->goods($order, 'record_pickup', ['goods_pickup' => 'consignment'])->assertOk();
        $this->assertSame(GoodsPickupMode::Consignment, $order->fresh()->goods_pickup_mode);
        $this->goods($order, 'record_pickup', ['goods_pickup' => 'consignment'])->assertConflict();

        $reimbursed = $this->order();
        $this->pickUp($reimbursed, 'advance_personal')->assertOk();
        $this->riderAction($this->andrea, 'reimburse', ['amount' => '50', 'method' => 'cash'])->assertOk();
        $this->goods($reimbursed, 'reverse_pickup', ['note' => 'Modalità sbagliata'])->assertConflict();
        $this->assertSame(GoodsPickupMode::AdvancePersonal, $reimbursed->fresh()->goods_pickup_mode);
        $this->assertSame(2, FinanceOperation::where('kind', 'advance_paid')->count());
        $this->assertSame(1, FinanceOperation::where('kind', 'reversal')->count());
        $this->assertLedgerBalanced();
    }

    public function test_only_the_admin_moves_money_and_riders_cannot_use_admin_endpoints(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'consignment')->assertOk();
        $this->actingAs($this->andrea)->postJson(route('goods.rider', $this->andrea), ['action' => 'assign_fund', 'amount' => '100', 'submission_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->andrea)->postJson(route('goods.order', $order), ['action' => 'pay_store', 'version' => $order->fresh()->version, 'holder' => 'office', 'amount' => '50', 'submission_key' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame(1, FinanceOperation::count());
    }

    public function test_ledger_rows_cannot_be_changed_or_deleted(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'advance_personal')->assertOk();
        $operation = FinanceOperation::sole();
        $this->expectException(LogicException::class);
        $operation->forceFill(['amount_cents' => 1])->save();
    }

    public function test_entries_cannot_be_deleted(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'advance_personal')->assertOk();
        $this->expectException(LogicException::class);
        FinanceEntry::firstOrFail()->delete();
    }

    public function test_delivery_is_blocked_while_the_pickup_mode_is_missing(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'consignment')->assertOk();
        // Caso di emergenza: modalità rettificata e non ancora registrata di nuovo.
        $this->goods($order, 'reverse_pickup', ['note' => 'Da verificare con il rider'])->assertOk();
        $this->advance($this->andrea, $order, 'in_transit')->assertOk();
        $this->advance($this->andrea, $order, 'out_for_delivery')->assertOk();
        $this->advance($this->andrea, $order, 'delivered')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_the_shop_sees_only_its_own_positions_in_simple_words(): void
    {
        $consignment = $this->order();
        $this->pickUp($consignment, 'consignment')->assertOk();
        $this->deliver($consignment);
        $this->receive($consignment)->assertOk();
        $advance = $this->order();
        $this->pickUp($advance, 'advance_personal')->assertOk();
        $this->actingAs($this->customer, 'customer')->getJson('/api/v1/customer/goods-payments')->assertOk()
            ->assertJsonPath('totals.to_settle', 5000)->assertJsonCount(2, 'data')
            ->assertJsonFragment(['reference' => $consignment->reference, 'state_label' => 'Pagamento ricevuto, da restituirti', 'due_cents' => 5000, 'collected' => true])
            ->assertJsonFragment(['reference' => $advance->reference, 'state_label' => 'Pagato al ritiro', 'paid_at_pickup' => true])
            ->assertJsonMissingPath('data.0.holder_id')->assertJsonMissingPath('data.0.rider_id');
        $other = User::factory()->create(['role' => UserRole::Customer]);
        $this->actingAs($other, 'customer')->getJson('/api/v1/customer/goods-payments')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('totals.to_settle', 0);
    }

    public function test_the_rider_sees_own_money_and_the_admin_manages_it(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'advance_personal')->assertOk();
        $this->actingAs($this->andrea)->get(route('rider-operations.mine'))->assertOk()->assertSee('Merce e anticipi')->assertSee('Anticipi da rimborsare a te')->assertSee('€ 50,00')->assertDontSee('Registra versamento');
        $this->actingAs($this->angelo)->get(route('rider-operations.show', $this->andrea))->assertForbidden();
        $this->actingAs($this->admin)->get(route('rider-operations.show', $this->andrea))->assertOk()->assertSee('Rimborsa anticipi')->assertSee('Registra versamento')->assertSee('Merce pagata al negozio al ritiro');
        $this->get(route('orders.show', $order))->assertOk()->assertSee('Situazione della merce')->assertSee('Anticipo da recuperare alla consegna')->assertSee('Con denaro di Andrea Prova');
    }

    public function test_the_amount_to_register_is_never_zero_while_money_is_due(): void
    {
        $prepaid = $this->order('prepaid');
        $cod = $this->order();
        $tile = fn (Order $order) => $this->actingAs($this->admin)->get(route('orders.show', $order))->assertOk();
        $tile($prepaid)->assertSee('data-receipt-tile="due"', false)->assertSeeInOrder(['Incasso da registrare', '€ 7,00', 'Tariffa dovuta dal mittente']);
        $tile($cod)->assertSeeInOrder(['Incasso da registrare', '€ 57,00', 'Spedizione € 7,00 + merce € 50,00 dal destinatario']);
        $this->pickUp($cod, 'consignment')->assertOk();
        $this->deliver($cod);
        $this->receive($cod)->assertOk();
        $tile($cod)->assertSee('data-receipt-tile="paid"', false)->assertSee('merce riscossa € 50,00, non è un ricavo');
    }

    public function test_the_launch_reset_refuses_to_erase_goods_money(): void
    {
        $order = $this->order();
        $this->pickUp($order, 'advance_personal')->assertOk();
        $this->artisan('app:reset-for-launch')->expectsOutputToContain('Il registro della merce contiene movimenti')->assertFailed();
        $this->assertSame(1, FinanceOperation::count());
    }
}
