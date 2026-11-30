<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/** Il Rider incaricato del solo ritiro non riceve mai i dati del destinatario, da nessuna pagina o risposta. */
class LogisticsPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const array Secret = ['recipient_name' => 'Segreta Destinataria', 'recipient_phone' => '+393339998877', 'delivery_address' => 'Via Riservata', 'delivery_street_number' => '77bis', 'delivery_postal_code' => '81043', 'delivery_city' => 'Capua', 'delivery_province' => 'CE', 'delivery_window' => 'Dopo le 18 riservato', 'customer_notes' => 'Citofono Rossi riservato', 'notes' => 'Nota interna riservata'];

    private User $pickup;

    private User $delivery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutAccessPauses();
        $this->pickup = User::factory()->create(['name' => 'Rider Ritiro']);
        $this->delivery = User::factory()->create(['name' => 'Rider Spedizione']);
    }

    private function assertNoRecipientData(string $content): void
    {
        foreach ([...self::Secret, '3339998877'] as $secret) {
            if (in_array($secret, ['CE'], true)) {
                continue;
            }
            $this->assertStringNotContainsString($secret, $content);
        }
    }

    private function order(OrderStatus $status = OrderStatus::RiderArriving, ?User $delivery = null): Order
    {
        $order = Order::factory()->acceptedBy($this->pickup, $delivery)->create([...self::Secret, 'status' => $status, 'pickup_date' => now('Europe/Rome')->toDateString(), 'tracking_started_at' => now()]);
        $order->forceFill(['customer_notes' => self::Secret['customer_notes'], 'notes' => self::Secret['notes']])->save();
        $order->events()->create(['user_id' => $this->pickup->id, 'rider_id' => $this->pickup->id, 'status' => $status, 'note' => 'Nota interna riservata', 'public_note' => 'Citofono Rossi riservato']);

        return $order;
    }

    public function test_every_staff_page_hides_the_recipient_from_the_pickup_rider(): void
    {
        $order = $this->order();
        $this->actingAs($this->pickup);
        foreach ([
            route('orders.show', $order), route('orders.in-progress'), route('dashboard'), route('rider-operations.mine'), route('pickups.index'),
            route('pickups.account-orders', ['account' => $order->slug, 'date' => now('Europe/Rome')->toDateString(), 'kind' => 'manual']),
            route('messages.show', $order), route('messages.index'), route('notifications.index'), route('orders.in-progress', ['q' => $order->reference]),
        ] as $url) {
            $response = $this->get($url)->assertOk();
            $this->assertNoRecipientData($response->getContent());
        }
        $this->get(route('orders.show', $order))->assertSee('Destinazione')->assertSee('warehouse-badge', false)->assertSee($order->pickup_address)->assertDontSee('Stampa etichetta');
    }

    public function test_json_endpoints_and_documents_hide_the_recipient(): void
    {
        $order = $this->order();
        $this->actingAs($this->pickup);
        $agenda = $this->getJson(route('pickups.account-orders', ['account' => $order->slug, 'date' => now('Europe/Rome')->toDateString(), 'kind' => 'manual']))->assertOk();
        $this->assertNoRecipientData($agenda->getContent());
        $this->assertSame('Magazzino', $agenda->json('data.0.recipient_name'));
        $this->get(route('labels.index', ['ids' => [$order->slug]]))->assertNotFound();
        foreach ([['scope' => 'all'], ['scope' => 'pickup', 'date' => now('Europe/Rome')->toDateString(), 'account' => $order->slug, 'kind' => 'manual']] as $scope) {
            $this->assertNoRecipientData((string) $this->get(route('labels.index', $scope))->assertRedirect()->getContent());
        }
        $update = $this->patchJson(route('orders.update', $order), ['status' => 'picked_up', 'version' => 1])->assertOk();
        $this->assertNoRecipientData($update->getContent());
        $this->post(route('messages.share', $order), ['action' => 'renew'])->assertForbidden();
        $this->assertNull($order->fresh()->conversation_token);
        $this->assertNoRecipientData($this->getJson(route('notifications.history', $order))->assertOk()->getContent());
        $this->assertNoRecipientData($this->getJson(route('messages.show', $order))->assertOk()->getContent());
    }

    public function test_recipient_fields_cannot_be_discovered_through_search(): void
    {
        $order = $this->order();
        $this->actingAs($this->pickup);
        foreach ([['q' => 'Segreta'], ['zone' => 'Capua']] as $filter) {
            $this->get(route('orders.in-progress', $filter))->assertOk()->assertDontSee($order->reference);
        }
        $this->get(route('orders.in-progress', ['q' => $order->reference]))->assertOk()->assertSee($order->reference);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->get(route('orders.in-progress', ['q' => 'Segreta']))->assertOk()->assertSee($order->reference);
    }

    public function test_after_the_deposit_only_the_history_row_remains(): void
    {
        $order = $this->order(OrderStatus::RiderArriving, $this->delivery);
        $this->actingAs($this->pickup)->patchJson(route('orders.update', $order), ['status' => 'picked_up', 'version' => 1])->assertOk();
        $this->postJson(route('orders.deposit', $order), ['version' => 2])->assertOk();
        foreach ([route('orders.show', $order), route('messages.show', $order)] as $url) {
            $this->get($url)->assertNotFound();
        }
        $page = $this->get(route('rider-operations.mine'))->assertOk()->assertSee($order->reference)->assertSee('Pacco in magazzino');
        $this->assertNoRecipientData($page->getContent());
        $day = $this->get(route('pickups.account-orders', ['account' => $order->slug, 'date' => now('Europe/Rome')->toDateString(), 'kind' => 'manual']))->assertOk()->assertSee('Il tuo ritiro è concluso');
        $this->assertNoRecipientData($day->getContent());
    }

    public function test_delivery_rider_and_both_tasks_see_what_the_delivery_needs(): void
    {
        $both = Order::factory()->pickedUpBy($this->pickup, $this->pickup)->create(self::Secret);
        $this->actingAs($this->pickup)->get(route('orders.show', $both))->assertOk()->assertSee('Segreta Destinataria')->assertSee('Via Riservata');
        $stored = Order::factory()->inWarehouse($this->pickup, $this->delivery)->create(self::Secret);
        $this->actingAs($this->delivery)->get(route('orders.show', $stored))->assertOk()->assertSee('Segreta Destinataria');
        $this->get(route('labels.index', ['ids' => [$stored->slug]]))->assertOk()->assertSee('Via Riservata');
    }

    public function test_recipient_disappears_when_the_delivery_task_is_removed(): void
    {
        $order = Order::factory()->pickedUpBy($this->pickup, $this->pickup)->create(self::Secret);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->patchJson(route('orders.assignment', $order), ['role' => 'delivery', 'rider_id' => $this->delivery->slug, 'version' => 1])->assertOk();
        $this->assertNoRecipientData($this->actingAs($this->pickup)->get(route('orders.show', $order))->assertOk()->getContent());
    }

    public function test_a_masked_copy_can_never_be_saved(): void
    {
        $order = $this->order();
        $this->expectException(LogicException::class);
        $order->maskRecipient()->save();
    }

    public function test_legacy_orders_keep_the_recipient_visible_to_their_only_rider(): void
    {
        $order = Order::factory()->create([...self::Secret, 'rider_id' => $this->pickup->id, 'status' => OrderStatus::Accepted]);
        $this->actingAs($this->pickup)->get(route('orders.show', $order))->assertOk()->assertSee('Segreta Destinataria');
    }
}
