<?php

namespace Tests\Feature;

use App\GoodsPickupMode;
use App\Models\FinanceOperation;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\Support\AccountingPeriod;
use App\Support\GoodsLedger;
use App\Support\GoodsPositions;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Registro della merce: operazioni inviate nello stesso istante da processi distinti, solo su MySQL isolato. */
class GoodsLedgerConcurrencyTest extends TestCase
{
    private const string Worker = <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
config(['database.default' => 'race', 'database.connections.race' => $input['connection'], 'cache.default' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'null', 'mail.default' => 'array']);
Tests\TestCase::assertIsolatedDatabase();
$user = App\Models\User::findOrFail($input['user']);
echo "pronto\n";
while (! is_file($input['gate'])) { usleep(200); }
try {
    Illuminate\Support\Facades\DB::transaction(function () use ($user, $input) {
        App\Support\AccountingPeriod::lock();
        $ledger = app(App\Support\GoodsLedger::class);
        match ($input['action']) {
            'pay_store' => $ledger->payStore($user, App\Models\Order::lockForUpdate()->findOrFail($input['order']), 5000, null, $input['key']),
            'reimburse' => $ledger->reimburseRider($user, App\Models\User::findOrFail($input['rider']), 5000, 'cash', $input['key']),
            'pickup' => (function () use ($ledger, $user, $input) {
                $order = App\Models\Order::lockForUpdate()->findOrFail($input['order']);
                $ledger->recordPickup($user, $order, App\GoodsPickupMode::AdvanceCompany);
                $order->save();
            })(),
        };
    });
    echo 'esito:ok';
} catch (Throwable $exception) {
    echo 'esito:'.(new ReflectionClass($exception))->getShortName().':'.$exception->getMessage();
}
CODE;

    private User $admin;

    private User $rider;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Richiede MySQL isolato.');
        }
        // Processi distinti non vedono la transazione di RefreshDatabase: lo schema si ricrea, poi il prossimo test lo rifà.
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        RefreshDatabaseState::$migrated = false;
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->rider = User::factory()->create();
        $this->customer = User::factory()->create(['role' => UserRole::Customer]);
    }

    private function codOrder(array $attributes = []): Order
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id, 'rider_id' => $this->rider->id, 'pickup_rider_id' => $this->rider->id, 'logistics_version' => Order::LogisticsVersion, 'status' => OrderStatus::RiderArriving, 'price_cents' => 700, 'parcel_value_cents' => 5000]);
        $order->forceFill(['goods_payment' => 'cod', 'cod_amount_cents' => 5000, 'shipping_payer' => 'recipient', ...$attributes])->save();

        return $order->fresh();
    }

    private function inLedger(callable $callback): void
    {
        DB::transaction(function () use ($callback): void {
            AccountingPeriod::lock();
            $callback(app(GoodsLedger::class));
        });
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     * @return list<string>
     */
    private function race(array $jobs): array
    {
        $gate = tempnam(sys_get_temp_dir(), 'ea-goods-');
        unlink($gate);
        $connection = DB::connection()->getConfig();
        unset($connection['name']);
        $workers = array_map(function (array $job) use ($gate, $connection): Process {
            $worker = new Process([PHP_BINARY, '-r', self::Worker], base_path(), timeout: 60);
            $worker->setInput(json_encode([...$job, 'gate' => $gate, 'connection' => $connection], JSON_THROW_ON_ERROR));
            $worker->start();

            return $worker;
        }, $jobs);
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && collect($workers)->contains(fn (Process $worker): bool => $worker->isRunning() && ! str_contains($worker->getOutput(), 'pronto'))) {
            usleep(5000);
        }
        touch($gate);
        $results = array_map(function (Process $worker): string {
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

            return (string) str($worker->getOutput())->after('esito:');
        }, $workers);
        unlink($gate);
        foreach ($results as $result) {
            $this->assertDoesNotMatchRegularExpression('/QueryException|Deadlock|PDOException|Error:/', $result);
        }

        return $results;
    }

    public function test_two_simultaneous_store_payments_never_pay_the_same_debt_twice(): void
    {
        $order = $this->codOrder();
        $this->inLedger(function (GoodsLedger $ledger) use ($order): void {
            $ledger->recordPickup($this->admin, $order, GoodsPickupMode::Consignment);
            $order->forceFill(['status' => OrderStatus::Delivered, 'delivered_at' => now()])->save();
            $ledger->recordCollection($this->admin, $order, null);
        });
        $results = $this->race([
            ['action' => 'pay_store', 'user' => $this->admin->id, 'order' => $order->id, 'key' => (string) Str::uuid()],
            ['action' => 'pay_store', 'user' => $this->admin->id, 'order' => $order->id, 'key' => (string) Str::uuid()],
        ]);
        $this->assertSame(1, collect($results)->filter(fn (string $result): bool => $result === 'ok')->count(), implode(' | ', $results));
        $this->assertSame(1, FinanceOperation::where('kind', 'store_paid')->count());
        $this->assertSame(0, app(GoodsPositions::class)->forOrder($order->fresh())['store_due_cents']);
        $this->assertSame(['company' => 0, 'store' => 0], app(GoodsPositions::class)->office());
    }

    public function test_two_simultaneous_reimbursements_pay_the_rider_once(): void
    {
        $order = $this->codOrder();
        $this->inLedger(function (GoodsLedger $ledger) use ($order): void {
            $ledger->recordPickup($this->admin, $order, GoodsPickupMode::AdvancePersonal);
            $order->save();
        });
        $results = $this->race([
            ['action' => 'reimburse', 'user' => $this->admin->id, 'rider' => $this->rider->id, 'key' => (string) Str::uuid()],
            ['action' => 'reimburse', 'user' => $this->admin->id, 'rider' => $this->rider->id, 'key' => (string) Str::uuid()],
        ]);
        $this->assertSame(1, collect($results)->filter(fn (string $result): bool => $result === 'ok')->count(), implode(' | ', $results));
        $this->assertSame(0, app(GoodsPositions::class)->rider($this->rider->id)['owed']);
        $this->assertSame(1, FinanceOperation::where('kind', 'rider_reimbursed')->count());
    }

    public function test_two_advances_from_a_fund_that_covers_only_one_never_overdraw_it(): void
    {
        $first = $this->codOrder();
        $second = $this->codOrder();
        $this->inLedger(fn (GoodsLedger $ledger) => $ledger->assignFund($this->admin, $this->rider, 6000, (string) Str::uuid()));
        $results = $this->race([
            ['action' => 'pickup', 'user' => $this->rider->id, 'order' => $first->id],
            ['action' => 'pickup', 'user' => $this->rider->id, 'order' => $second->id],
        ]);
        $this->assertSame(1, collect($results)->filter(fn (string $result): bool => $result === 'ok')->count(), implode(' | ', $results));
        $this->assertSame(1000, app(GoodsPositions::class)->rider($this->rider->id)['company']);
        $this->assertSame(1, FinanceOperation::where('kind', 'advance_paid')->count());
    }
}
