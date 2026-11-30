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
use Tests\TestCase;

/** Le migrazioni del flusso logistico aggiungono soltanto: righe esistenti identiche prima, dopo e dopo il ripristino. */
class LogisticsMigrationTest extends TestCase
{
    private const int Steps = 3;

    private const array Added = ['logistics_version', 'pickup_rider_id', 'delivery_rider_id', 'custody', 'custody_rider_id', 'picked_up_at', 'warehoused_at', 'dispatched_at'];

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
        $this->artisan('migrate:rollback', ['--step' => self::Steps, '--force' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('logistics_events'));
        $this->assertFalse(Schema::hasColumn('orders', 'custody'));
        $before = $this->rows();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertSame($before, $this->rows());
        foreach (self::Added as $column) {
            $this->assertSame(0, DB::table('orders')->whereNotNull($column)->count(), $column);
        }
        $this->assertSame([0, 0], [DB::table('logistics_events')->count(), DB::table('order_returns')->count()]);

        $this->artisan('migrate:rollback', ['--step' => self::Steps, '--force' => true])->assertSuccessful();
        $this->assertSame($before, $this->rows());
    }
}
