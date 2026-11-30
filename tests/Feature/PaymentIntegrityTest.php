<?php

namespace Tests\Feature;

use App\Events\WorkspaceUpdated;
use App\Models\EconomicAudit;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\PendingAccount;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $attributes = []): Order
    {
        return Order::factory()->create([
            'customer_id' => User::factory()->state(['role' => UserRole::Customer]),
            'status' => OrderStatus::Delivered, 'delivered_at' => now(), 'shipping_type' => 'external',
            'price_cents' => 1000, 'quoted_price_cents' => 1000, 'carrier_cost_cents' => 400,
            'pricing_version' => 1, 'price_state' => 'agreed', ...$attributes,
        ]);
    }

    public static function invalidReceipts(): array
    {
        return ['zero' => ['0'], 'negative' => ['-1'], 'partial' => ['6'], 'overpayment' => ['10.01']];
    }

    #[DataProvider('invalidReceipts')]
    public function test_direct_receipt_rejects_any_amount_other_than_the_positive_full_balance(string $amount): void
    {
        $order = $this->order();
        $before = $order->fresh()->getAttributes();
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->postJson('/balance/'.$order->slug.'/payment', [
                'action' => 'receive', 'version' => 1, 'received_amount' => $amount,
                'price_cents' => 1, 'paid_at' => now()->toIso8601String(), 'ea_amount_cents' => 99999,
            ])->assertUnprocessable()->assertJsonValidationErrors('received_amount');
        $this->assertSame($before, $order->fresh()->getAttributes());
        $this->assertDatabaseCount('payment_entries', 0);
        $this->assertDatabaseCount('economic_audits', 0);
    }

    public function test_full_receipt_reverse_and_compensating_restore_preserve_the_original_receipt(): void
    {
        $order = $this->order();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $path = '/balance/'.$order->slug.'/payment';
        $this->actingAs($admin)->postJson($path, ['action' => 'receive', 'version' => 1, 'received_amount' => '10,00'])->assertOk();
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertSame($admin->id, $order->fresh()->paid_by);
        $this->postJson($path, ['action' => 'reverse', 'version' => 2, 'note' => 'Rettifica'])->assertOk();
        $this->postJson(route('payments.store', $order), ['action' => 'refund', 'version' => $order->fresh()->version, 'note' => 'Restituzione effettiva verificata separatamente'])->assertOk();
        $this->assertNull($order->fresh()->paid_at);
        $this->assertSame(0, (int) PaymentEntry::sum('amount_cents'));
        $this->postJson($path, ['action' => 'restore', 'version' => $order->fresh()->version, 'note' => 'Nuova registrazione'])->assertOk();
        $this->assertNull($order->fresh()->paid_at);
        $this->postJson($path, ['action' => 'receive', 'version' => $order->fresh()->version, 'received_amount' => '10'])->assertOk();
        $this->assertDatabaseCount('payment_entries', 5);
        $original = PaymentEntry::oldest('id')->first();
        $negative = PaymentEntry::where('kind', 'reversal')->sole();
        $restored = PaymentEntry::where('kind', 'restoration')->sole();
        $this->assertSame($original->id, $negative->original_entry_id);
        $this->assertSame($negative->id, $restored->original_entry_id);
        $this->assertSame(0, $restored->cash_amount_cents);
        $this->assertSame(1000, (int) PaymentEntry::sum('cash_amount_cents'));
        $this->assertSame(1000, (int) PaymentEntry::sum('amount_cents'));
        $this->assertSame(600, (int) PaymentEntry::sum('ea_amount_cents'));
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertSame(1000, $order->fresh()->price_cents);
        $this->assertSame(400, $order->fresh()->carrier_cost_cents);
    }

    public function test_reversing_historical_external_receipts_preserves_mixed_and_null_allocations(): void
    {
        $this->freezeTime();
        $order = $this->order(['paid_at' => now()]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        foreach ([[400, null], [600, 200]] as [$amount, $retained]) {
            $entry = new PaymentEntry;
            $entry->order_id = $order->id;
            $entry->user_id = $admin->id;
            $entry->amount_cents = $amount;
            $entry->ea_amount_cents = $retained;
            $entry->method = 'cash';
            $entry->note = 'Incasso storico';
            $entry->save();
        }
        $this->actingAs($admin)->get('/balance')->assertViewHas('cash', 600)
            ->assertViewHas('receiptEconomics', ['gross' => 1000, 'retained' => 600, 'carrier' => 400, 'unallocated' => 1]);

        $this->postJson(route('payments.store', $order), ['action' => 'reverse', 'version' => 1, 'note' => 'Rimborso degli incassi storici'])->assertOk();
        $this->postJson(route('payments.store', $order), ['action' => 'refund', 'version' => $order->fresh()->version, 'note' => 'Restituzione effettiva verificata separatamente'])->assertOk();

        $this->get('/balance')->assertViewHas('cash', 0)->assertViewHas('reversalTotal', 1000)
            ->assertViewHas('receiptEconomics', ['gross' => 0, 'retained' => 0, 'carrier' => 0, 'unallocated' => 1]);
        $this->assertSame(-600, (int) PaymentEntry::where('kind', 'reversal')->sum('ea_amount_cents'));
        $this->assertSame(2, PaymentEntry::where('kind', 'reversal')->whereNotNull('original_entry_id')->count());
        $this->assertDatabaseCount('payment_entries', 5);
    }

    public function test_partial_payments_remain_supported_in_pending_accounts_and_only_the_full_total_marks_paid(): void
    {
        $order = $this->order();
        $account = PendingAccount::factory()->create(['order_id' => $order->id, 'customer_id' => $order->customer_id, 'amount_cents' => 1000]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $path = '/pending/'.$account->slug.'/settlements';
        $first = ['version' => 1, 'amount' => '6', 'submission_key' => (string) Str::uuid()];
        $this->actingAs($admin)->postJson($path, $first)->assertOk();
        $this->assertNull($order->fresh()->paid_at);
        $this->assertSame(600, (int) PaymentEntry::sum('amount_cents'));
        $this->assertSame('partially_paid', $account->fresh()->state);
        $this->postJson($path, $first)->assertOk();
        $this->assertDatabaseCount('payment_entries', 1);
        $orderBefore = $order->fresh()->getAttributes();
        $accountBefore = $account->fresh()->getAttributes();
        $auditCount = EconomicAudit::count();
        foreach (['0', '-1', '4.01'] as $amount) {
            $this->postJson($path, ['version' => 2, 'amount' => $amount, 'submission_key' => (string) Str::uuid()])->assertUnprocessable();
        }
        $this->postJson('/balance/'.$order->slug.'/payment', ['action' => 'receive', 'version' => 2, 'received_amount' => '4'])->assertConflict();
        $this->assertSame($orderBefore, $order->fresh()->getAttributes());
        $this->assertSame($accountBefore, $account->fresh()->getAttributes());
        $this->assertDatabaseCount('economic_audits', $auditCount);
        $this->assertDatabaseCount('payment_entries', 1);
        $this->assertDatabaseCount('pending_settlements', 1);
        $this->postJson($path, ['version' => 2, 'amount' => '4', 'submission_key' => (string) Str::uuid()])->assertOk();
        $this->assertSame(1000, (int) PaymentEntry::sum('amount_cents'));
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertSame('paid', $account->fresh()->state);
    }

    public function test_all_accounting_events_including_paid_refunds_stay_internal_and_never_send_mail(): void
    {
        Mail::fake();
        Event::fake([WorkspaceUpdated::class]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $colleague = User::factory()->create(['role' => UserRole::Rider]);
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $rider = User::factory()->create(['role' => UserRole::Rider]);
        $order = $this->order(['customer_id' => $customer->id, 'rider_id' => $rider->id]);
        $this->actingAs($admin);
        foreach (['receive', 'reverse', 'refund', 'restore'] as $index => $action) {
            $this->postJson(route('payments.store', $order), ['action' => $action, 'version' => $index + 1, ...($action === 'receive' ? ['received_amount' => '10'] : ['note' => 'Variazione verificata'])])->assertOk();
        }
        Mail::assertNothingOutgoing();
        $this->assertSame(0, $customer->notifications()->count());
        $this->assertSame(0, $rider->notifications()->count());
        $this->assertSame(0, $colleague->notifications()->count());
        $this->assertDatabaseCount('order_mail_deliveries', 0);
        Event::assertDispatchedTimes(WorkspaceUpdated::class, 4);
    }

    public function test_a_zero_price_records_one_zero_value_receipt_without_duplicates(): void
    {
        $order = $this->order(['shipping_type' => 'regional', 'price_cents' => 0, 'quoted_price_cents' => 0]);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->postJson('/balance/'.$order->slug.'/payment', ['action' => 'receive', 'version' => 1])->assertOk();
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertDatabaseHas('payment_entries', ['order_id' => $order->id, 'kind' => 'receipt', 'amount_cents' => 0, 'cash_amount_cents' => 0, 'ea_amount_cents' => 0]);
        $this->postJson('/balance/'.$order->slug.'/payment', ['action' => 'receive', 'version' => 2])->assertUnprocessable();
        $this->assertDatabaseCount('payment_entries', 1);
    }
}
