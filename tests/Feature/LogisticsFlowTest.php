<?php

namespace Tests\Feature;

use App\Custody;
use App\LogisticsEventType;
use App\Models\LogisticsEvent;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderReturn;
use App\Models\PaymentEntry;
use App\Models\RecipientIncident;
use App\Models\ShippingRate;
use App\Models\User;
use App\OrderReturnState;
use App\OrderStatus;
use App\Support\LogisticsProgress;
use App\Support\ReportingPeriod;
use App\Support\RiderActivity;
use App\Support\RiderOperations;
use App\Support\RiderTasks;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LogisticsFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $andrea;

    private User $angelo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutAccessPauses();
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Admin Prova']);
        $this->andrea = User::factory()->create(['name' => 'Andrea Prova']);
        $this->angelo = User::factory()->create(['name' => 'Angelo Prova']);
    }

    private function advance(User $actor, Order $order, string $status, array $data = [])
    {
        return $this->actingAs($actor)->patchJson(route('orders.update', $order), ['status' => $status, 'version' => $order->fresh()->version, ...$data]);
    }

    private function deposit(User $actor, Order $order, array $data = [])
    {
        return $this->actingAs($actor)->postJson(route('orders.deposit', $order), ['version' => $order->fresh()->version, ...$data]);
    }

    private function collect(User $actor, Order $order)
    {
        return $this->actingAs($actor)->postJson(route('orders.collect', $order), ['version' => $order->fresh()->version]);
    }

    private function assign(Order $order, string $role, ?User $rider, ?string $reason = null)
    {
        return $this->actingAs($this->admin)->patchJson(route('orders.assignment', $order), array_filter(['role' => $role, 'rider_id' => $rider?->slug, 'version' => $order->fresh()->version, 'reason' => $reason]));
    }

    /** @return list<string> */
    private function history(Order $order): array
    {
        return LogisticsEvent::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($event) => $event->type->value)->all();
    }

    private function payload(): array
    {
        return ['parcel_value' => '50', 'payment_method' => 'cash', 'recipient_name' => 'Cliente test', 'recipient_phone' => '+393331234567', 'pickup_address' => 'Via Roma', 'pickup_city' => 'Napoli', 'pickup_street_number' => '10', 'pickup_postal_code' => '80100', 'delivery_address' => 'Via Milano', 'delivery_city' => 'Caserta', 'delivery_street_number' => '20', 'delivery_postal_code' => '81100', 'delivery_province' => 'Caserta', 'delivery_region' => 'Campania', 'pickup_date' => now()->addDay()->toDateString(), 'pickup_from' => '09:00', 'pickup_to' => '12:00', 'parcel_count' => 1, 'category' => 'other', 'urgency' => 'standard', 'package_type' => 'fragile', 'sender_type' => 'online_shop'];
    }

    public function test_only_orders_created_after_activation_use_the_new_flow(): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer, 'sender_type' => 'online_shop']);
        ShippingRate::factory()->create(['city' => 'Caserta', 'city_key' => 'caserta']);
        $create = fn () => $this->actingAs($customer, 'customer')->postJson('/api/v1/customer/orders', $this->checkoutData($this->payload()))->assertCreated()->json('data.slug');

        $before = Order::where('slug', $create())->sole();
        config(['logistics.split_flow' => true]);
        $after = Order::where('slug', $create())->sole();

        $this->assertNull($before->logistics_version);
        $this->assertNull($before->custody);
        $this->assertSame(Order::LogisticsVersion, $after->logistics_version);
        $this->assertSame(Custody::Sender, $after->custody);
        // Il flusso precedente accetta ancora con un solo Rider, anche a funzionalità attiva.
        $this->advance($this->admin, $before, 'accepted', ['rider_id' => $this->andrea->slug])->assertOk();
        $this->assertSame($this->andrea->id, $before->fresh()->rider_id);
        $this->assertNull($before->fresh()->pickup_rider_id);
        $this->assertDatabaseCount('logistics_events', 0);
        $this->advance($this->admin, $after, 'accepted', ['rider_id' => $this->andrea->slug])->assertUnprocessable()->assertJsonValidationErrors('pickup_rider_id');
    }

    /** @return array<string, array{?string, ?string, bool}> */
    public static function acceptances(): array
    {
        return [
            'solo ritiro' => ['andrea', null, true], 'due rider' => ['andrea', 'angelo', true], 'stesso rider' => ['andrea', 'andrea', true],
            'admin in spedizione' => ['andrea', 'admin', true], 'admin in ritiro' => ['admin', 'angelo', true], 'admin per entrambi' => ['admin', 'admin', true],
            'senza ritiro' => [null, 'angelo', false], 'nessuno' => [null, null, false],
        ];
    }

    #[DataProvider('acceptances')]
    public function test_acceptance_requires_only_the_pickup_rider(?string $pickup, ?string $delivery, bool $accepted): void
    {
        $order = Order::factory()->logistics()->create();
        $response = $this->advance($this->admin, $order, 'accepted', array_filter(['pickup_rider_id' => $pickup ? $this->{$pickup}->slug : null, 'delivery_rider_id' => $delivery ? $this->{$delivery}->slug : null]));

        if (! $accepted) {
            $response->assertUnprocessable()->assertJsonValidationErrors('pickup_rider_id');
            $this->assertSame(OrderStatus::Received, $order->fresh()->status);

            return;
        }
        $response->assertOk();
        $order->refresh();
        $this->assertSame([OrderStatus::Accepted, $this->{$pickup}->id, $delivery ? $this->{$delivery}->id : null, $this->{$pickup}->id, Custody::Sender], [$order->status, $order->pickup_rider_id, $order->delivery_rider_id, $order->rider_id, $order->custody]);
        $this->assertSame($delivery ? ['pickup_assigned', 'delivery_assigned'] : ['pickup_assigned'], $this->history($order));
        $this->assertSame(500, $order->price_cents);
    }

    public function test_same_rider_shortcut_assigns_both_tasks_on_the_server(): void
    {
        $order = Order::factory()->logistics()->create();
        $this->advance($this->admin, $order, 'accepted', ['pickup_rider_id' => $this->andrea->slug, 'same_rider' => '1', 'delivery_rider_id' => $this->angelo->slug])->assertOk();

        $this->assertSame([$this->andrea->id, $this->andrea->id], [$order->fresh()->pickup_rider_id, $order->fresh()->delivery_rider_id]);
    }

    public function test_inactive_or_customer_accounts_cannot_be_assigned(): void
    {
        $inactive = User::factory()->create(['is_active' => false]);
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $order = Order::factory()->logistics()->create();
        foreach ([$inactive, $customer] as $account) {
            $this->advance($this->admin, $order, 'accepted', ['pickup_rider_id' => $account->slug])->assertUnprocessable();
            $this->advance($this->admin, $order, 'accepted', ['pickup_rider_id' => $this->andrea->slug, 'delivery_rider_id' => $account->slug])->assertUnprocessable();
        }
        $this->assertSame(OrderStatus::Received, $order->fresh()->status);
    }

    public function test_two_riders_complete_one_order_through_the_warehouse_over_several_days(): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $order = Order::factory()->logistics()->create(['customer_id' => $customer->id, 'pickup_date' => now()->toDateString()]);
        $this->advance($this->admin, $order, 'accepted', ['pickup_rider_id' => $this->andrea->slug])->assertOk();
        $this->advance($this->andrea, $order, 'rider_arriving')->assertOk();
        $this->advance($this->andrea, $order, 'picked_up')->assertOk();
        $this->assertSame([Custody::Rider, $this->andrea->id], [$order->fresh()->custody, $order->fresh()->custody_rider_id]);
        $notifications = $customer->notifications()->count();

        $this->deposit($this->andrea, $order)->assertOk()->assertJsonPath('redirect', route('rider-operations.mine'));
        $order->refresh();
        $this->assertSame([OrderStatus::PickedUp, Custody::Warehouse, null, null], [$order->status, $order->custody, $order->custody_rider_id, $order->rider_id]);
        $this->assertNotNull($order->warehoused_at);
        $this->assertSame($notifications, $customer->notifications()->count(), 'Il deposito non avvisa il cliente.');
        $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertNotFound();

        $this->travel(3)->days();
        $this->assertTrue(Order::query()->inWarehouse()->whereKey($order->id)->exists());
        $this->assign($order, 'delivery', $this->angelo)->assertOk();
        $this->assertSame(Custody::Warehouse, $order->fresh()->custody, 'Assegnare non sposta il pacco.');
        $this->assertSame($notifications, $customer->notifications()->count());
        $this->advance($this->angelo, $order, 'in_transit')->assertForbidden();

        $this->collect($this->angelo, $order)->assertOk();
        $order->refresh();
        $this->assertSame([OrderStatus::InTransit, Custody::Rider, $this->angelo->id, $this->angelo->id], [$order->status, $order->custody, $order->custody_rider_id, $order->rider_id]);
        $this->assertFalse(Order::query()->inWarehouse()->whereKey($order->id)->exists());
        $this->assertSame($notifications + 1, $customer->notifications()->count(), 'Un solo avviso: In transito.');
        $this->advance($this->angelo, $order, 'out_for_delivery')->assertOk();
        $this->advance($this->angelo, $order, 'delivered')->assertOk();

        $order->refresh();
        $this->assertSame([OrderStatus::Delivered, Custody::Recipient, null, $this->andrea->id, $this->angelo->id], [$order->status, $order->custody, $order->custody_rider_id, $order->pickup_rider_id, $order->delivery_rider_id]);
        $this->assertSame(['pickup_assigned', 'picked_up', 'deposited', 'delivery_assigned', 'collected', 'delivered'], $this->history($order));
        $this->assertSame(['accepted', 'rider_arriving', 'picked_up', 'in_transit', 'out_for_delivery', 'delivered'], OrderEvent::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($event) => $event->status->value)->all());
        $public = $this->actingAs($customer, 'customer')->getJson('/api/v1/customer/orders/'.$order->slug)->assertOk()->json('data');
        $this->assertCount(7, $public['progress']['steps']);
        foreach (['Magazzino', 'magazzino', 'Andrea'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($public));
        }
    }

    public function test_one_order_counts_once_with_pickup_and_delivery_on_the_right_riders(): void
    {
        $order = Order::factory()->acceptedBy($this->andrea)->create(['pickup_date' => now('Europe/Rome')->toDateString(), 'delivery_city' => 'Caserta']);
        $this->advance($this->andrea, $order, 'rider_arriving')->assertOk();
        $this->advance($this->andrea, $order, 'picked_up')->assertOk();
        $this->deposit($this->andrea, $order)->assertOk();
        $operations = app(RiderOperations::class);
        $day = $operations->day(now('Europe/Rome')->startOfDay());
        $this->assertSame([1, 1], [$day['summary']['total'], $day['summary']['unassigned']]);
        $this->assign($order, 'delivery', $this->angelo)->assertOk();
        $day = $operations->day(now('Europe/Rome')->startOfDay());
        $this->assertSame([1, 0, 1], [$day['summary']['total'], $day['summary']['unassigned'], count($day['riders'])]);
        $this->assertSame('Angelo Prova', $day['riders'][0]['name']);
        $this->collect($this->angelo, $order)->assertOk();
        $this->advance($this->angelo, $order, 'out_for_delivery')->assertOk();
        $this->advance($this->angelo, $order, 'delivered')->assertOk();

        $period = ReportingPeriod::operational('today');
        $activity = app(RiderActivity::class);
        $andrea = $activity->period($this->andrea->id, $period, $operations);
        $angelo = $activity->period($this->angelo->id, $period, $operations);
        $this->assertSame([1, 0, 0], [$andrea['picked_up'], $andrea['delivered'], $andrea['delivered_tariff_cents']]);
        $this->assertSame([0, 1, 500], [$angelo['picked_up'], $angelo['delivered'], $angelo['delivered_tariff_cents']]);
        $this->assertSame(1, $operations->receiptsToConfirm($this->angelo->id)->count());
        $this->assertSame(0, $operations->receiptsToConfirm($this->andrea->id)->count());
        $this->assertSame(['deposited' => 1, 'collected' => 0], app(RiderTasks::class)->movements($this->andrea->id, $period->utcRange()));
        $this->assertSame(['deposited' => 0, 'collected' => 1], app(RiderTasks::class)->movements($this->angelo->id, $period->utcRange()));
        $this->assertDatabaseCount('payment_entries', 0);
        $this->actingAs($this->andrea)->get(route('rider-operations.mine'))->assertOk()->assertSee('Ritiro effettuato')->assertSee('Pacco in magazzino')->assertDontSee('Consegna effettuata');
        $this->actingAs($this->angelo)->get(route('rider-operations.mine'))->assertOk()->assertSee('Consegna effettuata')->assertSee('Pacco preso dal magazzino')->assertDontSee('Ritiro effettuato');
    }

    public function test_same_rider_chooses_between_warehouse_and_direct_transit(): void
    {
        $direct = Order::factory()->pickedUpBy($this->andrea, $this->andrea)->create();
        $this->actingAs($this->andrea)->get(route('orders.show', $direct))->assertOk()->assertSee('Dove va il pacco?')->assertSee('Pacco in magazzino')->assertSee('Pacco in transito');
        $this->advance($this->andrea, $direct, 'in_transit')->assertOk();
        $this->assertFalse(Order::query()->inWarehouse()->whereKey($direct->id)->exists());
        $this->advance($this->andrea, $direct, 'out_for_delivery')->assertOk();
        $this->advance($this->andrea, $direct, 'delivered')->assertOk();
        $this->assertSame(['departed', 'delivered'], $this->history($direct));

        $stored = Order::factory()->pickedUpBy($this->andrea, $this->andrea)->create();
        $this->deposit($this->andrea, $stored)->assertOk();
        $this->assertSame($this->andrea->id, $stored->fresh()->delivery_rider_id);
        $this->advance($this->andrea, $stored, 'in_transit')->assertForbidden();
        $this->actingAs($this->andrea)->get(route('orders.show', $stored))->assertOk()->assertSee('Pacco preso dal magazzino');
        $this->collect($this->andrea, $stored)->assertOk();
        $this->assertSame(OrderStatus::InTransit, $stored->fresh()->status);
    }

    public function test_pickup_only_rider_cannot_skip_the_warehouse_or_continue_after_the_deposit(): void
    {
        $order = Order::factory()->pickedUpBy($this->andrea, $this->angelo)->create();
        $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertOk()->assertDontSee('Dove va il pacco?')->assertSee('Porta il pacco in magazzino');
        foreach (['in_transit', 'out_for_delivery', 'delivered'] as $status) {
            $this->advance($this->andrea, $order, $status)->assertUnprocessable();
        }
        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status);
        $this->deposit($this->andrea, $order)->assertOk();
        foreach (['in_transit', 'delivery_issue', 'cancelled'] as $status) {
            $this->advance($this->andrea, $order, $status, ['note' => 'Prova motivo'])->assertForbidden();
        }
        $this->actingAs($this->andrea)->postJson(route('orders.collect', $order), ['version' => $order->fresh()->version])->assertNotFound();
        $this->assertSame($this->angelo->id, $order->fresh()->delivery_rider_id, 'Il deposito conserva il Rider di spedizione già assegnato.');
    }

    public function test_mandatory_stages_cannot_be_skipped_by_altered_requests(): void
    {
        $order = Order::factory()->acceptedBy($this->andrea, $this->andrea)->create();
        foreach (['picked_up', 'in_transit', 'out_for_delivery', 'delivered'] as $status) {
            $this->advance($this->andrea, $order, $status, ['custody' => 'rider', 'custody_rider_id' => $this->andrea->id])->assertUnprocessable();
        }
        $this->deposit($this->andrea, $order)->assertUnprocessable();
        $this->assertSame([OrderStatus::Accepted, Custody::Sender], [$order->fresh()->status, $order->fresh()->custody]);
        $this->assertDatabaseCount('logistics_events', 0);
    }

    public function test_a_missing_delivery_rider_blocks_the_departure_even_for_the_admin(): void
    {
        $order = Order::factory()->pickedUpBy($this->andrea)->create();
        $this->advance($this->admin, $order, 'in_transit')->assertUnprocessable()->assertJsonPath('errors.status.0', 'Manca il Rider di spedizione: l’ordine attende l’assegnazione dell’amministrazione.');
        $this->advance($this->admin, Order::factory()->inWarehouse($this->andrea, $this->angelo)->create(), 'in_transit')->assertUnprocessable();
    }

    public function test_riders_cannot_assign_or_collect_parcels_of_others(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create();
        $other = User::factory()->create();
        foreach ([$this->andrea, $this->angelo, $other] as $rider) {
            $this->actingAs($rider)->patchJson(route('orders.assignment', $order), ['role' => 'delivery', 'rider_id' => $rider->slug, 'version' => 1])->assertForbidden();
            $this->actingAs($rider)->patchJson(route('orders.rider', $order), ['rider_id' => $rider->slug, 'version' => 1])->assertForbidden();
            $this->actingAs($rider)->postJson(route('warehouse.assign'), ['rider_id' => $rider->slug, 'orders' => [$order->slug => 1]])->assertForbidden();
            $this->actingAs($rider)->get(route('warehouse.index'))->assertForbidden();
        }
        foreach ([$this->andrea, $other] as $rider) {
            $this->collect($rider, $order)->assertNotFound();
            $this->actingAs($rider)->get(route('orders.show', $order))->assertNotFound();
            $this->actingAs($rider)->post(route('rider-operations.collect'), ['orders' => [$order->slug => 1]])->assertSessionHasErrors('orders');
        }
        $this->assertSame([Custody::Warehouse, $this->angelo->id], [$order->fresh()->custody, $order->fresh()->delivery_rider_id]);
    }

    public function test_delivery_rider_does_not_see_the_order_before_it_reaches_the_warehouse(): void
    {
        $order = Order::factory()->acceptedBy($this->andrea, $this->angelo)->create();
        $this->actingAs($this->angelo)->get(route('orders.show', $order))->assertNotFound();
        $picked = Order::factory()->pickedUpBy($this->andrea, $this->angelo)->create();
        $this->actingAs($this->angelo)->get(route('orders.show', $picked))->assertNotFound();
        $this->deposit($this->andrea, $picked)->assertOk();
        $this->actingAs($this->angelo)->get(route('orders.show', $picked))->assertOk();
        $this->assertSame('Pacco da prendere dal magazzino', $this->angelo->notifications()->first()->data['title']);
    }

    public function test_pickup_rider_changes_only_before_the_pickup_and_history_is_kept(): void
    {
        $order = Order::factory()->acceptedBy($this->andrea)->create(['status' => OrderStatus::RiderArriving]);
        $this->assign($order, 'pickup', $this->angelo)->assertOk();
        $this->assertSame([$this->angelo->id, $this->angelo->id], [$order->fresh()->pickup_rider_id, $order->fresh()->rider_id]);
        $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertNotFound();
        $this->advance($this->angelo, $order, 'picked_up')->assertOk();
        $this->assign($order, 'pickup', $this->andrea)->assertUnprocessable()->assertJsonValidationErrors('pickup_rider_id');
        $this->assertSame($this->angelo->id, $order->fresh()->pickup_rider_id);
        $event = LogisticsEvent::where('type', LogisticsEventType::PickupReassigned)->sole();
        $this->assertSame([$this->angelo->id, $this->andrea->id, $this->admin->id], [$event->rider_id, $event->previous_rider_id, $event->actor_id]);
        $this->expectException(LogicException::class);
        $event->forceFill(['reason' => 'Riscritto'])->save();
    }

    public function test_delivery_rider_is_replaced_before_collection_without_moving_the_parcel(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create();
        $this->assign($order, 'delivery', $this->andrea)->assertOk();
        $this->actingAs($this->angelo)->get(route('orders.show', $order))->assertNotFound();
        $this->collect($this->angelo, $order)->assertNotFound();
        $this->assertSame(Custody::Warehouse, $order->fresh()->custody);
        $this->collect($this->andrea, $order)->assertOk();
    }

    /** @return array<string, array{OrderStatus}> */
    public static function travelling(): array
    {
        return ['in transito' => [OrderStatus::InTransit], 'in consegna' => [OrderStatus::OutForDelivery]];
    }

    #[DataProvider('travelling')]
    public function test_replacement_while_travelling_requires_reason_and_physical_handover(OrderStatus $status): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $order = Order::factory()->inTransitWith($this->andrea, $this->andrea)->create(['status' => $status, 'customer_id' => $customer->id]);
        $this->assign($order, 'delivery', $this->angelo)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assign($order, 'delivery', null, 'Nessuno')->assertUnprocessable();
        $this->assign($order, 'delivery', $this->angelo, 'Guasto al veicolo di Andrea')->assertOk();

        $order->refresh();
        $this->assertSame([$status, null, $this->angelo->id, Custody::Rider, $this->andrea->id], [$order->status, $order->rider_id, $order->delivery_rider_id, $order->custody, $order->custody_rider_id]);
        // Nell'intervallo nessuno dei due può avanzare.
        $this->advance($this->andrea, $order, 'delivered')->assertForbidden();
        $this->advance($this->angelo, $order, 'delivered')->assertForbidden();
        $this->advance($this->admin, $order, $status === OrderStatus::InTransit ? 'out_for_delivery' : 'delivered')->assertUnprocessable();
        $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertNotFound();
        $this->actingAs($this->andrea)->get(route('rider-operations.mine'))->assertOk()->assertSee('Pacchi da passare')->assertSee($order->reference);
        $this->assertSame(0, $customer->notifications()->count());

        $this->collect($this->angelo, $order)->assertOk();
        $order->refresh();
        $this->assertSame([$status, $this->angelo->id, $this->angelo->id], [$order->status, $order->rider_id, $order->custody_rider_id], 'La spedizione riprende dalla stessa fase.');
        $this->assertSame(0, $customer->notifications()->count());
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());
        if ($status === OrderStatus::InTransit) {
            $this->advance($this->angelo, $order, 'out_for_delivery')->assertOk();
        }
        $this->advance($this->angelo, $order, 'delivered')->assertOk();
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->where('status', OrderStatus::Delivered)->count());
        $replaced = LogisticsEvent::where('type', LogisticsEventType::DeliveryReassigned)->sole();
        $this->assertSame([$this->angelo->id, $this->andrea->id, $this->admin->id, 'Guasto al veicolo di Andrea'], [$replaced->rider_id, $replaced->previous_rider_id, $replaced->actor_id, $replaced->reason]);
        $moved = LogisticsEvent::where('type', LogisticsEventType::Transferred)->sole();
        $this->assertSame([$this->andrea->id, $this->angelo->id], [$moved->custody_rider_before_id, $moved->custody_rider_after_id]);
    }

    public function test_replacement_can_be_undone_before_the_handover(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->andrea)->create();
        $this->assign($order, 'delivery', $this->angelo, 'Guasto')->assertOk();
        $this->assign($order, 'delivery', $this->andrea, 'Riparato')->assertOk();
        $this->assertTrue($order->fresh()->heldByDeliveryRider());
        $this->advance($this->andrea, $order, 'out_for_delivery')->assertOk();
    }

    public function test_failed_delivery_returns_to_the_warehouse_with_a_reason_and_restarts(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create(['status' => OrderStatus::OutForDelivery]);
        $this->deposit($this->angelo, $order, ['reason' => 'Fine turno'])->assertUnprocessable();
        $this->advance($this->angelo, $order, 'delivery_attempted', ['note' => 'Destinatario assente'])->assertOk();
        $this->deposit($this->angelo, $order)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->deposit($this->angelo, $order, ['reason' => 'Destinatario assente, si riprova domani'])->assertOk();
        $order->refresh();
        $this->assertSame([Custody::Warehouse, null, null], [$order->custody, $order->rider_id, $order->dispatched_at]);
        $this->assign($order, 'delivery', $this->andrea)->assertOk();
        $this->collect($this->andrea, $order)->assertOk();
        $this->assertSame(OrderStatus::InTransit, $order->fresh()->status);
        $this->assertContains('returned_to_warehouse', $this->history($order));
    }

    public function test_repeated_confirmations_are_recorded_once(): void
    {
        $order = Order::factory()->pickedUpBy($this->andrea, $this->andrea)->create();
        $version = $order->version;
        foreach ([1, 2] as $attempt) {
            $this->actingAs($this->andrea)->postJson(route('orders.deposit', $order), ['version' => $version])->assertOk();
        }
        $version = $order->fresh()->version;
        foreach ([1, 2] as $attempt) {
            $this->actingAs($this->andrea)->postJson(route('orders.collect', $order), ['version' => $version])->assertOk();
        }
        $this->assertSame(['deposited', 'collected'], $this->history($order));
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->where('status', OrderStatus::InTransit)->count());
        $this->actingAs($this->andrea)->patchJson(route('orders.update', $order), ['status' => 'in_transit', 'version' => $order->fresh()->version])->assertUnprocessable();
    }

    public function test_stale_versions_never_overwrite_an_assignment(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea)->create();
        $this->assign($order, 'delivery', $this->angelo)->assertOk();
        $this->actingAs($this->admin)->patchJson(route('orders.assignment', $order), ['role' => 'delivery', 'rider_id' => $this->andrea->slug, 'version' => 1])->assertConflict();
        $this->assertSame($this->angelo->id, $order->fresh()->delivery_rider_id);
    }

    public function test_delivered_orders_keep_their_assignments(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create(['status' => OrderStatus::Delivered, 'custody' => Custody::Recipient, 'custody_rider_id' => null, 'delivered_at' => now()]);
        $this->assign($order, 'delivery', $this->andrea, 'Errore')->assertUnprocessable();
        $this->assign($order, 'pickup', $this->angelo)->assertUnprocessable();
        $this->assertSame([$this->andrea->id, $this->angelo->id], [$order->fresh()->pickup_rider_id, $order->fresh()->delivery_rider_id]);
    }

    public function test_riders_can_never_cancel_in_either_flow(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $states = [OrderStatus::Accepted, OrderStatus::RiderArriving, OrderStatus::PickedUp, OrderStatus::InTransit, OrderStatus::OutForDelivery, OrderStatus::DeliveryAttempted, OrderStatus::DeliveryIssue, OrderStatus::Rescheduled];
        foreach ($states as $status) {
            $legacy = Order::factory()->create(['rider_id' => $this->andrea->id, 'status' => $status]);
            $current = Order::factory()->inTransitWith($this->andrea, $this->andrea)->create(['status' => $status]);
            foreach ([$legacy, $current] as $order) {
                foreach (['other', 'recipient_absent', 'recipient', 'store'] as $reason) {
                    $this->advance($this->andrea, $order, 'cancelled', ['note' => 'Annullo io', 'cancellation_reason' => $reason, 'recipient_verified' => '1'])->assertUnprocessable();
                }
                $this->assertSame($status, $order->fresh()->status);
                $this->actingAs($this->andrea)->get(route('orders.show', $order))->assertOk()->assertDontSee('value="cancelled"', false)->assertDontSee('Annulla ordine');
            }
        }
        $this->assertDatabaseCount('order_returns', 0);
        $this->assertDatabaseCount('recipient_incidents', 0);
    }

    public function test_recipient_cancellation_reports_the_recipient_once_after_verification(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create(['delivery_street_number' => '20', 'delivery_postal_code' => '81100']);
        $data = ['note' => 'Il destinatario non vuole più il pacco', 'cancellation_reason' => 'recipient'];
        $this->advance($this->admin, $order, 'cancelled', ['note' => $data['note']])->assertUnprocessable()->assertJsonValidationErrors('cancellation_reason');
        $this->advance($this->admin, $order, 'cancelled', $data)->assertUnprocessable()->assertJsonValidationErrors('recipient_verified');
        $this->advance($this->admin, $order, 'cancelled', [...$data, 'recipient_verified' => '1'])->assertOk();

        $incident = RecipientIncident::sole();
        $this->assertSame([$order->id, $this->admin->id, 'recipient_cancelled'], [$incident->order_id, $incident->recorded_by, $incident->reason]);
        $this->assertSame([OrderStatus::Cancelled, Custody::Warehouse], [$order->fresh()->status, $order->fresh()->custody], 'Il pacco resta tracciato.');
        $this->assertSame('recipient', OrderReturn::sole()->cause);
        $this->advance($this->admin, $order, 'cancelled', [...$data, 'recipient_verified' => '1'])->assertUnprocessable();
        $this->assertDatabaseCount('recipient_incidents', 1);
        $this->assertDatabaseCount('payment_entries', 0);
    }

    public function test_a_recorded_attempt_and_a_recipient_cancellation_are_one_incident(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create(['status' => OrderStatus::OutForDelivery, 'delivery_street_number' => '20', 'delivery_postal_code' => '81100']);
        $this->advance($this->angelo, $order, 'delivery_attempted', ['note' => 'Assente'])->assertOk();
        $this->advance($this->admin, $order, 'cancelled', ['note' => 'Rifiuta il pacco', 'cancellation_reason' => 'recipient', 'recipient_verified' => '1'])->assertOk();
        $this->assertDatabaseCount('recipient_incidents', 1);
    }

    public function test_store_cancellation_returns_the_parcel_without_reporting_or_charging(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create();
        $this->advance($this->admin, $order, 'cancelled', ['note' => 'Il negozio ha annullato la vendita', 'cancellation_reason' => 'store'])->assertOk();
        $this->assertDatabaseCount('recipient_incidents', 0);
        $return = OrderReturn::sole();
        $act = fn (User $user, array $data) => $this->actingAs($user)->patchJson(route('returns.update', $return), ['version' => $return->fresh()->version, ...$data]);

        $act($this->andrea, ['action' => 'assign', 'rider_id' => $this->andrea->slug])->assertNotFound();
        $act($this->admin, ['action' => 'complete'])->assertUnprocessable();
        $act($this->admin, ['action' => 'assign', 'rider_id' => $this->andrea->slug])->assertOk();
        $this->assertSame(Custody::Warehouse, $order->fresh()->custody);
        $act($this->angelo, ['action' => 'collect'])->assertNotFound();
        $page = $this->actingAs($this->andrea)->get(route('rider-operations.mine'))->assertOk()->assertSee('Restituzioni al mittente')->assertSee($order->pickup_address);
        $page->assertDontSee($order->recipient_name)->assertDontSee($order->delivery_address);
        $act($this->andrea, ['action' => 'complete'])->assertUnprocessable();
        $act($this->andrea, ['action' => 'collect'])->assertOk();
        $this->assertSame([Custody::Rider, $this->andrea->id], [$order->fresh()->custody, $order->fresh()->custody_rider_id]);
        $act($this->andrea, ['action' => 'assign', 'rider_id' => $this->angelo->slug])->assertUnprocessable();
        $act($this->andrea, ['action' => 'complete'])->assertOk();

        $order->refresh();
        $this->assertSame([OrderStatus::Cancelled, Custody::Returned, null, null], [$order->status, $order->custody, $order->custody_rider_id, $order->delivered_at]);
        $final = $return->fresh()->getAttributes();
        $act($this->admin, ['action' => 'assign', 'rider_id' => $this->angelo->slug])->assertUnprocessable();
        $this->assertSame($final, $return->fresh()->getAttributes());
        $this->assertSame(OrderReturnState::Completed, $return->fresh()->state);
        $this->assertSame([1, 0, 0], [Order::count(), OrderEvent::where('status', OrderStatus::Delivered)->count(), PaymentEntry::count()]);
        $this->assertSame(['cancelled', 'return_requested', 'return_assigned', 'return_collected', 'return_completed'], $this->history($order));
    }

    public function test_open_tariff_follows_the_delivery_assignment_before_physical_handover(): void
    {
        $marco = User::factory()->create();
        $order = Order::factory()->acceptedBy($this->andrea)->create(['price_cents' => 700, 'parcel_value_cents' => 10000]);
        $forecast = function (User $rider, int $open, int $cents, int $missing = 0): void {
            $current = $this->actingAs($rider)->get(route('rider-operations.mine'))->assertOk()->viewData('current');
            $this->assertSame([$open, $cents, $missing], [$current['open'], $current['open_tariff_cents'], $current['open_missing_prices']]);
        };

        $forecast($this->andrea, 0, 0);
        $this->assign($order, 'delivery', $this->angelo)->assertOk();
        $forecast($this->angelo, 1, 700);
        $forecast($this->andrea, 0, 0);
        $this->advance($this->andrea, $order, 'rider_arriving')->assertOk();
        $this->advance($this->andrea, $order, 'picked_up')->assertOk();
        $this->deposit($this->andrea, $order)->assertOk();
        $forecast($this->angelo, 1, 700);
        $this->collect($this->angelo, $order)->assertOk();
        $this->assign($order, 'delivery', $marco, 'Cambio turno')->assertOk();
        $forecast($this->angelo, 0, 0);
        $forecast($marco, 1, 700);
        $this->get(route('rider-operations.mine', ['fragment' => 'delivery-forecast']))->assertOk()->assertSee('7,00')->assertSee('1 spedizione aperta')->assertDontSee('data-rider-day-results', false);
        $this->assertSame($this->angelo->id, $order->fresh()->custody_rider_id);
        $this->collect($marco, $order)->assertOk();
        $forecast($marco, 1, 700);
        $this->advance($marco, $order, 'out_for_delivery')->assertOk();
        $this->advance($marco, $order, 'delivered')->assertOk();
        $forecast($marco, 0, 0);
    }

    public function test_forecast_counts_zero_and_missing_prices_and_preserves_legacy_assignments(): void
    {
        foreach ([500, 700, 400, 0] as $price) {
            Order::factory()->acceptedBy($this->angelo, $this->angelo)->create(['price_cents' => $price]);
        }
        Order::factory()->acceptedBy($this->andrea, $this->angelo)->create(['price_state' => 'awaiting_customer', 'price_cents' => 1700]);
        Order::factory()->acceptedBy($this->andrea, $this->angelo)->create(['price_cents' => null]);
        Order::factory()->create(['status' => OrderStatus::InTransit, 'rider_id' => $this->angelo->id, 'price_cents' => 300]);
        $current = $this->actingAs($this->angelo)->get(route('rider-operations.mine'))->assertOk()->viewData('current');
        $this->assertSame([7, 1900, 2], [$current['open'], $current['open_tariff_cents'], $current['open_missing_prices']]);
    }

    public function test_later_open_tasks_are_reachable_without_showing_another_riders_parcels(): void
    {
        Order::factory()->inWarehouse($this->andrea, $this->angelo)->count(RiderTasks::Limit)->create();
        $last = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create();
        $other = Order::factory()->inWarehouse($this->angelo, $this->andrea)->create();
        $page = $this->actingAs($this->angelo)->get(route('rider-operations.mine'))->assertOk();
        $this->assertTrue($page->viewData('taskPager')->hasMorePages());
        $page = $this->get($page->viewData('taskPager')->nextPageUrl())->assertOk();
        $this->assertSame([$last->slug], $page->viewData('open')['collections']->pluck('slug')->all());
        $page->assertSee($last->reference)->assertDontSee($other->reference);
    }

    public function test_cancelling_before_the_pickup_opens_no_return(): void
    {
        $order = Order::factory()->acceptedBy($this->andrea)->create();
        $this->advance($this->admin, $order, 'cancelled', ['note' => 'Richiesta del negozio', 'cancellation_reason' => 'store'])->assertOk();
        $this->assertDatabaseCount('order_returns', 0);
        $this->advance($this->admin, Order::factory()->acceptedBy($this->andrea)->create(), 'cancelled', ['note' => 'Prova motivo', 'cancellation_reason' => 'recipient', 'recipient_verified' => '1'])->assertUnprocessable();
    }

    public function test_cancelled_parcel_with_a_rider_is_tracked_back_to_the_warehouse(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create();
        $this->advance($this->admin, $order, 'cancelled', ['note' => 'Errore di etichetta', 'cancellation_reason' => 'other'])->assertOk();
        $this->assertSame([Custody::Rider, $this->angelo->id, null], [$order->fresh()->custody, $order->fresh()->custody_rider_id, $order->fresh()->rider_id]);
        $this->advance($this->angelo, $order, 'delivered')->assertForbidden();
        $return = OrderReturn::sole();
        $this->actingAs($this->admin)->patchJson(route('returns.update', $return), ['version' => 1, 'action' => 'deposit'])->assertOk();
        $this->assertSame(Custody::Warehouse, $order->fresh()->custody);
    }

    public function test_deleting_a_rider_frees_open_tasks_and_keeps_history_money_and_custody(): void
    {
        $pickup = Order::factory()->acceptedBy($this->angelo)->create();
        $assigned = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create();
        $held = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create();
        $legacy = Order::factory()->create(['rider_id' => $this->angelo->id, 'status' => OrderStatus::PickedUp]);
        $delivered = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create(['status' => OrderStatus::Delivered, 'custody' => Custody::Recipient, 'custody_rider_id' => null, 'delivered_at' => now()]);
        $warning = 'Questo rider ha ancora 1 ritiro, 2 spedizioni e 1 ordine del flusso precedente da completare. Eliminando l’account, gli ordini torneranno in attesa di assegnazione. Ha in mano 1 pacco da recuperare';
        $this->actingAs($this->admin)->get(route('users.index'))->assertOk()->assertSee($warning);

        $this->actingAs($this->admin)->delete(route('users.destroy', $this->angelo))->assertRedirect(route('users.index'))->assertSessionHasNoErrors();

        $this->assertNotNull($this->angelo->fresh()->closed_at);
        $this->assertFalse($this->angelo->fresh()->is_active);
        $this->assertSame([null, null, OrderStatus::Accepted, Custody::Sender], [$pickup->fresh()->pickup_rider_id, $pickup->fresh()->rider_id, $pickup->fresh()->status, $pickup->fresh()->custody]);
        $this->assertSame([null, Custody::Warehouse], [$assigned->fresh()->delivery_rider_id, $assigned->fresh()->custody]);
        $this->assertSame([null, null, Custody::Rider, $this->angelo->id], [$held->fresh()->delivery_rider_id, $held->fresh()->rider_id, $held->fresh()->custody, $held->fresh()->custody_rider_id]);
        $this->assertSame([null, OrderStatus::PickedUp], [$legacy->fresh()->rider_id, $legacy->fresh()->status]);
        $this->assertSame([$this->angelo->id, $this->angelo->id], [$delivered->fresh()->delivery_rider_id, $delivered->fresh()->rider_id]);
        $this->assertSame(['delivery_released', 'recovery_required'], $this->history($held));
        $this->actingAs($this->admin)->get(route('orders.in-progress', ['assignment' => 'missing']))->assertOk()->assertSee($pickup->reference)->assertSee($assigned->reference)->assertSee($held->reference)->assertSee($legacy->reference);
        $this->actingAs($this->admin)->get(route('warehouse.index', ['view' => 'recover']))->assertOk()->assertSee($held->reference)->assertSee('account eliminato');
        $this->actingAs($this->admin)->get(route('orders.show', $held))->assertOk()->assertSee('Pacco da recuperare');

        // Nuova assegnazione: nessuno conclude prima della presa in carico.
        $this->assign($held, 'delivery', $this->andrea, 'Recupero del pacco')->assertOk();
        $this->advance($this->andrea, $held, 'out_for_delivery')->assertForbidden();
        $this->collect($this->andrea, $held)->assertOk();
        $this->advance($this->andrea, $held, 'out_for_delivery')->assertOk();
        $this->assign($pickup, 'pickup', $this->andrea)->assertOk();
        $this->actingAs($this->admin)->patchJson(route('orders.rider', $legacy), ['rider_id' => $this->andrea->slug, 'version' => $legacy->fresh()->version])->assertOk();
        $this->assertSame(0, OrderEvent::where('order_id', $legacy->id)->where('rider_id', $this->andrea->id)->count(), 'Il ritiro non passa al nuovo Rider.');
    }

    public function test_recovered_parcel_can_be_recorded_back_in_the_warehouse(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create();
        $this->actingAs($this->admin)->delete(route('users.destroy', $this->angelo))->assertSessionHasNoErrors();
        $this->deposit($this->admin, $order, ['reason' => 'Recuperato in sede'])->assertOk();
        $this->assertSame([Custody::Warehouse, null], [$order->fresh()->custody, $order->fresh()->custody_rider_id]);
    }

    public function test_parcel_out_for_delivery_with_a_deleted_rider_restarts_from_the_warehouse_in_transit(): void
    {
        $order = Order::factory()->inTransitWith($this->andrea, $this->angelo)->create(['status' => OrderStatus::OutForDelivery]);
        $this->actingAs($this->admin)->delete(route('users.destroy', $this->angelo))->assertSessionHasNoErrors();
        $this->deposit($this->andrea, $order)->assertForbidden();
        $this->deposit($this->admin, $order, ['reason' => 'Recuperato'])->assertOk();
        $this->assign($order, 'delivery', $this->admin)->assertOk();
        $this->actingAs($this->admin)->get(route('orders.show', $order))->assertOk()->assertSee('Pacco preso dal magazzino')->assertDontSee('Registra per conto di');
        $this->collect($this->admin, $order)->assertOk();
        $this->assertSame([OrderStatus::InTransit, $this->admin->id, $this->admin->id], [$order->fresh()->status, $order->fresh()->rider_id, $order->fresh()->custody_rider_id]);
        $this->advance($this->admin, $order, 'out_for_delivery')->assertOk();
        $this->advance($this->admin, $order, 'delivered')->assertOk();
    }

    public function test_a_rider_with_open_tasks_cannot_be_deactivated_and_a_deactivated_one_loses_access(): void
    {
        Order::factory()->inWarehouse($this->andrea, $this->angelo)->create();
        $this->actingAs($this->admin)->patch(route('users.update', $this->angelo), ['action' => 'deactivate'])->assertSessionHasErrors('action');
        $this->assertTrue($this->angelo->fresh()->is_active);
        $order = Order::factory()->pickedUpBy($this->andrea, $this->andrea)->create();
        $this->andrea->forceFill(['is_active' => false])->saveQuietly();
        $this->actingAs($this->andrea->fresh())->postJson(route('orders.deposit', $order), ['version' => 1])->assertStatus(403);
        $this->assertSame(Custody::Rider, $order->fresh()->custody);
    }

    public function test_admin_can_record_physical_steps_on_behalf_and_remains_the_author(): void
    {
        $order = Order::factory()->pickedUpBy($this->andrea, $this->angelo)->create();
        $this->deposit($this->admin, $order)->assertOk();
        $this->collect($this->admin, $order)->assertOk();
        $this->assertSame($this->angelo->id, $order->fresh()->custody_rider_id);
        $this->assertSame([$this->admin->id, $this->admin->id], LogisticsEvent::where('order_id', $order->id)->orderBy('id')->pluck('actor_id')->all());
        $this->assertSame([$this->andrea->id, $this->angelo->id], LogisticsEvent::where('order_id', $order->id)->orderBy('id')->pluck('rider_id')->all());
    }

    public function test_pending_price_blocks_collection_but_not_the_physical_deposit(): void
    {
        $order = Order::factory()->pickedUpBy($this->andrea, $this->angelo)->create(['price_state' => 'awaiting_customer']);
        $this->deposit($this->andrea, $order)->assertOk();
        $this->collect($this->angelo, $order)->assertConflict();
        $this->assertSame(Custody::Warehouse, $order->fresh()->custody);
    }

    public function test_rider_collects_several_parcels_with_one_event_each_or_none(): void
    {
        $orders = Order::factory()->count(3)->inWarehouse($this->andrea, $this->angelo)->create();
        $other = Order::factory()->inWarehouse($this->angelo, $this->andrea)->create();
        $versions = $orders->mapWithKeys(fn (Order $order) => [$order->slug => 1])->all();
        $this->actingAs($this->angelo)->post(route('rider-operations.collect'), ['orders' => [...$versions, $other->slug => 1]])->assertSessionHasErrors('orders');
        $this->assertSame(4, Order::query()->inWarehouse()->count());
        $this->actingAs($this->angelo)->post(route('rider-operations.collect'), ['orders' => $versions])->assertRedirect(route('rider-operations.mine'))->assertSessionHasNoErrors();
        $this->assertSame(3, LogisticsEvent::where('type', LogisticsEventType::Collected)->count());
        $this->assertSame(1, Order::query()->inWarehouse()->count());
    }

    public function test_contextual_progress_shows_only_the_stages_of_the_task(): void
    {
        $steps = fn (Order $order, User $user): array => array_column(app(LogisticsProgress::class)->forStaff($order->fresh(), $user)['steps'], 'label');
        $pickup = Order::factory()->acceptedBy($this->andrea, $this->angelo)->create();
        $this->assertSame(['In movimento verso il pacco', 'Pacco ritirato', 'Pacco in magazzino'], $steps($pickup, $this->andrea));
        $both = Order::factory()->pickedUpBy($this->andrea, $this->andrea)->create();
        $this->assertSame(['In movimento verso il pacco', 'Pacco ritirato'], $steps($both, $this->andrea));
        $this->advance($this->andrea, $both, 'in_transit')->assertOk();
        $this->assertSame(['In movimento verso il pacco', 'Pacco ritirato', 'Pacco in transito', 'Pacco in consegna', 'Pacco consegnato'], $steps($both, $this->andrea));
        $stored = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create();
        $this->assertSame(['Pacco preso dal magazzino', 'Pacco in transito', 'Pacco in consegna', 'Pacco consegnato'], $steps($stored, $this->angelo));
        $this->collect($this->angelo, $stored)->assertOk();
        $progress = app(LogisticsProgress::class)->forStaff($stored->fresh(), $this->angelo);
        $this->assertSame(['complete', 'current', 'future', 'future'], array_column($progress['steps'], 'state'));
        $this->assertContains('Pacco in magazzino', $steps(Order::factory()->inWarehouse($this->andrea)->create(), $this->admin));
        $this->actingAs($this->andrea)->get(route('orders.show', $pickup))->assertOk()->assertSee('In movimento verso il pacco')->assertDontSee('Pacco in consegna');
    }

    public function test_open_work_survives_the_change_of_day_on_the_rider_page(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create(['pickup_date' => now()->subDays(4)->toDateString()]);
        Carbon::setTestNow(now()->addDays(2));
        $this->actingAs($this->angelo)->get(route('rider-operations.mine'))->assertOk()->assertSee('Pacchi da prendere')->assertSee($order->reference);
        $this->get(route('rider-operations.mine', ['period' => 'custom', 'from' => now()->subDays(30)->toDateString(), 'to' => now()->subDays(30)->toDateString()]))->assertOk()->assertSee($order->reference);
        $this->actingAs($this->andrea)->get(route('rider-operations.mine'))->assertOk()->assertDontSee($order->reference);
        Carbon::setTestNow();
    }

    public function test_legacy_orders_keep_advancing_with_the_single_rider_flow(): void
    {
        $order = Order::factory()->create(['rider_id' => $this->andrea->id, 'status' => OrderStatus::PickedUp, 'pricing_version' => 1, 'quoted_price_cents' => 500, 'price_cents' => 500, 'price_state' => 'agreed']);
        foreach (['in_transit', 'out_for_delivery', 'delivered'] as $status) {
            $this->advance($this->andrea, $order, $status)->assertOk();
        }
        $order->refresh();
        $this->assertSame([OrderStatus::Delivered, null, null, null, null], [$order->status, $order->logistics_version, $order->pickup_rider_id, $order->delivery_rider_id, $order->custody]);
        $this->assertDatabaseCount('logistics_events', 0);
        $this->deposit($this->andrea, Order::factory()->create(['rider_id' => $this->andrea->id, 'status' => OrderStatus::PickedUp]))->assertUnprocessable();
        $this->assign($order, 'delivery', $this->angelo)->assertConflict();
    }
}
