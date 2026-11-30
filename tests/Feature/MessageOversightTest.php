<?php

namespace Tests\Feature;

use App\Actions\NotifyOrderParticipants;
use App\Events\WorkspaceUpdated;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MessageOversightTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $rider;

    private User $otherRider;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-22 10:00', 'Europe/Rome'));
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Anna Admin']);
        $this->rider = User::factory()->create(['role' => UserRole::Rider, 'name' => 'Mario Rossi']);
        $this->otherRider = User::factory()->create(['role' => UserRole::Rider, 'name' => 'Luca Bianchi']);
        $customer = User::factory()->create(['role' => UserRole::Customer]);
        $this->order = Order::factory()->create(['customer_id' => $customer->id, 'rider_id' => $this->rider->id, 'status' => OrderStatus::Accepted, 'store_name' => 'Boutique Aurora']);
        $this->message($this->order, null, 'Il pacco è pronto?', '2026-11-22 09:00');
        $this->message($this->order, $this->rider, 'Arrivo tra dieci minuti', '2026-11-22 09:20');
        $this->message($this->order, $this->admin, 'Confermo il ritiro', '2026-11-22 09:25');
        $this->message($this->order, null, 'Perfetto, vi aspetto', '2026-11-22 09:40');
    }

    private function message(Order $order, ?User $author, string $body, string $at): OrderMessage
    {
        $message = OrderMessage::factory()->for($order)->create(['body' => $body]);
        $message->forceFill(['user_id' => $author?->id, 'created_at' => Carbon::parse($at, 'Europe/Rome')->utc()])->save();

        return $message;
    }

    public function test_admin_sees_who_wrote_and_the_conversation_summary(): void
    {
        $this->actingAs($this->admin)->get(route('messages.show', $this->order))->assertOk()
            ->assertSeeInOrder(['Rider assegnato', 'Mario Rossi'])
            ->assertSee('Mario Rossi<span class="message-author-role">Rider assegnato</span>', false)
            ->assertSee('Anna Admin<span class="message-author-role">Admin</span>', false)
            ->assertSeeInOrder(['<strong>1</strong> dal rider', '<strong>2</strong> dal cliente', '<strong>1</strong> dall’admin'], false)
            ->assertSee('Risposta media <strong>20 min</strong>', false)
            ->assertSee('Ultimo del rider <strong>22/11 09:20</strong>', false)
            ->assertSee('Cliente in attesa da')
            ->assertSee('inbox-rider-chip', false);
    }

    public function test_admin_json_includes_authors_for_live_updates(): void
    {
        $this->actingAs($this->admin)->getJson(route('messages.show', $this->order))->assertOk()
            ->assertJsonPath('data.0.author', null)
            ->assertJsonPath('data.1.author', ['name' => 'Anna Admin', 'role' => 'Admin', 'assigned' => false])
            ->assertJsonPath('data.2.author', ['name' => 'Mario Rossi', 'role' => 'Rider', 'assigned' => true]);
    }

    public function test_riders_keep_the_neutral_view_without_names_or_summary(): void
    {
        $this->actingAs($this->rider)->get(route('messages.show', $this->order))->assertOk()
            ->assertDontSee('inbox-oversight', false)->assertDontSee('message-author-role', false)->assertDontSee('inbox-rider-filter', false)->assertSee('EA-Express');
        $this->actingAs($this->rider)->getJson(route('messages.show', $this->order))->assertOk()->assertJsonMissingPath('data.0.author');
    }

    public function test_admin_filters_conversations_by_rider(): void
    {
        $other = Order::factory()->create(['rider_id' => $this->otherRider->id, 'status' => OrderStatus::Accepted, 'store_name' => 'Ferramenta Sole']);
        $this->message($other, null, 'Domanda per Luca', '2026-11-22 09:50');
        $unassigned = Order::factory()->create(['rider_id' => null, 'status' => OrderStatus::Received, 'store_name' => 'Fiori Lina']);
        $this->message($unassigned, null, 'Senza rider', '2026-11-22 09:55');

        $this->actingAs($this->admin)->get(route('messages.index', ['rider' => $this->otherRider->slug]))->assertOk()
            ->assertSee('Ferramenta Sole')->assertDontSee('Boutique Aurora')->assertDontSee('Fiori Lina')
            ->assertSee('<option value="'.$this->otherRider->slug.'" selected>', false);
        $this->actingAs($this->admin)->get(route('messages.index', ['rider' => 'none']))->assertOk()
            ->assertSee('Fiori Lina')->assertDontSee('Ferramenta Sole')->assertSee('Senza rider');
        $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()
            ->assertSee('Ferramenta Sole')->assertSee('Boutique Aurora')->assertSee('Fiori Lina');
        $this->actingAs($this->rider)->get(route('messages.index', ['rider' => $this->otherRider->slug]))->assertOk()
            ->assertSee('Boutique Aurora')->assertDontSee('Ferramenta Sole');
    }

    public function test_admin_reads_a_rider_conversation_without_writing_or_leaving_receipts(): void
    {
        Event::fake([WorkspaceUpdated::class]);
        $before = $this->order->messages()->orderBy('id')->get(['id', 'delivered_at', 'read_at', 'updated_at'])->toArray();
        $incoming = $this->order->messages()->whereNull('user_id')->pluck('slug')->all();

        $this->actingAs($this->admin)->get(route('messages.show', $this->order))->assertOk()->assertSee('Perfetto, vi aspetto')
            ->assertSee('Sola lettura')->assertSee('Risponde Mario Rossi')->assertDontSee('message-composer', false)->assertDontSee('Rispondi tu');
        $this->getJson(route('messages.show', $this->order))->assertOk();
        $this->patchJson(route('messages.read', $this->order), ['state' => 'delivered', 'ids' => $incoming])->assertOk();
        $this->patchJson(route('messages.read', $this->order), ['state' => 'read', 'ids' => $incoming])->assertOk();
        $this->patch(route('messages.read', $this->order))->assertRedirect();
        $this->postJson(route('messages.store', $this->order), ['body' => 'Intervento dell’admin'])->assertConflict()->assertJsonPath('message', 'Questa chat è seguita dal Rider assegnato: puoi solo leggerla.');
        $this->post(route('messages.share', $this->order), ['action' => 'renew'])->assertConflict();

        $this->assertSame($before, $this->order->messages()->orderBy('id')->get(['id', 'delivered_at', 'read_at', 'updated_at'])->toArray());
        $this->assertNull($this->order->fresh()->conversation_token);
        Event::assertNotDispatched(WorkspaceUpdated::class);

        $this->actingAs($this->rider)->get(route('messages.show', $this->order))->assertOk()->assertSee('message-composer', false)->assertDontSee('Sola lettura');
        $this->patchJson(route('messages.read', $this->order), ['state' => 'read', 'ids' => $incoming])->assertOk();
        $this->assertSame(0, $this->order->messages()->whereNull('user_id')->whereNull('read_at')->count());
    }

    public function test_a_read_only_conversation_left_open_never_suspends_the_admin(): void
    {
        $this->actingAs($this->admin);
        for ($attempt = 0; $attempt <= (int) config('auth_security.access.attempts'); $attempt++) {
            $this->patchJson(route('messages.read', $this->order))->assertOk();
            $this->postJson(route('messages.store', $this->order), ['body' => 'Messaggio'])->assertConflict();
        }

        $this->get(route('messages.index'))->assertOk();
    }

    /** @return array<string, array{callable(self): array<string, mixed>, bool}> */
    public static function adminConversations(): array
    {
        return [
            'nessun Rider' => [fn (self $test): array => ['rider_id' => null, 'status' => OrderStatus::Received], true],
            'admin Rider unico' => [fn (self $test): array => ['rider_id' => $test->admin->id], true],
            'admin Rider di ritiro' => [fn (self $test): array => ['logistics_version' => 1, 'pickup_rider_id' => $test->admin->id, 'delivery_rider_id' => $test->rider->id, 'rider_id' => $test->rider->id], true],
            'admin Rider di spedizione' => [fn (self $test): array => ['logistics_version' => 1, 'pickup_rider_id' => $test->rider->id, 'delivery_rider_id' => $test->admin->id, 'rider_id' => $test->rider->id], true],
            'pacco in attesa della presa in carico' => [fn (self $test): array => ['logistics_version' => 1, 'pickup_rider_id' => $test->rider->id, 'delivery_rider_id' => $test->otherRider->id, 'rider_id' => null], true],
            'Rider disattivato' => [fn (self $test): array => ['rider_id' => User::factory()->create(['is_active' => false])->id], true],
            'altri Rider' => [fn (self $test): array => ['logistics_version' => 1, 'pickup_rider_id' => $test->rider->id, 'delivery_rider_id' => $test->otherRider->id, 'rider_id' => $test->otherRider->id], false],
        ];
    }

    #[DataProvider('adminConversations')]
    public function test_admin_replies_only_as_rider_or_when_no_rider_can(callable $attributes, bool $replies): void
    {
        $order = Order::factory()->create(['status' => OrderStatus::Accepted, ...$attributes($this)]);
        $question = $this->message($order, null, 'A che ora arrivate?', '2026-11-22 09:30');

        $page = $this->actingAs($this->admin)->get(route('messages.show', $order))->assertOk();
        $replies ? $page->assertSee('message-composer', false)->assertSee('Rispondi tu')->assertDontSee('Sola lettura') : $page->assertDontSee('message-composer', false)->assertSee('Sola lettura');
        $this->postJson(route('messages.store', $order), ['body' => 'Alle undici'])->assertStatus($replies ? 201 : 409);
        $this->patchJson(route('messages.read', $order), ['state' => 'read', 'ids' => [$question->slug]])->assertOk();

        $this->assertSame($replies, $order->messages()->where('user_id', $this->admin->id)->exists());
        $this->assertSame($replies, $question->fresh()->read_at !== null);
    }

    public function test_customer_messages_notify_the_admin_only_when_no_rider_can_reply(): void
    {
        $notify = app(NotifyOrderParticipants::class);
        $abandoned = Order::factory()->create(['rider_id' => User::factory()->create(['is_active' => false])->id, 'status' => OrderStatus::Accepted]);

        $notify->handle($this->order, 'Nuovo messaggio dal cliente', null, true);
        $this->assertSame([0, 1], [$this->admin->notifications()->count(), $this->rider->notifications()->count()]);
        $notify->handle($abandoned, 'Nuovo messaggio dal cliente', null, true);
        $this->assertSame([1, 1], [$this->admin->notifications()->count(), $this->rider->notifications()->count()]);
    }

    public function test_a_delivery_rider_waiting_for_the_parcel_is_told_when_writing_becomes_possible(): void
    {
        $order = Order::factory()->inWarehouse($this->rider, $this->otherRider)->create();

        $this->actingAs($this->otherRider)->get(route('messages.show', $order))->assertOk()
            ->assertSee('Potrai scrivere al cliente quando avrai preso in carico il pacco.')->assertDontSee('message-composer', false)->assertDontSee('Sola lettura');
        $this->postJson(route('messages.store', $order), ['body' => 'Anticipo'])->assertForbidden();
    }
}
