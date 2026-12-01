<?php

namespace Tests\Feature;

use App\Custody;
use App\LogisticsEventType;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdoptLogisticsFlowTest extends TestCase
{
    use RefreshDatabase;

    private function legacyInTransit(User $rider): Order
    {
        $order = Order::factory()->create(['status' => OrderStatus::InTransit, 'rider_id' => $rider->id, 'recipient_name' => 'Destinatario Riservato', 'price_cents' => 700, 'tracking_started_at' => now(), 'version' => 4]);
        $this->travel(-2)->hours();
        $order->events()->create(['status' => OrderStatus::PickedUp, 'user_id' => $rider->id, 'rider_id' => $rider->id]);
        $this->travelBack();
        $order->events()->create(['status' => OrderStatus::InTransit, 'user_id' => $rider->id, 'rider_id' => $rider->id]);

        return $order;
    }

    public function test_simulation_shows_the_plan_without_changing_the_order(): void
    {
        $rider = User::factory()->create(['role' => UserRole::Rider, 'name' => 'Rider Ritiro']);
        $order = $this->legacyInTransit($rider);

        $this->artisan('app:adopt-logistics-flow', ['reference' => $order->reference])
            ->expectsOutputToContain('Rider Ritiro')->expectsOutputToContain('Simulazione')->assertSuccessful();

        $this->assertNull($order->fresh()->logistics_version);
        $this->assertSame(4, $order->fresh()->version);
    }

    public function test_apply_makes_the_rider_the_pickup_rider_with_the_parcel_and_leaves_delivery_to_the_admin(): void
    {
        $rider = User::factory()->create(['role' => UserRole::Rider]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $order = $this->legacyInTransit($rider);
        $pickedUpAt = $order->events()->where('status', OrderStatus::PickedUp)->value('created_at');

        $this->artisan('app:adopt-logistics-flow', ['reference' => $order->reference, '--apply' => true])
            ->expectsConfirmation('Convertire l’ordine '.$order->reference.' al nuovo flusso?', 'yes')->assertSuccessful();

        $order->refresh();
        $this->assertTrue($order->usesLogistics());
        $this->assertSame(OrderStatus::InTransit, $order->status);
        $this->assertSame(700, $order->price_cents);
        $this->assertSame([$rider->id, null, $rider->id, $rider->id], [$order->pickup_rider_id, $order->delivery_rider_id, $order->rider_id, $order->custody_rider_id]);
        $this->assertSame(Custody::Rider, $order->custody);
        $this->assertSame((string) $pickedUpAt, $order->picked_up_at->toDateTimeString());
        $this->assertNull($order->dispatched_at);
        $this->assertSame(5, $order->version);
        $this->assertSame(2, $order->events()->count());
        $this->assertDatabaseHas('logistics_events', ['order_id' => $order->id, 'type' => LogisticsEventType::PickupAssigned->value, 'actor_id' => null, 'rider_id' => $rider->id]);

        $this->actingAs($admin)->get(route('orders.show', $order))->assertOk()->assertSee('Destinatario Riservato');
        $this->actingAs($rider)->get(route('orders.show', $order))->assertOk()->assertSee('Porta il pacco in magazzino')->assertDontSee('Destinatario Riservato');
        $this->postJson(route('orders.deposit', $order), ['version' => 5])->assertOk();
        $this->assertSame(Custody::Warehouse, $order->fresh()->custody);
    }

    public function test_declining_the_confirmation_changes_nothing(): void
    {
        $order = $this->legacyInTransit(User::factory()->create(['role' => UserRole::Rider]));

        $this->artisan('app:adopt-logistics-flow', ['reference' => $order->reference, '--apply' => true])
            ->expectsConfirmation('Convertire l’ordine '.$order->reference.' al nuovo flusso?', 'no')->assertFailed();

        $this->assertNull($order->fresh()->logistics_version);
    }

    public function test_orders_out_for_delivery_or_already_converted_are_refused(): void
    {
        $rider = User::factory()->create(['role' => UserRole::Rider]);
        $delivering = Order::factory()->create(['status' => OrderStatus::OutForDelivery, 'rider_id' => $rider->id]);
        $converted = Order::factory()->acceptedBy($rider)->create();

        $this->artisan('app:adopt-logistics-flow', ['reference' => $delivering->reference, '--apply' => true])->assertFailed();
        $this->artisan('app:adopt-logistics-flow', ['reference' => $converted->reference, '--apply' => true])->expectsOutputToContain('già il nuovo flusso')->assertFailed();
        $this->artisan('app:adopt-logistics-flow', ['reference' => 'EA-INESISTENTE'])->expectsOutputToContain('non trovato')->assertFailed();
        $this->assertNull($delivering->fresh()->logistics_version);
    }
}
