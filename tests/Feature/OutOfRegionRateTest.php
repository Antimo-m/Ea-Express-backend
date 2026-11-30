<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ShippingRate;
use App\Models\User;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** «Fuori regione» è una sola tariffa, valida per ogni destinazione fuori dalla Campania. */
class OutOfRegionRateTest extends TestCase
{
    use RefreshDatabase;

    private const string Api = '/api/v1/customer';

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = User::factory()->create(['role' => UserRole::Customer, 'sender_type' => 'private']);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return [...['shipping_type' => 'external', 'delivery_province' => 'Torino', 'delivery_region' => 'Piemonte',
            'recipient_name' => 'Destinatario prova', 'recipient_phone' => '+393331234567',
            'pickup_address' => 'Via Prova', 'pickup_street_number' => '1', 'pickup_postal_code' => '80121', 'pickup_city' => 'Napoli',
            'delivery_address' => 'Via Test', 'delivery_street_number' => '2', 'delivery_postal_code' => '10121', 'delivery_city' => 'Torino',
            'pickup_date' => now('Europe/Rome')->addDay()->toDateString(), 'pickup_from' => '09:00', 'pickup_to' => '12:00',
            'parcel_count' => 1, 'parcel_value' => '100', 'category' => 'custom', 'content_description' => 'Libri', 'package_type' => 'standard', 'urgency' => 'standard'], ...$overrides];
    }

    private function quote(array $query)
    {
        return $this->actingAs($this->customer, 'customer')->getJson(self::Api.'/rates/quote?'.http_build_query($query))->assertOk();
    }

    public function test_admin_creates_the_single_rate_from_the_price_list_without_a_municipality(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $data = ['shipping_type' => 'external', 'price' => '7', 'active' => true];

        $this->actingAs($admin)->postJson(route('rates.store'), [...$data, 'city' => 'Torino', 'postal_code' => '10121', 'zone' => 'Centro'])->assertCreated()
            ->assertJsonPath('data.city', 'Fuori regione')->assertJsonPath('data.is_default', true)->assertJsonPath('data.postal_codes', null)->assertJsonPath('data.zone', null);
        $this->postJson(route('rates.store'), $data)->assertUnprocessable()->assertJsonValidationErrors(['shipping_type' => 'esiste già']);
        $this->assertSame(1, ShippingRate::count());
        $this->get(route('rates.index'))->assertOk()->assertSee('Tutta Italia, esclusa la Campania');

        foreach ([['Torino', '10121'], ['Milano', '20121'], ['Palermo', '90133'], ['Asti', '14100']] as [$city, $postalCode]) {
            $this->quote(['shipping_type' => 'external', 'city' => $city, 'postal_code' => $postalCode])->assertJsonPath('price_cents', 700);
        }
    }

    public function test_the_rate_can_be_created_again_only_after_the_previous_one_is_archived(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $first = $this->actingAs($admin)->postJson(route('rates.store'), ['shipping_type' => 'external', 'price' => '7', 'active' => true])->assertCreated()->json('data.slug');
        $revised = $this->postJson('/rates/'.$first, ['shipping_type' => 'external', 'price' => '9', 'active' => true])->assertCreated()->assertJsonPath('data.city', 'Fuori regione')->json('data.slug');
        $this->patchJson('/rates/'.$revised.'/state', ['active' => false])->assertOk();
        $this->postJson(route('rates.store'), ['shipping_type' => 'external', 'price' => '8', 'active' => true])->assertUnprocessable();

        $current = ShippingRate::whereDoesntHave('successor')->sole();
        $this->deleteJson('/rates/'.$current->slug)->assertSuccessful();

        $this->postJson(route('rates.store'), ['shipping_type' => 'external', 'price' => '8', 'active' => true])->assertCreated()->assertJsonPath('data.price_cents', 800);
    }

    public function test_a_regional_rate_still_needs_its_municipality(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->postJson(route('rates.store'), ['shipping_type' => 'regional', 'price' => '7', 'active' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('city');
    }

    /** @return array<string, array{string, string, string, string, string, string}> */
    public static function mismatches(): array
    {
        return [
            'Campania come fuori regione' => ['external', 'Caserta', '81100', 'Caserta', 'Campania', 'Caserta è in Campania: scegli la spedizione «Regionale».'],
            'Piemonte come regionale' => ['regional', 'Torino', '10121', 'Torino', 'Piemonte', 'Torino è fuori dalla Campania: scegli la spedizione «Fuori regione».'],
        ];
    }

    #[DataProvider('mismatches')]
    public function test_the_service_must_match_the_region_of_the_destination(string $service, string $city, string $postalCode, string $province, string $region, string $message): void
    {
        ShippingRate::factory()->create(['shipping_type' => 'external', 'is_default' => true, 'city' => 'Fuori regione', 'city_key' => 'fuori regione', 'price_cents' => 700]);
        ShippingRate::factory()->create(['city' => $city, 'city_key' => mb_strtolower($city), 'price_cents' => 400]);

        $this->quote(['shipping_type' => $service, 'city' => $city, 'postal_code' => $postalCode])
            ->assertJsonPath('available', false)->assertJsonPath('price_cents', null)->assertJsonPath('territory_valid', true)->assertJsonPath('reason', $message);
        $payload = $this->payload(['shipping_type' => $service, 'delivery_city' => $city, 'delivery_postal_code' => $postalCode, 'delivery_province' => $province, 'delivery_region' => $region]);
        $this->postJson(self::Api.'/orders/checkout', $payload)->assertUnprocessable()->assertJsonValidationErrors(['shipping_type' => $message]);
        $this->assertSame(0, Order::count());
    }

    public function test_an_omitted_service_counts_as_regional(): void
    {
        $payload = $this->payload();
        unset($payload['shipping_type']);

        $this->actingAs($this->customer, 'customer')->postJson(self::Api.'/orders/checkout', $payload)->assertUnprocessable()->assertJsonValidationErrors('shipping_type');
    }

    public function test_existing_requests_keep_their_saved_price_and_stay_editable(): void
    {
        $this->freezeTime();
        ShippingRate::factory()->create(['city' => 'Caserta', 'city_key' => 'caserta', 'price_cents' => 400]);
        $destination = ['shipping_type' => 'external', 'delivery_city' => 'Caserta', 'delivery_postal_code' => '81100', 'delivery_province' => 'Caserta', 'delivery_region' => 'Campania', 'delivery_address' => 'Via Test', 'delivery_zone' => null, 'parcel_count' => 1];
        $order = Order::factory()->create([...$destination, 'customer_id' => $this->customer->id, 'created_by' => $this->customer->id, 'pricing_version' => 1, 'quoted_price_cents' => 700, 'price_cents' => 700, 'price_state' => 'agreed', 'carrier_cost_cents' => 0, 'rate_snapshot' => ['available' => true], 'weight_kg' => null, 'max_dimension_cm' => null, 'packages' => null]);

        $this->actingAs($this->customer, 'customer')->postJson(self::Api.'/orders/'.$order->slug.'/checkout', [...$this->payload($destination), 'version' => $order->version])
            ->assertOk()->assertJsonPath('shipping_price_cents', 700);
        $this->postJson(self::Api.'/orders/'.$order->slug.'/checkout', [...$this->payload([...$destination, 'delivery_city' => 'Aversa', 'delivery_postal_code' => '81031']), 'version' => $order->version])
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_type');
    }

    public function test_a_generic_postal_code_is_explained_and_the_valid_ones_are_offered(): void
    {
        $turin = $this->quote(['shipping_type' => 'external', 'city' => 'Torino', 'postal_code' => '10100', 'province' => 'Torino', 'region' => 'Piemonte'])
            ->assertJsonPath('territory_valid', false)->assertJsonPath('reason', '10100 non è più in uso a Torino: scegli il CAP della via di consegna.')->json('postal_code_options');
        $this->assertCount(33, $turin);
        $this->assertContains('10121', $turin);
        $this->assertNotContains('10100', $turin);

        $this->quote(['shipping_type' => 'external', 'city' => 'Torino'])->assertJsonPath('postal_code_options', $turin);
        $this->quote(['shipping_type' => 'external', 'city' => 'Torino', 'postal_code' => '20121'])->assertJsonPath('reason', 'Il CAP inserito non corrisponde al Comune di consegna selezionato. Verifica il CAP e riprova.')->assertJsonPath('postal_code_options', $turin);
        $this->quote(['shipping_type' => 'regional', 'city' => 'Napoli', 'postal_code' => '80100'])->assertJsonPath('reason', '80100 non è più in uso a Napoli: scegli il CAP della via di consegna.');
        $this->quote(['shipping_type' => 'external', 'city' => 'Samone', 'postal_code' => '10100'])->assertJsonPath('postal_code_options', []);
        $this->quote(['shipping_type' => 'external', 'city' => 'Torino', 'postal_code' => '10121'])->assertJsonMissingPath('postal_code_options');
    }

    public function test_municipalities_whose_real_postal_code_ends_with_two_zeros_are_accepted(): void
    {
        foreach ([['regional', 'Caserta', '81100'], ['regional', 'Avellino', '83100'], ['regional', 'Benevento', '82100'], ['external', 'Asti', '14100']] as [$service, $city, $postalCode]) {
            $this->quote(['shipping_type' => $service, 'city' => $city, 'postal_code' => $postalCode])->assertJsonPath('territory_valid', true);
        }
    }

    public function test_a_missing_rate_is_declared_instead_of_asking_for_measurements(): void
    {
        $this->quote(['shipping_type' => 'external', 'city' => 'Torino', 'postal_code' => '10121'])
            ->assertJsonPath('available', false)->assertJsonPath('reason', 'La tariffa fuori regione non è ancora disponibile. Contatta EA-Express.');
    }
}
