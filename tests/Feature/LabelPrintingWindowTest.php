<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LabelPrintingWindowTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['received', false])]
    #[TestWith(['rejected', false])]
    #[TestWith(['accepted', true])]
    #[TestWith(['rider_arriving', true])]
    #[TestWith(['picked_up', true])]
    #[TestWith(['in_transit', true])]
    #[TestWith(['out_for_delivery', true])]
    #[TestWith(['delivery_issue', false])]
    #[TestWith(['delivery_attempted', false])]
    #[TestWith(['rescheduled', false])]
    #[TestWith(['delivered', false])]
    #[TestWith(['cancelled', false])]
    public function test_customer_prints_labels_only_from_confirmation_until_delivery(string $status, bool $printable): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $order = Order::factory()->create(['customer_id' => $customer->id, 'status' => OrderStatus::from($status), 'pickup_date' => '2026-12-01']);
        $this->actingAs($customer, 'customer');

        $this->getJson('/api/v1/customer/orders/'.$order->slug)->assertOk()->assertJsonPath('data.can_print', $printable);
        $single = $this->getJson('/api/v1/customer/orders/labels?'.http_build_query(['ids' => [$order->slug]]));
        $printable ? $single->assertOk()->assertJsonCount(1, 'data') : $single->assertUnprocessable();
        $this->getJson('/api/v1/customer/orders/labels?scope=filtered&preview=1&day=2026-12-01')->assertOk()->assertJsonPath('count', $printable ? 1 : 0);
    }

    public function test_a_delivery_anomaly_blocks_customer_labels_even_after_the_shipment_resumes(): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $order = Order::factory()->create(['customer_id' => $customer->id, 'status' => OrderStatus::OutForDelivery, 'pickup_date' => '2026-12-01']);
        $order->events()->create(['status' => OrderStatus::Rescheduled, 'user_id' => User::factory()->create(['role' => UserRole::Admin])->id]);
        $this->actingAs($customer, 'customer');

        $this->getJson('/api/v1/customer/orders')->assertOk()->assertJsonPath('data.0.can_print', false);
        $this->getJson('/api/v1/customer/orders/labels?'.http_build_query(['ids' => [$order->slug]]))->assertUnprocessable();
        $this->getJson('/api/v1/customer/orders/labels?scope=filtered&preview=1&day=2026-12-01')->assertOk()->assertJsonPath('count', 0);
    }

    #[TestWith(['received', false])]
    #[TestWith(['rejected', false])]
    #[TestWith(['accepted', true])]
    #[TestWith(['delivery_issue', true])]
    #[TestWith(['delivered', true])]
    #[TestWith(['cancelled', true])]
    public function test_admin_prints_labels_from_acceptance_onwards_even_after_cancellation(string $status, bool $printable): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $order = Order::factory()->create(['status' => OrderStatus::from($status), 'rider_id' => $admin->id]);
        $this->actingAs($admin);

        $response = $this->get(route('labels.index', ['ids' => [$order->slug]]));
        $printable ? $response->assertOk()->assertSee($order->reference) : $response->assertUnprocessable();
        $page = $this->get(route('orders.show', $order))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-label-availability="data-label-availability" aria-disabled="'.($printable ? 'false' : 'true').'"/', $page);
        $this->assertSame(! $printable, str_contains($page, 'data-label-message="L’etichetta sarà disponibile dopo l’accettazione dell’ordine."'));
    }
}
