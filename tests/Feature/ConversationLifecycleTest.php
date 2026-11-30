<?php

namespace Tests\Feature;

use App\Events\WorkspaceUpdated;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Conversazioni visibili solo dopo il primo messaggio e chiuse, in sola lettura, alla consegna. */
class ConversationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private string $api = '/api/v1/customer';

    private User $admin;

    private User $rider;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-30 10:00', 'Europe/Rome'));
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->rider = User::factory()->create(['role' => UserRole::Rider]);
        $this->customer = User::factory()->create(['role' => UserRole::Customer]);
    }

    private function order(OrderStatus $status, array $attributes = []): Order
    {
        return Order::factory()->create(['customer_id' => $this->customer->id, 'rider_id' => $this->rider->id, 'status' => $status, ...$attributes]);
    }

    private function message(Order $order, ?User $author, string $body, string $at): OrderMessage
    {
        $message = OrderMessage::factory()->for($order)->create(['body' => $body]);
        $message->forceFill(['user_id' => $author?->id, 'created_at' => Carbon::parse($at, 'Europe/Rome')->utc()])->save();

        return $message;
    }

    public function test_orders_without_messages_never_appear_and_the_first_message_opens_the_conversation(): void
    {
        $silent = $this->order(OrderStatus::Accepted, ['store_name' => 'Ordine silenzioso']);
        $order = $this->order(OrderStatus::OutForDelivery, ['store_name' => 'Ordine con chat']);

        $this->actingAs($this->customer, 'customer')->getJson($this->api.'/conversations')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->actingAs($this->rider)->get(route('messages.index'))->assertOk()->assertDontSee($silent->reference)->assertDontSee($order->reference);
        $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()->assertDontSee($silent->reference);

        // Il primo messaggio può partire da chiunque: qui lo scrive il Rider dal dettaglio dell'ordine.
        $this->actingAs($this->rider)->postJson(route('messages.store', $order), ['body' => 'Sono in zona'])->assertCreated();

        $this->actingAs($this->customer, 'customer')->getJson($this->api.'/conversations')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', $order->slug)
            ->assertJsonPath('data.0.messages_count', 1)->assertJsonPath('data.0.unread_messages_count', 1)
            ->assertJsonPath('data.0.messages_closed', false)->assertJsonPath('data.0.last_message.body', 'Sono in zona')
            ->assertJsonPath('data.0.last_message.sender', 'team');
        $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()->assertSee($order->reference)->assertDontSee($silent->reference);
        $this->actingAs($this->rider)->get(route('messages.index'))->assertOk()->assertSee($order->reference);
    }

    public function test_customer_conversations_follow_the_latest_message_with_filters_counts_and_isolation(): void
    {
        $older = $this->order(OrderStatus::Accepted);
        $newer = $this->order(OrderStatus::InTransit);
        $closed = $this->order(OrderStatus::Delivered);
        $foreign = Order::factory()->create(['customer_id' => User::factory()->create(['role' => UserRole::Customer])->id, 'rider_id' => $this->rider->id, 'status' => OrderStatus::Accepted]);
        $this->message($older, null, 'Prima domanda', '2026-11-30 08:00');
        $this->message($newer, $this->rider, 'Partito', '2026-11-30 08:30');
        $this->message($closed, $this->rider, 'Consegnato in portineria', '2026-11-30 09:00');
        // Una risposta recente riporta in cima la conversazione più vecchia.
        $this->message($older, $this->rider, 'Arrivo dopo pranzo', '2026-11-30 09:30');
        $this->message($foreign, null, 'Non deve comparire', '2026-11-30 09:45');

        $this->actingAs($this->customer, 'customer');
        $this->getJson($this->api.'/conversations')->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.*.slug', [$older->slug, $closed->slug, $newer->slug])
            ->assertJsonPath('data.0.messages_count', 2)->assertJsonPath('data.0.unread_messages_count', 1)
            ->assertJsonPath('data.1.messages_closed', true);
        $this->getJson($this->api.'/conversations?filter=closed')->assertJsonPath('data.*.slug', [$closed->slug]);
        $this->getJson($this->api.'/conversations?filter=open')->assertJsonPath('data.*.slug', [$older->slug, $newer->slug]);
        $this->getJson($this->api.'/conversations?q='.$newer->reference)->assertJsonPath('data.*.slug', [$newer->slug]);
        $this->getJson($this->api.'/conversations?filter=unknown')->assertUnprocessable();

        // Letti i messaggi, il contatore si azzera e il filtro «Da leggere» non la mostra più.
        $this->patchJson($this->api.'/orders/'.$older->slug.'/messages/read', ['ids' => $older->messages()->whereNotNull('user_id')->get()->pluck('slug')->all(), 'state' => 'read'])->assertOk();
        $this->getJson($this->api.'/conversations?filter=unread')->assertJsonPath('data.*.slug', [$closed->slug, $newer->slug]);
        $this->getJson($this->api.'/orders/'.$foreign->slug.'/messages')->assertNotFound();
    }

    public function test_conversations_are_paginated_without_loading_every_order(): void
    {
        foreach (range(1, 14) as $index) {
            $this->message($this->order(OrderStatus::Accepted), $this->rider, "Messaggio {$index}", '2026-11-30 08:'.str_pad((string) $index, 2, '0', STR_PAD_LEFT));
        }
        Order::factory()->count(20)->create(['customer_id' => $this->customer->id, 'status' => OrderStatus::Accepted]);

        DB::enableQueryLog();
        $this->actingAs($this->customer, 'customer')->getJson($this->api.'/conversations?page=2')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 14)->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.last_message.body', 'Messaggio 2');
        // Pagina, conteggio, ordini mostrati e relazioni: il numero di query non cresce con gli ordini dell'account.
        $this->assertLessThanOrEqual(12, count(DB::getQueryLog()));
    }

    public function test_a_delivered_order_without_messages_never_becomes_a_conversation(): void
    {
        $order = $this->order(OrderStatus::Delivered);

        $this->actingAs($this->customer, 'customer')->getJson($this->api.'/conversations')->assertJsonCount(0, 'data');
        $this->getJson($this->api.'/orders/'.$order->slug)->assertJsonPath('data.messages_closed', true)->assertJsonPath('data.messages_count', 0);
        $this->getJson($this->api.'/orders/'.$order->slug.'/messages')->assertOk()->assertJsonPath('meta.closed', true)->assertJsonCount(0, 'data');
        $this->postJson($this->api.'/orders/'.$order->slug.'/messages', ['body' => 'Posso ancora scrivere?'])->assertConflict();

        $this->actingAs($this->rider)->postJson(route('messages.store', $order), ['body' => 'Nuova chat'])->assertConflict();
        $this->actingAs($this->admin)->postJson(route('messages.store', $order), ['body' => 'Nuova chat'])->assertConflict();
        // Aprendola direttamente, la chat vuota non entra nell'elenco e non offre il modulo di risposta.
        $this->get(route('messages.show', $order))->assertOk()->assertSee('Conversazione chiusa')
            ->assertDontSee('data-conversation-link="'.$order->slug.'"', false)->assertDontSee('class="message-composer"', false);
        $this->get(route('messages.index'))->assertDontSee($order->reference);
        $this->get(route('orders.show', $order))->assertOk()->assertDontSee(route('messages.show', $order));
        $this->assertDatabaseCount('order_messages', 0);
    }

    public function test_a_delivered_conversation_stays_readable_but_refuses_every_new_message(): void
    {
        Event::fake([WorkspaceUpdated::class]);
        $order = $this->order(OrderStatus::Delivered, ['conversation_token' => Str::random(64), 'conversation_expires_at' => now()->addDay()]);
        $customerMessage = $this->message($order, null, 'Grazie, ricevuto', '2026-11-30 09:00');
        $this->message($order, $this->rider, 'Buona giornata', '2026-11-30 09:05');

        $this->actingAs($this->customer, 'customer');
        $this->getJson($this->api.'/conversations')->assertJsonPath('data.0.slug', $order->slug)->assertJsonPath('data.0.messages_closed', true);
        $this->getJson($this->api.'/orders/'.$order->slug.'/messages')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.closed', true);
        $this->postJson($this->api.'/orders/'.$order->slug.'/messages', ['body' => 'Un\'ultima cosa'])->assertConflict()
            ->assertJsonPath('message', 'La spedizione è stata consegnata: la conversazione è chiusa e si può solo consultare.');

        $this->actingAs($this->rider)->get(route('messages.show', $order))->assertOk()->assertSee('Grazie, ricevuto')
            ->assertSee('Conversazione chiusa')->assertSee('data-receipts', false)->assertDontSee('class="message-composer"', false);
        $this->get(route('messages.index'))->assertSee('inbox-closed-chip', false);
        $this->postJson(route('messages.store', $order), ['body' => 'Ancora io'])->assertConflict();
        $this->post(route('messages.share', $order), ['action' => 'renew'])->assertStatus(409);
        // Le conferme di lettura funzionano anche a conversazione chiusa: il contatore non resta bloccato.
        $this->patchJson(route('messages.read', $order), ['ids' => [$customerMessage->slug], 'state' => 'read'])->assertOk();
        $this->assertNotNull($customerMessage->fresh()->read_at);

        $this->actingAs($this->admin)->get(route('messages.show', $order))->assertOk()->assertSee('Conversazione chiusa');
        $this->postJson(route('messages.store', $order), ['body' => 'Admin'])->assertConflict();

        $this->post('/logout');
        $this->get(route('conversation.show', $order->conversation_token))->assertOk()->assertSee('Conversazione chiusa')->assertDontSee(route('conversation.store', $order->conversation_token));
        $this->post(route('conversation.store', $order->conversation_token), ['body' => 'Dal link'])->assertSessionHasErrors('body');
        $this->actingAs($this->rider)->post(route('messages.share', $order), ['action' => 'revoke'])->assertSessionHasNoErrors();
        $this->assertNull($order->fresh()->conversation_token);

        $this->assertSame(2, $order->messages()->count());
        Event::assertNotDispatched(WorkspaceUpdated::class, fn (WorkspaceUpdated $event): bool => $event->kind === 'messages');
    }

    public function test_an_active_conversation_stays_writable_for_thirty_minutes_after_delivery_then_closes_for_everyone(): void
    {
        $order = $this->order(OrderStatus::OutForDelivery);
        $silent = $this->order(OrderStatus::OutForDelivery);
        $this->actingAs($this->customer, 'customer')->postJson($this->api.'/orders/'.$order->slug.'/messages', ['body' => 'Sono in negozio'])->assertCreated();
        $this->actingAs($this->rider)->postJson(route('messages.store', $order), ['body' => 'Arrivo'])->assertCreated();

        foreach ([$order, $silent] as $delivered) {
            $this->actingAs($this->rider)->patch(route('orders.update', $delivered), ['status' => 'delivered', 'version' => $delivered->fresh()->version])->assertSessionHasNoErrors();
        }
        $closesAt = now()->addMinutes(30)->toIso8601String();

        // Nei 30 minuti successivi la chat già avviata accetta gli ultimi chiarimenti, con l'orario di chiusura in vista.
        $this->postJson(route('messages.store', $order), ['body' => 'Lasciato in portineria'])->assertCreated();
        $this->get(route('messages.show', $order))->assertSee('puoi scrivere fino alle '.now('Europe/Rome')->addMinutes(30)->format('H:i'))->assertSee('class="message-composer"', false);
        $this->actingAs($this->customer, 'customer')->postJson($this->api.'/orders/'.$order->slug.'/messages', ['body' => 'Ricevuto, grazie'])->assertCreated();
        $this->getJson($this->api.'/orders/'.$order->slug.'/messages')->assertJsonPath('meta.closed', false)->assertJsonPath('meta.closes_at', $closesAt);
        $this->getJson($this->api.'/conversations?filter=open')->assertJsonPath('data.*.slug', [$order->slug])->assertJsonPath('data.0.messages_close_at', $closesAt);
        // Una spedizione consegnata senza messaggi non può aprire una conversazione, neppure nei 30 minuti.
        $this->postJson($this->api.'/orders/'.$silent->slug.'/messages', ['body' => 'Nuova chat'])->assertConflict();
        $this->actingAs($this->rider)->postJson(route('messages.store', $silent), ['body' => 'Nuova chat'])->assertConflict();

        $this->travel(30)->minutes();
        $this->postJson(route('messages.store', $order), ['body' => 'Dopo la chiusura'])->assertConflict();
        $this->get(route('messages.show', $order))->assertSee('Conversazione chiusa')->assertDontSee('class="message-composer"', false);
        $this->actingAs($this->customer, 'customer')->postJson($this->api.'/orders/'.$order->slug.'/messages', ['body' => 'Dopo la chiusura'])->assertConflict();
        $this->getJson($this->api.'/conversations')->assertJsonPath('data.0.messages_closed', true)->assertJsonPath('data.0.messages_count', 4)->assertJsonPath('data.0.messages_close_at', null);
        $this->getJson($this->api.'/conversations?filter=closed')->assertJsonPath('data.*.slug', [$order->slug]);
        $this->assertDatabaseMissing('order_messages', ['body' => 'Dopo la chiusura']);
        $this->assertDatabaseMissing('order_messages', ['body' => 'Nuova chat']);
    }

    public function test_visibility_rules_still_apply_to_the_shared_inbox(): void
    {
        $otherRider = User::factory()->create(['role' => UserRole::Rider]);
        $order = $this->order(OrderStatus::Accepted);
        $this->message($order, null, 'Messaggio riservato', '2026-11-30 09:00');

        $this->actingAs($otherRider)->get(route('messages.index'))->assertOk()->assertDontSee($order->reference);
        $this->get(route('messages.show', $order))->assertNotFound();
        $this->postJson(route('messages.store', $order), ['body' => 'Intrusione'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('messages.index', ['rider' => $otherRider->slug]))->assertOk()->assertDontSee($order->reference);
        $this->get(route('messages.index', ['rider' => $this->rider->slug]))->assertOk()->assertSee($order->reference);
        $outsider = User::factory()->create(['role' => UserRole::Customer]);
        $this->actingAs($outsider, 'customer')->getJson($this->api.'/conversations')->assertJsonCount(0, 'data');
        $this->postJson($this->api.'/orders/'.$order->slug.'/messages', ['body' => 'Intrusione'])->assertNotFound();
        $this->assertSame(1, $order->messages()->count());
    }

    public function test_sending_a_message_notifies_the_other_side_in_realtime(): void
    {
        Event::fake([WorkspaceUpdated::class]);
        $order = $this->order(OrderStatus::InTransit);

        $this->actingAs($this->customer, 'customer')->postJson($this->api.'/orders/'.$order->slug.'/messages', ['body' => 'Ci sei?'])->assertCreated();
        Event::assertDispatched(WorkspaceUpdated::class, fn (WorkspaceUpdated $event): bool => $event->kind === 'messages' && $event->orderId === $order->id);
        $channels = collect((new WorkspaceUpdated($order->id, 'messages'))->broadcastOn())->map->name->all();
        $this->assertEqualsCanonicalizing(['private-staff.'.$this->admin->slug, 'private-staff.'.$this->rider->slug, 'private-customer.'.$this->customer->slug], $channels);
        $this->assertSame(1, $this->rider->unreadNotifications()->count());
    }

    public function test_shipments_and_history_split_open_and_concluded_orders(): void
    {
        $active = $this->order(OrderStatus::OutForDelivery);
        $received = $this->order(OrderStatus::Received);
        $delivered = $this->order(OrderStatus::Delivered);
        $cancelled = $this->order(OrderStatus::Cancelled);
        $rejected = $this->order(OrderStatus::Rejected);

        $this->actingAs($this->customer, 'customer');
        $this->getJson($this->api.'/orders?section=active')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonMissing(['slug' => $delivered->slug])->assertJsonFragment(['slug' => $active->slug])->assertJsonFragment(['slug' => $received->slug]);
        $this->getJson($this->api.'/orders?section=history')->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonFragment(['slug' => $delivered->slug])->assertJsonFragment(['slug' => $cancelled->slug])->assertJsonFragment(['slug' => $rejected->slug]);
        $this->getJson($this->api.'/orders?section=history&status=delivered')->assertJsonPath('meta.total', 1);
        $this->getJson($this->api.'/orders?section=archivio')->assertUnprocessable();
        // Senza sezione l'elenco resta quello di prima (etichette, statistiche e integrazioni esistenti).
        $this->getJson($this->api.'/orders')->assertJsonPath('meta.total', 5);

        // Un ordine che si conclude passa dalle Spedizioni allo Storico.
        $active->forceFill(['status' => OrderStatus::Delivered])->save();
        $this->getJson($this->api.'/orders?section=active')->assertJsonPath('meta.total', 1);
        $this->getJson($this->api.'/orders?section=history')->assertJsonPath('meta.total', 4);
    }
}
