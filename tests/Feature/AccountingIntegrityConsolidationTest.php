<?php

namespace Tests\Feature;

use App\Models\EconomicAudit;
use App\Models\Expense;
use App\Models\FinancialMovement;
use App\Models\Order;
use App\Models\PendingAccount;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Consolidamento contabile: arretrati da registrare (A2), data degli annullamenti (B1), date future, tariffe e dati storici. */
class AccountingIntegrityConsolidationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-11-20 12:00', 'Europe/Rome'));
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($this->admin);
    }

    private function delivered(string $deliveredAt, int $cents, array $attributes = []): Order
    {
        return Order::factory()->create(['status' => OrderStatus::Delivered, 'delivered_at' => Carbon::parse($deliveredAt, 'Europe/Rome'), 'price_cents' => $cents, ...$attributes]);
    }

    public function test_unpaid_deliveries_of_previous_periods_are_reported_as_arrears_beside_the_period_receivables(): void
    {
        $october = $this->delivered('2026-10-20 10:00', 1500);
        $this->delivered('2026-11-10 10:00', 2000);
        $this->delivered('2026-10-05 10:00', 900, ['receipt_voided_at' => Carbon::parse('2026-10-06 10:00', 'Europe/Rome')]);
        $this->delivered('2026-10-07 10:00', 700, ['paid_at' => Carbon::parse('2026-10-08 10:00', 'Europe/Rome')]);

        $unpaid = Order::whereNull('paid_at')->whereNull('receipt_voided_at')->pluck('id')->sort()->values()->all();
        // Vista predefinita (decisione D6): tutte le consegne da registrare, arretrati compresi.
        $this->get('/balance?month=2026-11')->assertOk()
            ->assertViewHas('receiptScope', 'all')
            ->assertViewHas('outstanding', 2000)->assertViewHas('periodReceivableCount', 1)
            ->assertViewHas('arrearsOutstanding', 1500)->assertViewHas('arrearsCount', 1)
            ->assertViewHas('receivableTotal', 3500)->assertViewHas('receivableCount', 2)
            ->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->sort()->values()->all() === $unpaid)
            ->assertSee('€ 15,00 arretrati da periodi precedenti (1)');
        $this->get('/balance?month=2026-11&receipts_scope=period')->assertOk()
            ->assertViewHas('outstanding', 2000)
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 1);

        $this->postJson(route('payments.store', $october), ['action' => 'receive', 'version' => $october->fresh()->version])->assertOk();
        $this->get('/balance?month=2026-11')->assertViewHas('arrearsOutstanding', 0)->assertViewHas('arrearsCount', 0)->assertViewHas('receivableTotal', 2000);
    }

    public function test_arrears_subtract_partial_settlements_and_count_only_the_margin_of_out_of_region_tariffs(): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $partial = $this->delivered('2026-10-20 10:00', 1500, ['customer_id' => $customer->id]);
        $this->delivered('2026-10-21 10:00', 1200, ['shipping_type' => 'external', 'carrier_cost_cents' => 700]);
        $this->postJson('/pending', ['customer_id' => $customer->slug, 'order_id' => $partial->slug, 'subject' => 'Residuo', 'direction' => 'incoming', 'description' => 'Spedizione', 'amount' => '15', 'occurred_on' => now()->toDateString()])->assertOk();
        $account = PendingAccount::firstOrFail();
        $this->postJson('/pending/'.$account->slug.'/settlements', ['amount' => '5', 'submission_key' => (string) Str::uuid(), 'version' => $account->version])->assertOk();

        // 15 − 5 già incassati + margine 12 − 7 del vettore.
        $this->get('/balance?month=2026-11')->assertViewHas('arrearsOutstanding', 1500)->assertViewHas('arrearsCount', 2)->assertViewHas('outstanding', 0);
    }

    public function test_the_full_receivables_list_stops_at_the_end_of_the_selected_period(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 12:00', 'Europe/Rome'));
        $november = $this->delivered('2026-11-10 10:00', 2000);
        $this->delivered('2026-12-02 10:00', 3000);

        $this->get('/balance?month=2026-11')->assertOk()
            ->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [$november->id]);
        $this->get('/balance?month=2026-12')->assertViewHas('outstanding', 3000)->assertViewHas('arrearsOutstanding', 2000);
    }

    public function test_an_unknown_receivables_scope_is_rejected(): void
    {
        $this->get('/balance?receipts_scope=everything')->assertSessionHasErrors('receipts_scope');
    }

    public function test_cancellations_are_counted_on_the_date_of_the_cancellation_event(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 12:00', 'Europe/Rome'));
        $order = Order::factory()->create(['status' => OrderStatus::Cancelled]);
        $order->events()->create(['user_id' => $this->admin->id, 'status' => OrderStatus::Cancelled, 'note' => 'Annullato dal negozio']);
        $this->travelTo(Carbon::parse('2026-12-03 12:00', 'Europe/Rome'));
        // Un passaggio successivo (per esempio la restituzione completata) aggiorna l'ordine a dicembre.
        $order->forceFill(['version' => $order->version + 1])->save();
        $legacy = Order::factory()->create(['status' => OrderStatus::Cancelled]);

        $this->get('/balance?month=2026-11')->assertViewHas('cancelledCount', 1);
        $this->get('/balance?month=2026-12')->assertViewHas('cancelledCount', 1);
        $this->assertTrue($legacy->events()->doesntExist());
    }

    public function test_the_agreed_tariff_cannot_be_changed_by_a_new_proposal_after_acceptance(): void
    {
        $rider = User::factory()->create(['role' => UserRole::Rider]);
        $accepted = Order::factory()->logistics()->create(['status' => OrderStatus::Accepted, 'rider_id' => $rider->id, 'pickup_rider_id' => $rider->id]);
        $delivered = Order::factory()->logistics()->create(['status' => OrderStatus::Delivered, 'delivered_at' => now(), 'rider_id' => $rider->id]);

        foreach ([$accepted, $delivered] as $order) {
            $this->patchJson(route('prices.update', $order), ['action' => 'propose', 'price' => '9', 'reason' => 'Peso diverso al ritiro', 'version' => $order->version])->assertConflict();
            $this->assertSame([500, 'agreed', 0], [$order->fresh()->price_cents, $order->fresh()->price_state, $order->priceProposals()->count()]);
        }
    }

    private function openPending(User $customer, Order $order, string $euro): PendingAccount
    {
        $this->postJson('/pending', ['customer_id' => $customer->slug, 'order_id' => $order->slug, 'subject' => 'Residuo', 'direction' => 'incoming', 'description' => 'Spedizione', 'amount' => $euro, 'occurred_on' => now()->toDateString()])->assertOk();

        return PendingAccount::where('order_id', $order->id)->firstOrFail();
    }

    private function settle(PendingAccount $account, string $euro): void
    {
        $this->postJson('/pending/'.$account->slug.'/settlements', ['amount' => $euro, 'submission_key' => (string) Str::uuid(), 'version' => $account->fresh()->version])->assertOk();
    }

    public function test_future_dates_are_refused_for_expenses_and_manual_movements_but_allowed_for_pending_positions(): void
    {
        $tomorrow = now('Europe/Rome')->addDay()->toDateString();
        $this->postJson('/expenses', ['description' => 'Carburante', 'amount' => '10', 'spent_on' => $tomorrow, 'submission_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('spent_on');
        $this->postJson('/movements', ['kind' => 'income', 'description' => 'Entrata', 'amount' => '10', 'occurred_on' => $tomorrow, 'submission_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('occurred_on');
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $this->postJson('/pending', ['customer_id' => $customer->slug, 'subject' => 'Acconto', 'direction' => 'incoming', 'description' => 'Servizio', 'amount' => '30', 'occurred_on' => '2026-12-05', 'due_on' => '2027-01-15'])->assertOk();
        $this->assertSame(0, Expense::count() + FinancialMovement::count());
        $this->assertDatabaseHas('pending_accounts', ['amount_cents' => 3000, 'state' => 'open']);
    }

    public function test_pending_positions_with_a_future_origin_enter_the_balance_only_from_their_date(): void
    {
        $this->receiveDelivered('2026-11-18 10:00', 1000);
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $this->postJson('/pending', ['customer_id' => $customer->slug, 'subject' => 'Acconto', 'direction' => 'incoming', 'description' => 'Servizio', 'amount' => '30', 'occurred_on' => '2026-12-05', 'due_on' => '2027-01-15'])->assertOk();

        // Oggi è il 20/11: periodo che termina nel futuro, periodo interamente futuro e periodo corrente vedono la stessa situazione.
        foreach (['year=2026', 'month=2027-01', 'period=custom&from=2026-11-01&to=2026-12-31', 'month=2026-11'] as $query) {
            $response = $this->get('/balance?'.$query)->assertOk();
            $statement = $response->viewData('statement');
            $this->assertSame([1000, 0, 1000], [$statement['closing'], $statement['pending'], $statement['accounting']], $query);
            $this->assertSame('2026-11-20', $response->viewData('referenceDate')->toDateString(), $query);
        }
        $future = $this->get('/balance?month=2027-01')->viewData('statement');
        $this->assertSame([1000, 0, 0], [$future['opening'], $future['collected'], $future['available']]);
        // La pagina Sospesi elenca già la posizione: è un'anagrafica, non una situazione a una data.
        $this->get('/pending')->assertOk()->assertSee('Acconto');

        $this->travelTo(Carbon::parse('2026-12-06 12:00', 'Europe/Rome'));
        foreach (['year=2026', 'month=2026-12', 'month=2027-01'] as $query) {
            $statement = $this->get('/balance?'.$query)->viewData('statement');
            $this->assertSame([1000, 3000, 4000], [$statement['closing'], $statement['pending'], $statement['accounting']], $query);
        }
        $this->assertSame(0, $this->get('/balance?month=2026-11')->viewData('statement')['pending']);
    }

    private function receiveDelivered(string $deliveredAt, int $cents): Order
    {
        $order = $this->delivered($deliveredAt, $cents);
        $this->postJson(route('payments.store', $order), ['action' => 'receive', 'version' => $order->version])->assertOk();

        return $order;
    }

    public function test_out_of_region_receipts_collect_the_gross_tariff_while_the_balance_counts_the_ea_express_margin(): void
    {
        $rider = User::factory()->create(['role' => UserRole::Rider]);
        $external = $this->delivered('2026-11-15 10:00', 1200, ['shipping_type' => 'external', 'carrier_cost_cents' => 700, 'rider_id' => $rider->id]);

        $this->get('/balance?month=2026-11')->assertOk()->assertViewHas('outstanding', 500)->assertSee('Margine · cliente € 12,00 − vettore € 7,00');
        $this->postJson(route('payments.store', $external), ['action' => 'receive', 'received_amount' => '12', 'version' => $external->fresh()->version])->assertOk();
        $this->get('/balance?month=2026-11')->assertViewHas('outstanding', 0)->assertViewHas('cash', 500);
        $this->assertDatabaseHas('payment_entries', ['order_id' => $external->id, 'amount_cents' => 1200, 'ea_amount_cents' => 500, 'cash_amount_cents' => 1200]);
    }

    public function test_historical_rider_declarations_are_preserved_and_never_changed_by_receipts_or_reversals(): void
    {
        $rider = User::factory()->create(['role' => UserRole::Rider]);
        $received = $this->delivered('2026-11-15 10:00', 1500, ['rider_id' => $rider->id]);
        $reversed = $this->delivered('2026-11-16 10:00', 900, ['rider_id' => $rider->id]);
        foreach ([[$received, 1500], [$reversed, 1200]] as [$order, $cents]) {
            DB::table('receipt_declarations')->insert(['slug' => (string) Str::uuid(), 'order_id' => $order->id, 'rider_id' => $rider->id, 'amount_cents' => $cents, 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        $before = DB::table('receipt_declarations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        $this->postJson(route('payments.store', $received), ['action' => 'receive', 'version' => $received->version])->assertOk();
        $this->postJson(route('payments.store', $reversed), ['action' => 'reverse', 'version' => $reversed->version, 'note' => 'Tariffa non dovuta'])->assertOk();
        $this->postJson(route('payments.store', $reversed), ['action' => 'restore', 'version' => $reversed->fresh()->version, 'note' => 'Storno annullato'])->assertOk();

        $this->assertTrue(Schema::hasTable('receipt_declarations'));
        $this->assertSame($before, DB::table('receipt_declarations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->get('/balance?month=2026-11')->assertOk()->assertDontSee('Dichiarato dal Rider');
    }

    public function test_arrears_receipts_and_pending_positions_are_never_counted_twice(): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $order = $this->delivered('2026-10-20 10:00', 1500, ['customer_id' => $customer->id]);
        $account = $this->openPending($customer, $order, '15');
        $this->settle($account, '5');
        $this->receiveDelivered('2026-11-10 10:00', 2000);

        $response = $this->get('/balance?month=2026-11')->assertOk();
        $statement = $response->viewData('statement');
        // 5 incassati a novembre dal sospeso + 20 di incasso diretto; residuo 10 dell'arretrato una sola volta.
        $this->assertSame([2500, 2500, 1000, 3500], [$statement['collected'], $statement['closing'], $statement['pending'], $statement['accounting']]);
        $this->assertSame([1000, 1, 0, 1000], [$response->viewData('arrearsOutstanding'), $response->viewData('arrearsCount'), $response->viewData('outstanding'), $response->viewData('receivableTotal')]);
        $this->assertSame(1000, $response->viewData('pendingIncoming'));
        $this->assertTrue($response->viewData('orders')->pluck('id')->all() === [$order->id]);
    }

    public function test_corrections_keep_before_and_after_in_the_audit_and_respect_closed_periods_and_roles(): void
    {
        $this->travelTo(Carbon::parse('2026-09-20 12:00', 'Europe/Rome'));
        $expense = Expense::factory()->create(['user_id' => $this->admin->id, 'amount_cents' => 1000, 'spent_on' => '2026-09-20']);
        $this->postJson('/movements', ['kind' => 'income', 'description' => 'Entrata', 'amount' => '10', 'occurred_on' => '2026-09-20', 'submission_key' => (string) Str::uuid()])->assertCreated();
        $movement = FinancialMovement::firstOrFail();
        $this->patchJson(route('expenses.update', $expense), ['description' => 'Carburante', 'amount' => '12', 'spent_on' => '2026-09-20', 'version' => 1])->assertOk();
        $this->patchJson(route('movements.update', $movement), ['kind' => 'income', 'description' => 'Entrata', 'amount' => '11', 'occurred_on' => '2026-09-20', 'version' => 1])->assertOk();
        foreach ([['expenses', $expense->id, 'expense.updated', 1000, 1200], ['financial_movements', $movement->id, 'movement.updated', 1000, 1100]] as [$type, $id, $action, $before, $after]) {
            $audit = EconomicAudit::where('entity_type', $type)->where('entity_id', $id)->where('action', $action)->sole();
            $this->assertSame([$before, $after, $this->admin->id], [$audit->before['amount_cents'], $audit->after['amount_cents'], $audit->user_id]);
        }

        $rider = User::factory()->create(['role' => UserRole::Rider]);
        $this->actingAs($rider)->patchJson(route('movements.update', $movement), ['kind' => 'income', 'description' => 'Entrata', 'amount' => '99', 'occurred_on' => '2026-09-20', 'version' => 2])->assertForbidden();
        $this->actingAs($rider)->patchJson(route('expenses.update', $expense), ['description' => 'Carburante', 'amount' => '99', 'spent_on' => '2026-09-20', 'version' => 2])->assertForbidden();

        $this->travelTo(Carbon::parse('2026-10-05 12:00', 'Europe/Rome'));
        $this->actingAs($this->admin)->patch('/settings/accounting', ['action' => 'close', 'closed_through' => '2026-09-30', 'version' => 1, 'reason' => 'Settembre verificato'])->assertRedirect();
        $this->patchJson(route('movements.update', $movement), ['kind' => 'income', 'description' => 'Entrata', 'amount' => '50', 'occurred_on' => '2026-09-20', 'version' => 2])->assertConflict();
        $this->deleteJson(route('movements.destroy', $movement), ['version' => 2])->assertConflict();
        $this->assertSame([1200, 1100, null], [$expense->fresh()->amount_cents, $movement->fresh()->amount_cents, $movement->fresh()->voided_at]);
    }

    public function test_the_full_receivables_list_paginates_arrears_and_keeps_the_scope_in_the_links(): void
    {
        foreach (range(1, 12) as $day) {
            $this->delivered(sprintf('2026-10-%02d 10:00', $day), 1000 + $day);
        }

        $first = $this->get('/balance?month=2026-11')->assertOk()->assertViewHas('arrearsCount', 12)->assertViewHas('orders', fn ($orders) => $orders->count() === 10 && $orders->total() === 12);
        $first->assertSee('orders_page=2', false);
        $this->get('/balance?month=2026-11&orders_page=2')->assertViewHas('orders', fn ($orders) => $orders->count() === 2 && $orders->currentPage() === 2);
        $this->get('/balance?month=2026-11&receipts_scope=period&orders_page=2')->assertViewHas('orders', fn ($orders) => $orders->total() === 0)
            ->assertSee('Nessun incasso da registrare nel periodo: ci sono arretrati da periodi precedenti.');
    }
}
