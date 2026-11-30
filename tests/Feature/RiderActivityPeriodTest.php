<?php

namespace Tests\Feature;

use App\Actions\RecordLogisticsEvent;
use App\Custody;
use App\LogisticsEventType;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RiderActivityPeriodTest extends TestCase
{
    use RefreshDatabase;

    public static function periods(): array
    {
        return [
            'oggi' => ['2026-11-27 12:00', ['period' => 'today'], '2026-11-27', '2026-11-27'],
            'sette giorni inclusivi' => ['2026-11-27 12:00', ['period' => 'last7'], '2026-11-21', '2026-11-27'],
            'mese fino a oggi' => ['2026-11-27 12:00', ['period' => 'month'], '2026-11-01', '2026-11-27'],
            'anno fino a oggi' => ['2026-11-27 12:00', ['period' => 'year'], '2026-01-01', '2026-11-27'],
            'sette giorni tra anni' => ['2027-01-02 00:15', ['period' => 'last7'], '2026-12-27', '2027-01-02'],
            'mese bisestile' => ['2024-02-29 12:00', ['period' => 'month'], '2024-02-01', '2024-02-29'],
            'sette giorni tra mesi bisestili' => ['2024-03-01 12:00', ['period' => 'last7'], '2024-02-24', '2024-03-01'],
            'inizio anno' => ['2027-01-01 00:15', ['period' => 'year'], '2027-01-01', '2027-01-01'],
            'personalizzato ora legale' => ['2026-11-27 12:00', ['period' => 'custom', 'from' => '2026-03-29', 'to' => '2026-03-29'], '2026-03-29', '2026-03-29'],
            'personalizzato ora solare' => ['2026-11-27 12:00', ['period' => 'custom', 'from' => '2026-10-25', 'to' => '2026-10-25'], '2026-10-25', '2026-10-25'],
            'personalizzato tra anni' => ['2026-11-27 12:00', ['period' => 'custom', 'from' => '2025-12-31', 'to' => '2026-01-02'], '2025-12-31', '2026-01-02'],
        ];
    }

    #[DataProvider('periods')]
    public function test_displayed_period_matches_deliveries_tariffs_history_and_chart(string $now, array $parameters, string $from, string $to): void
    {
        $this->travelTo(Carbon::parse($now, 'Europe/Rome'));
        $rider = User::factory()->create();
        $other = User::factory()->create();
        $start = Carbon::parse($from, 'Europe/Rome')->startOfDay();
        $end = Carbon::parse($to, 'Europe/Rome')->endOfDay()->startOfSecond();
        $this->delivery($rider, $start->copy()->subSecond(), 10000);
        $this->delivery($rider, $start, 500);
        $this->delivery($rider, $end, 700);
        $this->delivery($rider, $end->copy()->addSecond(), 20000);
        $this->delivery($other, $start, 40000);
        $deposit = Order::factory()->inWarehouse($rider, $other)->create(['pickup_date' => $from]);
        $this->movement($deposit, $rider, LogisticsEventType::Deposited, $start);
        $outside = Order::factory()->inWarehouse($rider, $other)->create(['pickup_date' => $from]);
        $this->movement($outside, $rider, LogisticsEventType::Deposited, $end->copy()->addSecond());
        $this->travelTo(Carbon::parse($now, 'Europe/Rome'));

        $response = $this->actingAs($rider)->get(route('rider-operations.mine', $parameters))->assertOk();
        $response->assertSee('data-from="'.$from.'" data-to="'.$to.'"', false)
            ->assertSee('name="from" value="'.$from.'"', false)->assertSee('name="to" value="'.$to.'"', false)
            ->assertViewHas('period', fn ($period): bool => $period->start->format('Y-m-d H:i:s P') === $from.' 00:00:00 '.$start->format('P') && $period->end->format('Y-m-d H:i:s P') === $to.' 23:59:59 '.$end->format('P'))
            ->assertViewHas('counts', fn (array $counts): bool => $counts['completed'] === 2)
            ->assertViewHas('summary', fn (array $summary): bool => $summary['delivered'] === 2 && $summary['delivered_tariff_cents'] === 1200 && $summary['deposited'] === 1 && array_sum(array_column($summary['buckets'], 'tariff_cents')) === 1200 && array_sum(array_column($summary['buckets'], 'deliveries')) === 2)
            ->assertViewHas('activityProgress', fn (array $counts): bool => $counts['completed'] === 3 && $counts['handoffs'] === 1 && $counts['progress'] === 100)
            ->assertViewHas('history', fn ($history): bool => $history->total() === 3);
        $response->assertSee($response->viewData('selection')['label']);
        $this->assertStringContainsString($from === $to && $parameters['period'] !== 'year' ? $start->copy()->locale('it')->translatedFormat('j F Y') : $start->format('d/m/Y'), $response->viewData('selection')['label']);
        $this->assertStringContainsString($from === $to && $parameters['period'] !== 'year' ? $end->copy()->locale('it')->translatedFormat('j F Y') : $end->format('d/m/Y'), $response->viewData('selection')['label']);
    }

    public function test_deposit_completes_the_pickup_without_completing_the_delivery_or_changing_accounting(): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 12:00', 'Europe/Rome'));
        [$rider, $delivery] = User::factory()->count(2)->create()->all();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->delivery($rider, now()->copy(), 500);
        $this->delivery($rider, now()->copy(), 700);
        Order::factory()->count(5)->acceptedBy($rider)->create(['pickup_date' => '2026-11-25']);
        $parcel = Order::factory()->pickedUpBy($rider, $delivery)->create(['pickup_date' => '2026-11-25']);
        $this->actingAs($rider)->postJson(route('orders.deposit', $parcel), ['version' => $parcel->version])->assertSuccessful();
        $this->assertDatabaseHas('logistics_events', ['order_id' => $parcel->id, 'type' => 'deposited', 'rider_id' => $rider->id]);

        foreach ([$rider, $admin] as $viewer) {
            $url = $viewer->role === UserRole::Admin ? route('rider-operations.show', $rider) : route('rider-operations.mine');
            $this->actingAs($viewer)->get($url)->assertOk()->assertSee('Avanzamento delle attività assegnate')
                ->assertViewHas('activityProgress', fn (array $counts): bool => $counts['completed'] === 3 && $counts['valid'] === 8 && $counts['progress'] === 38)
                ->assertViewHas('summary', fn (array $summary): bool => $summary['delivered'] === 2 && $summary['deposited'] === 1 && $summary['delivered_tariff_cents'] === 1200)
                ->assertViewHas('balance', fn (array $balance): bool => $balance['income'] === 0);
        }
        $this->actingAs($delivery)->get(route('rider-operations.mine'))->assertViewHas('activityProgress', fn (array $counts): bool => $counts['completed'] === 0 && $counts['valid'] === 1);
        $this->actingAs($rider)->get(route('rider-operations.mine', ['date' => '2026-11-25']))->assertViewHas('activityProgress', fn (array $counts): bool => $counts['handoffs'] === 0);
        $this->assertDatabaseCount('payment_entries', 0);
    }

    public function test_handoffs_belong_to_the_outgoing_rider_and_only_the_first_completion_counts(): void
    {
        $this->travelTo(Carbon::parse('2026-11-26 12:00', 'Europe/Rome'));
        [$pickup, $delivery] = User::factory()->count(2)->create()->all();
        $parcel = Order::factory()->pickedUpBy($pickup, $delivery)->create(['pickup_date' => '2026-11-25', 'rider_id' => null]);
        $this->actingAs($delivery)->postJson(route('orders.collect', $parcel), ['version' => $parcel->version])->assertSuccessful();
        $this->actingAs($pickup)->get(route('rider-operations.mine'))->assertViewHas('activityProgress', fn (array $counts): bool => $counts['completed'] === 1 && $counts['valid'] === 1);
        $this->actingAs($delivery)->get(route('rider-operations.mine'))->assertViewHas('activityProgress', fn (array $counts): bool => $counts['completed'] === 0 && $counts['valid'] === 1);

        $this->actingAs($pickup)->get(route('rider-operations.mine', ['history' => 'deposits']))->assertViewHas('history', fn ($history): bool => $history->total() === 1);
        $this->get(route('rider-operations.mine', ['history' => 'collections']))->assertViewHas('history', fn ($history): bool => $history->total() === 0);
        $this->actingAs($delivery)->get(route('rider-operations.mine', ['history' => 'deposits']))->assertViewHas('history', fn ($history): bool => $history->total() === 0);

        $this->travelTo(Carbon::parse('2026-11-27 12:00', 'Europe/Rome'));
        $this->movement($parcel, $pickup, LogisticsEventType::Deposited, now()->copy());
        $this->actingAs($pickup)->get(route('rider-operations.mine'))->assertViewHas('activityProgress', fn (array $counts): bool => $counts['completed'] === 0);
        $this->get(route('rider-operations.mine', ['period' => 'last7']))->assertViewHas('activityProgress', fn (array $counts): bool => $counts['completed'] === 1);
        $this->get(route('rider-operations.show', $delivery))->assertForbidden();
    }

    public function test_same_rider_deposit_and_final_delivery_are_two_phases_but_direct_delivery_is_one(): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 12:00', 'Europe/Rome'));
        $rider = User::factory()->create();
        $withDeposit = $this->delivery($rider, now()->copy(), 500);
        $this->movement($withDeposit, $rider, LogisticsEventType::Deposited, now()->copy()->subHour());
        $this->delivery($rider, now()->copy(), 700);
        $returned = Order::factory()->inWarehouse($rider)->create(['pickup_date' => '2026-11-25']);
        $this->movement($returned, $rider, LogisticsEventType::ReturnedToWarehouse, now()->copy());

        $this->actingAs($rider)->get(route('rider-operations.mine'))->assertViewHas('activityProgress', fn (array $counts): bool => $counts['deliveries'] === 2 && $counts['handoffs'] === 1 && $counts['valid'] === 3 && $counts['completed'] === 3)
            ->assertViewHas('summary', fn (array $summary): bool => $summary['delivered_tariff_cents'] === 1200);
    }

    public function test_legacy_delivery_without_event_uses_its_actual_timestamp_in_statistics_and_chart(): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 00:15', 'Europe/Rome'));
        $rider = User::factory()->create();
        Order::factory()->create(['rider_id' => $rider->id, 'pickup_date' => '2026-11-25', 'status' => OrderStatus::Delivered, 'delivered_at' => now()->utc(), 'price_cents' => 700]);
        $this->actingAs($rider)->get(route('rider-operations.mine'))->assertViewHas('summary', fn (array $summary): bool => $summary['delivered'] === 1 && $summary['delivered_tariff_cents'] === 700 && $summary['buckets'][0]['deliveries'] === 1);
    }

    private function delivery(User $rider, Carbon $at, int $price): Order
    {
        $order = Order::factory()->create(['rider_id' => $rider->id, 'pickup_date' => '2024-01-01', 'status' => OrderStatus::Delivered, 'delivered_at' => $at->copy()->utc(), 'price_cents' => $price]);
        $order->events()->create(['rider_id' => $rider->id, 'user_id' => $rider->id, 'status' => OrderStatus::Delivered])->forceFill(['created_at' => $at->copy()->utc()])->save();

        return $order;
    }

    private function movement(Order $order, User $rider, LogisticsEventType $type, Carbon $at): void
    {
        $now = now()->copy();
        $this->travelTo($at->copy()->utc());
        app(RecordLogisticsEvent::class)->handle($order, $rider, $type, ['status_before' => OrderStatus::PickedUp->value, 'custody_before' => Custody::Rider->value, 'custody_rider_before_id' => $rider->id], $rider->id);
        $this->travelTo($now);
    }
}
