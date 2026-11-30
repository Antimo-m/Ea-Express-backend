<?php

namespace Tests\Feature;

use App\Actions\AssignOrderRider;
use App\Actions\MoveCustody;
use App\Events\WorkspaceUpdated;
use App\Models\LogisticsEvent;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class WarehousePageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $andrea;

    private User $angelo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->andrea = User::factory()->create(['name' => 'Andrea Prova']);
        $this->angelo = User::factory()->create(['name' => 'Angelo Prova']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function page(array $query = [])
    {
        return $this->actingAs($this->admin)->get(route('warehouse.index', $query))->assertOk();
    }

    private function bulk(array $orders, ?User $rider)
    {
        return $this->actingAs($this->admin)->from(route('warehouse.index'))->post(route('warehouse.assign'), ['rider_id' => $rider?->slug, 'orders' => $orders]);
    }

    public function test_summary_matches_the_real_parcels_and_navigation_is_admin_only(): void
    {
        Order::factory()->count(2)->inWarehouse($this->andrea)->create();
        Order::factory()->count(3)->inWarehouse($this->andrea, $this->angelo)->create();
        Order::factory()->inWarehouse($this->andrea)->create(['status' => OrderStatus::Cancelled]);
        Order::factory()->pickedUpBy($this->andrea)->create();
        Order::factory()->create(['status' => OrderStatus::PickedUp, 'rider_id' => $this->andrea->id]);

        $summary = $this->page()->assertSee('Magazzino')->viewData('summary');
        $this->assertSame([6, 2, 3, 1, 0], [$summary['present'], $summary['unassigned'], $summary['assigned'], $summary['returns'], $summary['recover']]);
        $this->get(route('dashboard'))->assertSee(route('warehouse.index'));
        $this->actingAs($this->andrea)->get(route('dashboard'))->assertDontSee(route('warehouse.index'));
        $this->get(route('warehouse.index'))->assertForbidden();
    }

    public function test_cards_show_what_sorting_needs_with_dots_for_missing_assignments(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea)->create(['delivery_city' => 'Giugliano in Campania', 'delivery_postal_code' => '80014', 'urgency' => 'urgent', 'warehoused_at' => now()->subHours(50)]);
        $this->page()->assertSee($order->reference)->assertSee('Giugliano in Campania')->assertSee('80014')->assertSee('Andrea Prova')->assertSee('Urgente')->assertSee('In ritardo')->assertSee('2 giorni e 2 h')->assertSee('<span aria-hidden="true">...</span>', false)->assertSee('Da assegnare');
    }

    public function test_a_parcel_to_return_is_assigned_from_the_warehouse_and_shows_the_person_everywhere(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea)->create(['status' => OrderStatus::Cancelled]);
        $return = OrderReturn::create(['order_id' => $order->id, 'cause' => 'store', 'reason' => 'Vendita annullata', 'requested_by' => $this->admin->id]);

        foreach ([[], ['view' => 'returns'], ['assignment' => 'returns']] as $query) {
            $this->page($query)->assertSee(route('returns.update', $return))->assertSee('Chi lo restituisce')->assertDontSee('data-warehouse-bulk', false);
        }
        $this->get(route('orders.show', $order))->assertOk()->assertSee('Nessuno: da assegnare');

        $this->patchJson(route('returns.update', $return), ['action' => 'assign', 'version' => 1, 'rider_id' => $this->angelo->slug])->assertOk();

        $this->assertSame($this->angelo->id, $return->fresh()->rider_id);
        $this->page(['view' => 'returns'])->assertSeeInOrder(['Chi lo restituisce', 'Angelo Prova']);
        $this->get(route('orders.show', $order))->assertOk()->assertDontSee('Nessuno: da assegnare')->assertSeeInOrder(['Chi lo restituisce', 'Angelo Prova', 'Pacco preso per la restituzione']);
    }

    public function test_parcels_stay_across_days_until_collected_and_past_days_are_rebuilt_from_movements(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-23 17:00', 'Europe/Rome'));
        $order = Order::factory()->pickedUpBy($this->andrea, $this->angelo)->create();
        app(MoveCustody::class)->deposit($this->andrea, $order, 1);
        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00', 'Europe/Rome'));
        $this->page()->assertSee($order->reference);
        app(MoveCustody::class)->collect($this->angelo, $order, $order->fresh()->version);

        $this->page()->assertDontSee($order->reference);
        $this->page(['date' => '2026-11-22'])->assertDontSee($order->reference);
        $this->page(['date' => '2026-11-23'])->assertSee($order->reference);
        $this->page(['date' => '2026-11-24'])->assertSee($order->reference);
        $this->page(['date' => '2026-11-25', 'view' => 'movements'])->assertSee('Pacco preso dal magazzino')->assertSee($order->reference);
        $this->page(['date' => '2026-11-23', 'view' => 'movements'])->assertSee('Pacco in magazzino');
        $this->page(['date' => '2026-11-24', 'view' => 'movements'])->assertSee('Nessuna operazione di magazzino');
    }

    public function test_future_days_invent_nothing(): void
    {
        $tomorrow = now('Europe/Rome')->addDay();
        $order = Order::factory()->inWarehouse($this->andrea)->create(['estimated_at' => $tomorrow->copy()->setTime(10, 0)->utc()]);
        Order::factory()->inWarehouse($this->andrea)->create();
        $this->page(['date' => $tomorrow->toDateString()])->assertSee('1 consegna programmata')->assertSee($order->reference);
        $this->page(['date' => $tomorrow->toDateString(), 'view' => 'movements'])->assertSee('Giornata futura: nessuna operazione registrata.');
        $this->page(['date' => $tomorrow->copy()->addDay()->toDateString()])->assertSee('nessuna consegna programmata');
    }

    public function test_filters_find_the_right_parcels(): void
    {
        $customer = User::factory()->create(['role' => UserRole::Customer, 'name' => 'Negozio Filtro']);
        $match = Order::factory()->inWarehouse($this->andrea, $this->angelo)->create(['customer_id' => $customer->id, 'store_name' => 'Negozio Filtro', 'delivery_city' => 'Casoria', 'delivery_postal_code' => '80026', 'urgency' => 'urgent', 'warehoused_at' => now()->subDays(3), 'estimated_at' => now()->addDays(2)]);
        $other = Order::factory()->inWarehouse($this->angelo)->create(['delivery_city' => 'Aversa', 'delivery_postal_code' => '81031']);
        foreach ([
            ['q' => $match->reference], ['q' => 'Negozio Filtro'], ['customer_id' => $customer->slug], ['city' => 'Casoria'], ['postal_code' => '80026'], ['pickup_rider_id' => $this->andrea->slug],
            ['delivery_rider_id' => $this->angelo->slug], ['urgency' => 'urgent'], ['assignment' => 'assigned'], ['late' => '1'],
            ['deposited' => now('Europe/Rome')->subDays(3)->toDateString()], ['scheduled' => now('Europe/Rome')->addDays(2)->toDateString()],
        ] as $filter) {
            $orders = $this->page($filter)->viewData('orders');
            $this->assertSame([$match->id], $orders->getCollection()->modelKeys(), json_encode($filter));
        }
        $this->assertSame([$other->id], $this->page(['assignment' => 'missing'])->viewData('orders')->getCollection()->modelKeys());
        $this->assertSame(0, $this->page(['q' => '%'])->viewData('orders')->total(), 'I caratteri jolly sono testo.');
        $this->actingAs($this->admin)->get(route('warehouse.index', ['date' => '31/12/2026']))->assertSessionHasErrors('date');
    }

    public function test_bulk_assignment_is_all_or_nothing_and_lists_the_problems(): void
    {
        $orders = Order::factory()->count(3)->inWarehouse($this->andrea)->create();
        $gone = Order::factory()->pickedUpBy($this->andrea)->create();
        $versions = $orders->mapWithKeys(fn (Order $order) => [$order->slug => 1])->all();

        $this->bulk([...$versions, $gone->slug => 1], $this->angelo)->assertSessionHasErrors('orders');
        $this->assertStringContainsString($gone->reference, implode(' ', session('errors')->get('orders')));
        $this->assertSame(0, Order::whereNotNull('delivery_rider_id')->count());
        $this->bulk([...$versions, $orders[0]->slug => 9], $this->angelo)->assertSessionHasErrors('orders');
        $this->assertSame(0, Order::whereNotNull('delivery_rider_id')->count());

        $this->bulk($versions, $this->angelo)->assertRedirect(route('warehouse.index'))->assertSessionHas('status', '3 pacchi assegnati a Angelo Prova.');
        $this->assertSame(3, Order::query()->inWarehouse()->where('delivery_rider_id', $this->angelo->id)->count(), 'I pacchi restano in magazzino.');
        $this->assertSame(3, LogisticsEvent::where('type', 'delivery_assigned')->count());
        $this->assertSame(3, $this->angelo->notifications()->count());
        $this->bulk($orders->mapWithKeys(fn (Order $order) => [$order->slug => $order->fresh()->version])->all(), $this->angelo)->assertSessionHas('status', '0 pacchi assegnati a Angelo Prova. 3 erano già assegnati alla stessa persona.');
        $this->assertSame(3, LogisticsEvent::where('type', 'delivery_assigned')->count());
    }

    public function test_delivery_forecasts_refresh_for_both_riders_when_warehouse_parcels_are_reassigned(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea, $this->andrea)->create();
        $staffChannel = 'private-staff.'.$this->andrea->slug;
        $this->assertContains($staffChannel, collect((new WorkspaceUpdated($order->id, 'order'))->broadcastOn())->pluck('name')->all());
        $this->assertNotContains($staffChannel, collect((new WorkspaceUpdated($order->id, 'messages'))->broadcastOn())->pluck('name')->all());
        Event::fake([WorkspaceUpdated::class]);

        $this->bulk([$order->slug => $order->version], $this->angelo)->assertSessionHasNoErrors();

        Event::assertDispatched(WorkspaceUpdated::class, function (WorkspaceUpdated $event) use ($order, $staffChannel): bool {
            $channels = collect($event->broadcastOn())->pluck('name');

            return $event->orderId === $order->id && $event->kind === 'logistics'
                && $channels->contains($staffChannel) && $channels->contains('private-staff.'.$this->angelo->slug)
                && ! array_key_exists('order_slug', $event->broadcastWith());
        });
    }

    public function test_bulk_assignment_rejects_inactive_riders_empty_selections_and_too_many_orders(): void
    {
        $order = Order::factory()->inWarehouse($this->andrea)->create();
        $inactive = User::factory()->create(['is_active' => false]);
        $this->bulk([$order->slug => 1], $inactive)->assertSessionHasErrors('rider_id');
        $this->bulk([$order->slug => 1], null)->assertSessionHasErrors('rider_id');
        $this->bulk([], $this->angelo)->assertSessionHasErrors('orders');
        $this->bulk(array_fill(0, AssignOrderRider::BulkLimit + 1, 1), $this->angelo)->assertSessionHasErrors('orders');
        $this->assertNull($order->fresh()->delivery_rider_id);
        $this->bulk([$order->slug => 1], $this->admin)->assertSessionHasNoErrors();
        $this->assertSame($this->admin->id, $order->fresh()->delivery_rider_id);
    }

    public function test_query_count_does_not_grow_with_the_number_of_parcels(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        Order::factory()->count(2)->inWarehouse($this->andrea, $this->angelo)->create();
        $small = $count();
        Order::factory()->count(18)->inWarehouse($this->andrea, $this->angelo)->create();
        $this->assertLessThanOrEqual($small + 1, $count());
    }
}
