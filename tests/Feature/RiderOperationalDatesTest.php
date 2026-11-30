<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RiderOperationalDatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_today_counts_actual_deliveries_and_unfinished_backlog_without_future_or_closed_work(): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 12:00', 'Europe/Rome'));
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $rider = User::factory()->create();
        $orders = Order::factory()->count(2)->inTransitWith($rider, $rider)->create([
            'pickup_date' => '2026-11-25', 'status' => OrderStatus::Delivered, 'delivered_at' => now(),
        ]);
        foreach ($orders as $order) {
            $order->events()->create(['user_id' => $rider->id, 'rider_id' => $rider->id, 'status' => OrderStatus::Delivered]);
        }
        $backlog = Order::factory()->inWarehouse($rider, $rider)->create(['pickup_date' => '2026-11-25']);
        Order::factory()->acceptedBy($rider, $rider)->create(['pickup_date' => '2026-11-28']);
        Order::factory()->acceptedBy($rider)->create(['pickup_date' => '2026-11-25', 'status' => OrderStatus::Cancelled]);
        $other = User::factory()->create();
        Order::factory()->inWarehouse($other, $other)->create(['pickup_date' => '2026-11-25']);

        foreach ([$admin, $rider] as $viewer) {
            $path = $viewer->role === UserRole::Admin ? '/rider-operations/'.$rider->slug : '/my-operations';
            $this->actingAs($viewer)->get($path)->assertOk()
                ->assertViewHas('counts', fn (array $counts): bool => $counts['total'] === 3 && $counts['completed'] === 2 && $counts['progress'] === 67)
                ->assertViewHas('summary', fn (array $summary): bool => $summary['delivered'] === 2)
                ->assertViewHas('orders', fn ($page): bool => $page->total() === 3 && $page->contains('slug', $backlog->slug));
            $this->get($path.'?state=completed')->assertViewHas('orders', fn ($page): bool => $page->total() === 2)
                ->assertViewHas('counts', fn (array $counts): bool => $counts['total'] === 3);
            $this->get($path.'?from=2026-11-25&to=2026-11-25')->assertViewHas('counts', fn (array $counts): bool => $counts['completed'] === 0);
            $this->get($path.'?from=2026-11-25&to=2026-11-27')->assertViewHas('counts', fn (array $counts): bool => $counts['completed'] === 2);
        }
    }

    public function test_delivery_day_uses_rome_midnight_and_the_latest_real_delivery_event(): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 00:15', 'Europe/Rome'));
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$first, $last] = User::factory()->count(2)->create()->all();
        $order = Order::factory()->create(['rider_id' => $first->id, 'pickup_date' => '2026-11-25', 'status' => OrderStatus::Delivered]);
        $order->events()->create(['user_id' => $first->id, 'rider_id' => $first->id, 'status' => OrderStatus::Delivered])->forceFill(['created_at' => now()->subHour()])->save();
        $order->events()->create(['user_id' => $last->id, 'rider_id' => $last->id, 'status' => OrderStatus::Delivered]);

        $this->actingAs($admin)->get('/rider-operations/'.$last->slug)->assertOk()
            ->assertViewHas('counts', fn (array $counts): bool => $counts['completed'] === 1)
            ->assertViewHas('summary', fn (array $summary): bool => $summary['delivered'] === 1);
        $this->get('/rider-operations/'.$last->slug.'?date=2026-11-26')->assertViewHas('counts', fn (array $counts): bool => $counts['completed'] === 0);
        $this->get('/rider-operations/'.$first->slug)->assertViewHas('counts', fn (array $counts): bool => $counts['completed'] === 0);
    }

    public function test_overdue_pickups_remain_visible_until_completed_or_reassigned(): void
    {
        $this->travelTo(Carbon::parse('2026-11-27 12:00', 'Europe/Rome'));
        [$rider, $replacement] = User::factory()->count(2)->create()->all();
        $pickup = Order::factory()->acceptedBy($rider)->create(['pickup_date' => '2026-11-25']);

        $this->actingAs($rider)->get('/my-operations')->assertOk()
            ->assertViewHas('orders', fn ($page): bool => $page->contains('slug', $pickup->slug));
        $pickup->forceFill(['rider_id' => $replacement->id, 'pickup_rider_id' => $replacement->id])->save();
        $this->get('/my-operations')->assertViewHas('counts', fn (array $counts): bool => $counts['total'] === 0);
        $this->actingAs($replacement)->get('/my-operations')->assertViewHas('orders', fn ($page): bool => $page->contains('slug', $pickup->slug));
    }
}
