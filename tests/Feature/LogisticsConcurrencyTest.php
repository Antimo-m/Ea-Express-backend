<?php

namespace Tests\Feature;

use App\Custody;
use App\Http\Controllers\MessageController;
use App\Models\LogisticsEvent;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\PaymentEntry;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Operazioni inviate nello stesso istante da processi distinti: solo su MySQL isolato (vedi TestCase). */
class LogisticsConcurrencyTest extends TestCase
{
    private const string Worker = <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
config(['database.default' => 'race', 'database.connections.race' => $input['connection'], 'cache.default' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'null', 'mail.default' => 'array']);
Tests\TestCase::assertIsolatedDatabase();
$user = App\Models\User::findOrFail($input['user']);
$order = isset($input['order']) ? App\Models\Order::findOrFail($input['order']) : null;
echo "pronto\n";
while (! is_file($input['gate'])) { usleep(200); }
try {
    $result = match ($input['action']) {
        'deposit' => app(App\Actions\MoveCustody::class)->deposit($user, $order, $input['version']) && 'ok',
        'collect' => app(App\Actions\MoveCustody::class)->collect($user, $order, $input['version']) && 'ok',
        'assign' => app(App\Actions\AssignOrderRider::class)->handle($user, $order, 'delivery', $input['rider'], $input['version'], $input['reason'] ?? null) && 'ok',
        'bulk' => app(App\Actions\AssignOrderRider::class)->warehouse($user, $input['versions'], $input['rider']) >= 0,
        'transition' => app(App\Actions\TransitionOrder::class)->handle($order, $user, ['status' => $input['status'], 'version' => $input['version'], 'note' => 'Prova concorrente']) ?? true,
        'delete' => app(App\Actions\CloseStaffAccount::class)->handle($user, App\Models\User::findOrFail($input['rider'])) ?? true,
        'message' => (function () use ($user, $order, $input) {
            auth()->guard('web')->setUser($user);
            $request = Illuminate\Http\Request::create('/messages/'.$order->slug, 'POST', ['body' => $input['body']]);
            $request->headers->set('Accept', 'application/json');
            $request->setUserResolver(fn () => $user);
            app()->instance('request', $request);

            return app(App\Http\Controllers\MessageController::class)->store($request, $order, app(App\Actions\NotifyOrderParticipants::class))->getStatusCode() === 201;
        })(),
    };
    echo 'esito:ok';
} catch (Throwable $exception) {
    echo 'esito:'.(new ReflectionClass($exception))->getShortName().':'.$exception->getMessage();
}
CODE;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Richiede MySQL isolato.');
        }
        // Processi distinti non vedono la transazione di RefreshDatabase: lo schema si ricrea, poi il prossimo test lo rifà.
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        RefreshDatabaseState::$migrated = false;
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     * @return list<string>
     */
    private function race(array $jobs): array
    {
        $gate = tempnam(sys_get_temp_dir(), 'ea-logistics-');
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
            $this->assertStringContainsString('esito:', $worker->getOutput());

            return (string) str($worker->getOutput())->after('esito:')->whenEmpty(fn () => str($worker->getErrorOutput()));
        }, $workers);
        unlink($gate);
        foreach ($results as $result) {
            $this->assertDoesNotMatchRegularExpression('/QueryException|Deadlock|PDOException|Error:/', $result);
        }

        return $results;
    }

    public function test_simultaneous_physical_steps_are_recorded_once(): void
    {
        $rider = User::factory()->create();
        $order = Order::factory()->pickedUpBy($rider, $rider)->create();
        $this->race(array_fill(0, 6, ['action' => 'deposit', 'user' => $rider->id, 'order' => $order->id, 'version' => 1]));
        $this->assertSame(['deposited'], LogisticsEvent::pluck('type')->map->value->all());

        $version = $order->fresh()->version;
        $this->race(array_fill(0, 6, ['action' => 'collect', 'user' => $rider->id, 'order' => $order->id, 'version' => $version]));
        $this->assertSame(1, LogisticsEvent::where('type', 'collected')->count());
        $this->assertSame(1, OrderEvent::where('status', OrderStatus::InTransit)->count());
        $this->assertSame([OrderStatus::InTransit, Custody::Rider], [$order->fresh()->status, $order->fresh()->custody]);
    }

    public function test_deposit_and_direct_departure_cannot_both_win(): void
    {
        for ($round = 0; $round < 5; $round++) {
            $rider = User::factory()->create();
            $order = Order::factory()->pickedUpBy($rider, $rider)->create();
            $results = $this->race([
                ['action' => 'deposit', 'user' => $rider->id, 'order' => $order->id, 'version' => 1],
                ['action' => 'transition', 'status' => 'in_transit', 'user' => $rider->id, 'order' => $order->id, 'version' => 1],
            ]);
            $order->refresh();
            $this->assertSame(1, count(array_keys($results, 'ok', true)), json_encode($results));
            $this->assertContains([$order->status, $order->custody], [[OrderStatus::PickedUp, Custody::Warehouse], [OrderStatus::InTransit, Custody::Rider]]);
        }
    }

    public function test_two_admin_windows_assigning_the_same_parcel_leave_one_winner(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $riders = User::factory()->count(4)->create();
        $order = Order::factory()->inWarehouse($riders[0])->create();
        $results = $this->race($riders->map(fn (User $rider) => ['action' => 'assign', 'user' => $admin->id, 'order' => $order->id, 'rider' => $rider->id, 'version' => 1])->all());
        $this->assertSame(1, count(array_keys($results, 'ok', true)), json_encode($results));
        $this->assertSame(1, LogisticsEvent::count());
        $this->assertSame(LogisticsEvent::sole()->rider_id, $order->fresh()->delivery_rider_id);
    }

    public function test_overlapping_bulk_assignments_never_apply_partially(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$first, $second, $pickup] = User::factory()->count(3)->create()->all();
        for ($round = 0; $round < 3; $round++) {
            $orders = Order::factory()->count(12)->inWarehouse($pickup)->create();
            $all = $orders->mapWithKeys(fn (Order $order) => [$order->slug => 1]);
            $results = $this->race([
                ['action' => 'bulk', 'user' => $admin->id, 'rider' => $first->id, 'versions' => $all->take(8)->all()],
                ['action' => 'bulk', 'user' => $admin->id, 'rider' => $second->id, 'versions' => $all->skip(4)->reverse()->all()],
            ]);
            $this->assertSame(1, count(array_keys($results, 'ok', true)), json_encode($results));
            $assigned = Order::whereKey($orders->modelKeys())->whereNotNull('delivery_rider_id')->get();
            $this->assertSame([8, 1], [$assigned->count(), $assigned->pluck('delivery_rider_id')->unique()->count()]);
        }
    }

    public function test_replacement_and_delivery_at_the_same_time_stay_consistent(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        for ($round = 0; $round < 5; $round++) {
            [$andrea, $angelo] = User::factory()->count(2)->create()->all();
            $order = Order::factory()->inTransitWith($andrea, $andrea)->create(['status' => OrderStatus::OutForDelivery, 'price_cents' => 0]);
            $results = $this->race([
                ['action' => 'transition', 'status' => 'delivered', 'user' => $andrea->id, 'order' => $order->id, 'version' => 1],
                ['action' => 'transition', 'status' => 'delivered', 'user' => $andrea->id, 'order' => $order->id, 'version' => 1],
                ['action' => 'assign', 'user' => $admin->id, 'order' => $order->id, 'rider' => $angelo->id, 'version' => 1, 'reason' => 'Guasto'],
            ]);
            $order->refresh();
            $this->assertSame(1, count(array_keys($results, 'ok', true)), json_encode($results));
            if ($order->status === OrderStatus::Delivered) {
                $this->assertSame([$andrea->id, 1], [$order->delivery_rider_id, PaymentEntry::where('order_id', $order->id)->count()]);
            } else {
                $this->assertSame([$angelo->id, null, $andrea->id, 0], [$order->delivery_rider_id, $order->rider_id, $order->custody_rider_id, PaymentEntry::where('order_id', $order->id)->count()]);
            }
        }
    }

    public function test_a_first_message_sent_while_the_parcel_is_delivered_never_reopens_the_closed_conversation(): void
    {
        for ($round = 0; $round < 5; $round++) {
            $rider = User::factory()->create();
            $order = Order::factory()->inTransitWith($rider, $rider)->create(['status' => OrderStatus::OutForDelivery, 'price_cents' => 0]);
            [$delivery, $message] = $this->race([
                ['action' => 'transition', 'status' => 'delivered', 'user' => $rider->id, 'order' => $order->id, 'version' => 1],
                ['action' => 'message', 'user' => $rider->id, 'order' => $order->id, 'body' => 'Sono sotto casa'],
            ]);
            $this->assertSame('ok', $delivery);
            $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
            // O il messaggio arriva prima della consegna, o viene rifiutato: mai una chat nuova su un ordine consegnato.
            $this->assertContains($message, ['ok', 'HttpException:'.MessageController::ClosedMessage], $message);
            $this->assertSame($message === 'ok' ? 1 : 0, $order->messages()->count());
        }
    }

    public function test_deleting_a_rider_while_collecting_or_assigning_leaves_no_task_on_the_closed_account(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        for ($round = 0; $round < 5; $round++) {
            [$pickup, $rider] = User::factory()->count(2)->create()->all();
            $order = Order::factory()->inWarehouse($pickup, $rider)->create();
            $free = Order::factory()->inWarehouse($pickup)->create();
            $this->race([
                ['action' => 'delete', 'user' => $admin->id, 'rider' => $rider->id],
                ['action' => 'collect', 'user' => $rider->id, 'order' => $order->id, 'version' => 1],
                ['action' => 'assign', 'user' => $admin->id, 'order' => $free->id, 'rider' => $rider->id, 'version' => 1],
            ]);
            $this->assertNotNull($rider->fresh()->closed_at);
            $this->assertSame(0, Order::where('delivery_rider_id', $rider->id)->orWhere('rider_id', $rider->id)->count());
            $order->refresh();
            $this->assertTrue($order->custody === Custody::Warehouse || $order->custody_rider_id === $rider->id, 'La custodia resta quella realmente registrata.');
        }
    }
}
