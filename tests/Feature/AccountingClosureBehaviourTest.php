<?php

namespace Tests\Feature;

use App\Models\AccountingControl;
use App\Models\Expense;
use App\Models\FinancialMovement;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\PendingAccount;
use App\Models\PendingSettlement;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Chiusura contabile fino all'11/12/2026, verificata il 12/12/2026: blocca registrazioni, modifiche e annullamenti datati
 * nel periodo chiuso; arretrati, sospesi, pagamenti parziali e storni si registrano oggi; le spedizioni continuano;
 * il saldo iniziale resta cumulativo.
 */
class AccountingClosureBehaviourTest extends TestCase
{
    use RefreshDatabase;

    private const ClosedMessage = 'Il periodo contabile è chiuso. Un amministratore deve riaprirlo con una motivazione prima di modificare queste registrazioni.';

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-10 12:00', 'Europe/Rome'));
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        $this->customer = User::factory()->create(['role' => UserRole::Customer]);
    }

    private function closeThroughDecember11(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 12:00', 'Europe/Rome'));
        $this->patch('/settings/accounting', ['action' => 'close', 'closed_through' => '2026-12-11', 'version' => AccountingControl::firstOrFail()->version, 'reason' => 'Chiusura fino all’11 dicembre'])->assertSessionHasNoErrors();
    }

    /** @param array<string, mixed> $attributes */
    private function delivery(string $deliveredAt, int $cents, array $attributes = []): Order
    {
        return Order::factory()->create(['customer_id' => $this->customer->id, 'status' => OrderStatus::Delivered, 'delivered_at' => Carbon::parse($deliveredAt, 'Europe/Rome'), 'shipping_type' => 'regional', 'price_cents' => $cents, ...$attributes]);
    }

    private function receive(Order $order): TestResponse
    {
        return $this->postJson(route('payments.store', $order), ['action' => 'receive', 'version' => $order->fresh()->version]);
    }

    private function openPending(string $occurredOn, int $euro, string $direction = 'incoming', ?Order $order = null): TestResponse
    {
        return $this->postJson('/pending', ['customer_id' => $this->customer->slug, 'order_id' => $order?->reference, 'subject' => 'Posizione', 'direction' => $direction, 'description' => 'Da regolare', 'amount' => (string) $euro, 'occurred_on' => $occurredOn]);
    }

    private function settle(PendingAccount $account, int $euro): TestResponse
    {
        return $this->postJson(route('pending.settle', $account), ['amount' => (string) $euro, 'submission_key' => (string) Str::uuid(), 'version' => $account->fresh()->version]);
    }

    /** @return array{opening: int, collected: int, expenses: int, closing: int} */
    private function statement(string $from, string $to): array
    {
        $statement = $this->get('/balance?period=custom&from='.$from.'&to='.$to)->viewData('statement');

        return ['opening' => $statement['opening'], 'collected' => $statement['collected'], 'expenses' => $statement['expenses'], 'closing' => $statement['closing']];
    }

    /** @return array<string, array{string}> */
    public static function operationsDatedInTheClosedPeriod(): array
    {
        return [
            'nuova spesa retrodatata' => ['expense.create'],
            'modifica di una spesa chiusa' => ['expense.update'],
            'annullamento di una spesa chiusa' => ['expense.void'],
            'nuovo movimento retrodatato' => ['movement.create'],
            'modifica di un movimento chiuso' => ['movement.update'],
            'annullamento di un movimento chiuso' => ['movement.void'],
            'nuovo sospeso retrodatato' => ['pending.create'],
            'modifica di un sospeso chiuso' => ['pending.update'],
            'annullamento di un sospeso chiuso' => ['pending.cancel'],
            'correzione di un pagamento registrato nel periodo chiuso' => ['settlement.correct'],
        ];
    }

    #[DataProvider('operationsDatedInTheClosedPeriod')]
    public function test_closed_period_refuses_backdated_registrations_changes_and_voids_with_409(string $operation): void
    {
        $this->postJson('/expenses', ['description' => 'Carburante', 'amount' => '12', 'spent_on' => '2026-12-10'])->assertCreated();
        $this->postJson('/movements', ['kind' => 'income', 'description' => 'Rimborso fornitore', 'amount' => '8', 'occurred_on' => '2026-12-10', 'submission_key' => (string) Str::uuid()])->assertCreated();
        $this->openPending('2026-12-10', 30)->assertOk();
        $this->openPending('2026-12-10', 20)->assertOk();
        [$untouched, $partial] = PendingAccount::orderBy('id')->get()->all();
        $this->settle($partial, 5)->assertOk();
        $expense = Expense::sole();
        $movement = FinancialMovement::sole();
        $settlement = PendingSettlement::sole();
        $this->closeThroughDecember11();

        $response = match ($operation) {
            'expense.create' => $this->postJson('/expenses', ['description' => 'Retrodatata', 'amount' => '5', 'spent_on' => '2026-12-11']),
            'expense.update' => $this->patchJson(route('expenses.update', $expense), ['description' => 'Carburante', 'amount' => '20', 'spent_on' => '2026-12-10', 'version' => $expense->version]),
            'expense.void' => $this->deleteJson(route('expenses.destroy', $expense)),
            'movement.create' => $this->postJson('/movements', ['kind' => 'income', 'description' => 'Retrodatato', 'amount' => '5', 'occurred_on' => '2026-12-11', 'submission_key' => (string) Str::uuid()]),
            'movement.update' => $this->patchJson(route('movements.update', $movement), ['kind' => 'income', 'description' => 'Rimborso fornitore', 'amount' => '9', 'occurred_on' => '2026-12-10', 'version' => $movement->version]),
            'movement.void' => $this->deleteJson(route('movements.destroy', $movement), ['version' => $movement->version]),
            'pending.create' => $this->openPending('2026-12-11', 40),
            'pending.update' => $this->patchJson(route('pending.update', $untouched), ['action' => 'update', 'version' => $untouched->version, 'subject' => 'Posizione', 'description' => 'Da regolare', 'due_on' => '2026-12-31']),
            'pending.cancel' => $this->patchJson(route('pending.update', $untouched), ['action' => 'cancel', 'version' => $untouched->version]),
            'settlement.correct' => $this->patchJson(route('pending.settlements.update', [$partial, $settlement]), ['amount' => '6', 'reason' => 'Importo corretto', 'version' => $partial->fresh()->version]),
        };

        $response->assertConflict()->assertJson(['message' => self::ClosedMessage]);
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'amount_cents' => 1200, 'voided_at' => null]);
        $this->assertDatabaseCount('financial_movements', 1);
        $this->assertDatabaseHas('financial_movements', ['id' => $movement->id, 'amount_cents' => 800, 'voided_at' => null]);
        $this->assertDatabaseCount('pending_accounts', 2);
        $this->assertDatabaseHas('pending_accounts', ['id' => $untouched->id, 'state' => 'open', 'due_on' => null]);
        $this->assertDatabaseHas('pending_settlements', ['id' => $settlement->id, 'amount_cents' => 500]);
    }

    public function test_expense_movement_and_pending_position_dated_today_are_accepted_after_the_closure(): void
    {
        $this->closeThroughDecember11();

        $responses = [
            $this->postJson('/expenses', ['description' => 'Carburante', 'amount' => '12', 'spent_on' => '2026-12-12']),
            $this->postJson('/movements', ['kind' => 'income', 'description' => 'Entrata', 'amount' => '8', 'occurred_on' => '2026-12-12', 'submission_key' => (string) Str::uuid()]),
            $this->openPending('2026-12-12', 30),
        ];

        $responses[0]->assertCreated();
        $responses[1]->assertCreated();
        $responses[2]->assertOk();
        $this->assertDatabaseHas('expenses', ['amount_cents' => 1200, 'spent_on' => '2026-12-12 00:00:00']);
        $this->assertDatabaseHas('financial_movements', ['amount_cents' => 800, 'occurred_on' => '2026-12-12 00:00:00']);
        $this->assertDatabaseHas('pending_accounts', ['amount_cents' => 3000, 'occurred_on' => '2026-12-12 00:00:00']);
    }

    public function test_delivery_of_the_closed_period_is_collected_today_without_changing_the_closed_period(): void
    {
        $order = $this->delivery('2026-12-05 10:00', 1000);
        $this->closeThroughDecember11();
        $this->get('/balance?period=today')->assertViewHas('arrearsOutstanding', 1000)->assertViewHas('arrearsCount', 1);

        $response = $this->receive($order);

        $response->assertOk();
        $this->assertDatabaseHas('payment_entries', ['order_id' => $order->id, 'amount_cents' => 1000, 'created_at' => '2026-12-12 11:00:00']);
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertSame(['opening' => 0, 'collected' => 0, 'expenses' => 0, 'closing' => 0], $this->statement('2026-12-01', '2026-12-11'));
        $this->assertSame(['opening' => 0, 'collected' => 1000, 'expenses' => 0, 'closing' => 1000], $this->statement('2026-12-12', '2026-12-12'));
    }

    public function test_delivery_of_the_closed_period_is_followed_by_a_pending_account_and_partial_payments_registered_today(): void
    {
        $order = $this->delivery('2026-12-05 10:00', 1000);
        $this->closeThroughDecember11();
        $this->openPending('2026-12-12', 10, order: $order)->assertOk();
        $account = PendingAccount::sole();

        $first = $this->settle($account, 4);
        $unpaidAfterFirst = $order->fresh()->paid_at;
        $second = $this->settle($account, 6);

        $first->assertOk();
        $second->assertOk();
        $this->assertNull($unpaidAfterFirst);
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertDatabaseHas('pending_accounts', ['id' => $account->id, 'state' => 'paid', 'settled_cents' => 1000]);
        $this->assertSame([400, 600], PaymentEntry::where('order_id', $order->id)->orderBy('id')->pluck('amount_cents')->all());
        $this->assertSame(['2026-12-12', '2026-12-12'], PaymentEntry::where('order_id', $order->id)->get()->map(fn (PaymentEntry $entry): string => $entry->created_at->timezone('Europe/Rome')->toDateString())->all());
        $this->assertSame(['opening' => 0, 'collected' => 0, 'expenses' => 0, 'closing' => 0], $this->statement('2026-12-01', '2026-12-11'));
    }

    public function test_pending_positions_of_the_closed_period_accept_partial_and_final_payments_today(): void
    {
        $this->openPending('2026-12-10', 30)->assertOk();
        $this->openPending('2026-12-10', 12, 'outgoing')->assertOk();
        [$incoming, $outgoing] = PendingAccount::orderBy('id')->get()->all();
        $this->closeThroughDecember11();

        $partial = $this->settle($incoming, 10);
        $partialState = $incoming->fresh()->state;
        $final = $this->settle($incoming, 20);
        $paidOut = $this->settle($outgoing, 12);

        $partial->assertOk();
        $final->assertOk();
        $paidOut->assertOk();
        $this->assertSame('partially_paid', $partialState);
        $this->assertDatabaseHas('pending_accounts', ['id' => $incoming->id, 'state' => 'paid', 'settled_cents' => 3000]);
        $this->assertDatabaseHas('pending_accounts', ['id' => $outgoing->id, 'state' => 'paid', 'settled_cents' => 1200]);
        $this->assertDatabaseHas('expenses', ['amount_cents' => 1200, 'spent_on' => '2026-12-12 00:00:00']);
    }

    public function test_reversal_of_a_receipt_from_the_closed_period_is_booked_today_and_leaves_the_closed_period_intact(): void
    {
        $order = $this->delivery('2026-12-10 09:00', 1000);
        $this->receive($order)->assertOk();
        $original = PaymentEntry::sole();
        $this->closeThroughDecember11();
        $closedBefore = $this->statement('2026-12-01', '2026-12-11');

        $response = $this->postJson(route('payments.store', $order), ['action' => 'reverse', 'version' => $order->fresh()->version, 'note' => 'Consegna contestata']);

        $response->assertOk();
        $this->assertSame(['opening' => 0, 'collected' => 1000, 'expenses' => 0, 'closing' => 1000], $closedBefore);
        $this->assertSame($closedBefore, $this->statement('2026-12-01', '2026-12-11'));
        $this->assertDatabaseHas('payment_entries', ['id' => $original->id, 'amount_cents' => 1000, 'created_at' => '2026-12-10 11:00:00']);
        $this->assertDatabaseHas('payment_entries', ['order_id' => $order->id, 'kind' => 'reversal', 'amount_cents' => -1000, 'created_at' => '2026-12-12 11:00:00']);
        $this->get('/balance?period=custom&from=2026-12-01&to=2026-12-11')->assertViewHas('grossIncome', 1000);
        $this->get('/balance?period=today')->assertViewHas('grossIncome', -1000);
    }

    public function test_shipments_in_progress_keep_moving_after_the_closure(): void
    {
        $paidShipment = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => OrderStatus::OutForDelivery, 'price_cents' => 700]);
        $freeShipment = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => OrderStatus::OutForDelivery, 'price_cents' => 0]);
        $this->closeThroughDecember11();

        $paidDelivered = $this->patch('/orders/'.$paidShipment->slug, ['status' => 'delivered', 'version' => $paidShipment->version]);
        $freeDelivered = $this->patch('/orders/'.$freeShipment->slug, ['status' => 'delivered', 'version' => $freeShipment->version]);

        $paidDelivered->assertSessionHasNoErrors();
        $freeDelivered->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Delivered, $paidShipment->fresh()->status);
        $this->assertNull($paidShipment->fresh()->paid_at);
        $this->assertSame(OrderStatus::Delivered, $freeShipment->fresh()->status);
        $this->assertNotNull($freeShipment->fresh()->paid_at);
        $this->assertDatabaseHas('payment_entries', ['order_id' => $freeShipment->id, 'amount_cents' => 0]);
        $this->get('/balance?period=today')->assertViewHas('orders', fn ($orders): bool => $orders->pluck('id')->all() === [$paidShipment->id]);
    }

    public function test_opening_balance_stays_cumulative_before_across_and_after_the_closure(): void
    {
        $this->travelTo(Carbon::parse('2026-11-20 12:00', 'Europe/Rome'));
        $this->receive($this->delivery('2026-11-20 10:00', 1000))->assertOk();
        $this->travelTo(Carbon::parse('2026-12-10 12:00', 'Europe/Rome'));
        $this->postJson('/expenses', ['description' => 'Carburante', 'amount' => '3', 'spent_on' => '2026-12-10'])->assertCreated();
        $this->closeThroughDecember11();
        $this->receive($this->delivery('2026-12-12 10:00', 500))->assertOk();

        $closedPeriod = $this->statement('2026-12-01', '2026-12-11');
        $today = $this->statement('2026-12-12', '2026-12-12');
        $afterWithoutMovements = $this->statement('2026-12-13', '2026-12-31');
        $wholeYear = $this->statement('2026-01-01', '2026-12-31');

        $this->assertSame(['opening' => 1000, 'collected' => 0, 'expenses' => 300, 'closing' => 700], $closedPeriod);
        $this->assertSame(['opening' => 700, 'collected' => 500, 'expenses' => 0, 'closing' => 1200], $today);
        $this->assertSame(['opening' => 1200, 'collected' => 0, 'expenses' => 0, 'closing' => 1200], $afterWithoutMovements);
        $this->assertSame(['opening' => 0, 'collected' => 1500, 'expenses' => 300, 'closing' => 1200], $wholeYear);
    }
}
