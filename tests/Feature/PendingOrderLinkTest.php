<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PendingAccount;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Sospeso collegato a una spedizione: codice visibile EA-…, messaggi per ogni regola, «Crea sospeso» dal Bilancio. */
class PendingOrderLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-12 12:00', 'Europe/Rome'));
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    }

    /** @param array<string, mixed> $attributes */
    private function delivery(array $attributes = []): Order
    {
        return Order::factory()->create(['customer_id' => User::factory()->create(['role' => UserRole::Customer])->id, 'status' => OrderStatus::Delivered, 'delivered_at' => Carbon::parse('2026-11-27 15:00', 'Europe/Rome'), 'shipping_type' => 'regional', 'price_cents' => 1000, ...$attributes]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Order $order, array $overrides = []): array
    {
        return ['customer_id' => $order->customer->slug, 'order_id' => $order->reference, 'subject' => 'Spedizione', 'direction' => 'incoming', 'description' => 'Residuo da incassare', 'amount' => '10', 'occurred_on' => '2026-12-12', ...$overrides];
    }

    public function test_visible_code_written_in_lowercase_with_spaces_links_the_pending_account_to_the_delivery(): void
    {
        $order = $this->delivery();
        $typed = ' '.strtolower(substr($order->reference, 0, 12)).' '.strtolower(substr($order->reference, 12)).' ';

        $response = $this->postJson('/pending', $this->payload($order, ['order_id' => $typed]));

        $response->assertOk()->assertJson(['message' => 'Sospeso registrato.']);
        $this->assertDatabaseHas('pending_accounts', ['order_id' => $order->id, 'customer_id' => $order->customer_id, 'direction' => 'incoming', 'amount_cents' => 1000, 'state' => 'open']);
    }

    public function test_internal_identifier_still_links_the_pending_account(): void
    {
        $order = $this->delivery();

        $response = $this->postJson('/pending', $this->payload($order, ['order_id' => strtoupper($order->slug)]));

        $response->assertOk();
        $this->assertDatabaseHas('pending_accounts', ['order_id' => $order->id, 'amount_cents' => 1000]);
    }

    public function test_text_that_is_not_a_shipment_code_is_rejected_with_an_example(): void
    {
        $order = $this->delivery();

        $response = $this->postJson('/pending', $this->payload($order, ['order_id' => 'ordine 15']));

        $response->assertUnprocessable()->assertJsonValidationErrors(['order_id' => 'Inserisci il codice della spedizione, ad esempio EA-01M885W2P4N4EK4YD6BSGQVRYQ.']);
        $this->assertDatabaseCount('pending_accounts', 0);
    }

    public function test_unknown_shipment_code_is_rejected(): void
    {
        $order = $this->delivery();

        $response = $this->postJson('/pending', $this->payload($order, ['order_id' => 'ea-01m885w2p4n4ek4yd6bsgqvryq']));

        $response->assertUnprocessable()->assertJsonValidationErrors(['order_id' => 'Nessuna spedizione corrisponde al codice EA-01M885W2P4N4EK4YD6BSGQVRYQ.']);
        $this->assertDatabaseCount('pending_accounts', 0);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, string, string}> */
    public static function brokenLinkingRules(): array
    {
        return [
            'spedizione non consegnata' => [['status' => OrderStatus::PickedUp, 'delivered_at' => null], [], 'order_id', 'La spedizione :ref non è ancora consegnata (stato: Pacco ritirato). Il sospeso si collega solo a una consegna effettuata e non incassata.'],
            'incasso stornato' => [['receipt_voided_at' => '2026-12-11 10:00:00'], [], 'order_id', 'L’incasso della spedizione :ref è stornato: ripristinalo dal Bilancio prima di creare un sospeso.'],
            'già incassata' => [['paid_at' => '2026-12-11 10:00:00'], [], 'order_id', 'La spedizione :ref risulta già incassata: non c’è un residuo da seguire.'],
            'direzione in uscita' => [[], ['direction' => 'outgoing'], 'direction', 'Un sospeso collegato a una spedizione è sempre in entrata: è il cliente a dover pagare la tariffa.'],
            'importo diverso dal residuo' => [[], ['amount' => '4'], 'amount', 'L’importo deve essere il residuo esatto della spedizione :ref: € 10,00.'],
            'margine al posto della tariffa fuori regione' => [['shipping_type' => 'external', 'price_cents' => 1200, 'carrier_cost_cents' => 700], ['amount' => '5'], 'amount', 'L’importo deve essere il residuo esatto della spedizione :ref: € 12,00. Per le spedizioni fuori regione è la tariffa pagata dal cliente, non il margine EA-Express.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('brokenLinkingRules')]
    public function test_delivery_that_breaks_a_linking_rule_is_rejected_with_its_own_message(array $attributes, array $overrides, string $field, string $message): void
    {
        $order = $this->delivery($attributes);

        $response = $this->postJson('/pending', $this->payload($order, $overrides));

        $response->assertUnprocessable()->assertJsonValidationErrors([$field => str_replace(':ref', $order->reference, $message)]);
        $this->assertDatabaseCount('pending_accounts', 0);
    }

    public function test_delivery_without_tariff_returns_409(): void
    {
        $order = $this->delivery(['price_cents' => null]);

        $response = $this->postJson('/pending', $this->payload($order));

        $response->assertConflict()->assertJson(['message' => 'Prezzo della spedizione non valido.']);
        $this->assertDatabaseCount('pending_accounts', 0);
    }

    public function test_customer_who_does_not_own_the_delivery_is_rejected(): void
    {
        $order = $this->delivery();
        $other = User::factory()->create(['role' => UserRole::Customer]);

        $response = $this->postJson('/pending', $this->payload($order, ['customer_id' => $other->slug]));

        $response->assertUnprocessable()->assertJsonValidationErrors(['customer_id' => 'Il cliente scelto non corrisponde alla spedizione '.$order->reference.'.']);
        $this->assertDatabaseCount('pending_accounts', 0);
    }

    public function test_second_pending_account_for_the_same_delivery_returns_409(): void
    {
        $order = $this->delivery();
        $this->postJson('/pending', $this->payload($order))->assertOk();

        $response = $this->postJson('/pending', $this->payload($order));

        $response->assertConflict()->assertJson(['message' => 'Esiste già un sospeso per questa spedizione.']);
        $this->assertDatabaseCount('pending_accounts', 1);
    }

    public function test_pending_page_opens_the_form_prefilled_from_a_delivery_code(): void
    {
        $order = $this->delivery(['shipping_type' => 'external', 'price_cents' => 1200, 'carrier_cost_cents' => 700]);

        $response = $this->get('/pending?order='.strtolower($order->reference));

        $response->assertSee('data-dialog-initial="true"', false)
            ->assertSee('<option value="'.$order->customer->slug.'" selected', false)
            ->assertSee('value="12.00"', false)
            ->assertSee('value="'.$order->reference.'"', false)
            ->assertSee('value="Spedizione '.$order->reference.'"', false)
            ->assertSee('Residuo della tariffa della spedizione '.$order->reference.' consegnata il 27/11/2026.');
    }

    public function test_pending_page_does_not_open_the_form_for_an_unknown_code(): void
    {
        $response = $this->get('/pending?order=EA-01M885W2P4N4EK4YD6BSGQVRYQ');

        $response->assertOk()->assertDontSee('data-dialog-initial="true"', false);
    }

    public function test_pending_page_does_not_reopen_the_form_for_a_delivery_that_already_has_its_pending_account(): void
    {
        $order = $this->delivery();
        $this->postJson('/pending', $this->payload($order))->assertOk();

        $response = $this->get('/pending?order='.$order->reference);

        $response->assertOk()->assertDontSee('data-dialog-initial="true"', false);
    }

    public function test_balance_row_offers_create_pending_only_for_an_unpaid_delivery_without_pending_account(): void
    {
        $unpaid = $this->delivery();
        $paid = $this->delivery(['paid_at' => '2026-12-01 10:00:00']);
        $followed = $this->delivery();
        PendingAccount::factory()->create(['customer_id' => $followed->customer_id, 'order_id' => $followed->id, 'amount_cents' => 1000]);

        $response = $this->get('/balance?period=year&year=2026');

        $response->assertSee('href="'.route('pending.index', ['order' => $unpaid->reference]).'" data-create-pending="'.$unpaid->reference.'"', false)
            ->assertDontSee('data-create-pending="'.$paid->reference.'"', false)
            ->assertDontSee('data-create-pending="'.$followed->reference.'"', false);
    }
}
