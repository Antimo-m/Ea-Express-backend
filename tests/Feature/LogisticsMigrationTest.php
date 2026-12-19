<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Le migrazioni del flusso logistico, e quelle successive sugli ordini, aggiungono soltanto: righe esistenti identiche prima,
 * dopo e dopo il ripristino.
 */
class LogisticsMigrationTest extends TestCase
{
    private const string FirstLogisticsMigration = '2026_11_24_235513_add_logistics_flow_to_orders_table.php';

    private const array Added = ['logistics_version', 'pickup_rider_id', 'delivery_rider_id', 'custody', 'custody_rider_id', 'picked_up_at', 'warehoused_at', 'dispatched_at',
        'goods_payment', 'cod_amount_cents', 'cod_confirmed_at', 'cod_confirmed_by', 'shipping_payer', 'goods_pickup_mode'];

    /** Passi di rollback dalla prima migrazione logistica in poi: le migrazioni aggiunte dopo non cambiano il punto di partenza. */
    private function steps(): int
    {
        return count(array_filter(scandir(database_path('migrations')), fn (string $file): bool => str_ends_with($file, '.php') && $file >= self::FirstLogisticsMigration));
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Verifica lo schema reale: richiede MySQL isolato.');
        }
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        RefreshDatabaseState::$migrated = false;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        $rows = [];
        foreach (['orders', 'order_events', 'payment_entries', 'users', 'shipping_rates', 'economic_audits'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => array_diff_key((array) $row, array_flip(self::Added)))->all();
        }

        return $rows;
    }

    public function test_existing_rows_are_untouched_by_migration_and_rollback(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $rider = User::factory()->create();
        foreach (OrderStatus::cases() as $status) {
            $order = Order::factory()->create(['status' => $status, 'rider_id' => $status === OrderStatus::Received ? null : $rider->id, 'price_cents' => 500]);
            $order->events()->create(['user_id' => $admin->id, 'rider_id' => $rider->id, 'status' => $status]);
            if ($status === OrderStatus::Delivered) {
                $entry = new PaymentEntry;
                $entry->forceFill(['order_id' => $order->id, 'user_id' => $admin->id, 'kind' => 'receipt', 'amount_cents' => 500, 'method' => 'cash', 'note' => 'Incasso storico'])->save();
            }
        }
        $this->artisan('migrate:rollback', ['--step' => $this->steps(), '--force' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('logistics_events'));
        $this->assertFalse(Schema::hasColumn('orders', 'custody'));
        $this->assertFalse(Schema::hasColumn('orders', 'goods_payment'));
        $before = $this->rows();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertSame($before, $this->rows());
        foreach (self::Added as $column) {
            $this->assertSame(0, DB::table('orders')->whereNotNull($column)->count(), $column);
        }
        $this->assertSame([0, 0], [DB::table('logistics_events')->count(), DB::table('order_returns')->count()]);

        $this->artisan('migrate:rollback', ['--step' => $this->steps(), '--force' => true])->assertSuccessful();
        $this->assertSame($before, $this->rows());
    }

    public function test_the_goods_payment_rollback_stops_when_orders_already_use_it(): void
    {
        $order = Order::factory()->create();
        DB::table('orders')->where('id', $order->id)->update(['goods_payment' => 'cod', 'cod_amount_cents' => 10000, 'shipping_payer' => 'store']);
        // Il registro della merce, vuoto, si rimuove; la migrazione del pagamento della merce invece si ferma.
        $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('finance_operations'));
        $this->expectExceptionMessage('rollback non consentito');
        try {
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true]);
        } finally {
            $this->assertTrue(Schema::hasColumn('orders', 'cod_amount_cents'));
            $this->assertSame(10000, (int) DB::table('orders')->where('id', $order->id)->value('cod_amount_cents'));
        }
    }

    public function test_the_goods_ledger_rollback_stops_when_money_was_recorded(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        DB::table('finance_operations')->insert(['slug' => (string) Str::uuid(), 'kind' => 'fund_assigned', 'amount_cents' => 100, 'registered_by' => $admin->id, 'operation_key' => 'prova', 'effective_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $this->expectExceptionMessage('rollback non consentito');
        try {
            $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true]);
        } finally {
            $this->assertTrue(Schema::hasTable('finance_operations'));
            $this->assertSame(1, DB::table('finance_operations')->count());
        }
    }
}
