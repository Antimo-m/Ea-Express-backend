<?php

namespace Tests\Feature;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\FeedbackReportRequest;
use App\Http\Requests\ShippingRateRequest;
use App\Models\ShippingRate;
use App\Models\User;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regressioni per gli avvisi di sicurezza di laravel/framework corretti tra 13.43.0 e 13.45.0 che toccano
 * regole usate davvero da EA-Express. Le regole vengono lette dalle FormRequest dell'applicazione, non copiate:
 * se una regola cambia, il test continua a controllare quella in uso.
 */
class FrameworkSecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    /** Limite generoso: le versioni vulnerabili impiegano secondi o esauriscono la memoria. */
    private const float MaxSeconds = 2.0;

    /**
     * GHSA-hxc4-wvjf-r59p: un campo testo vuoto con lo stesso nome di un allegato nascondeva il file alla validazione,
     * mentre il controller legge gli allegati con $request->file(). Un file con estensione vietata non deve passare.
     */
    public function test_empty_text_field_cannot_hide_a_feedback_attachment_from_validation(): void
    {
        $file = UploadedFile::fake()->create('segnalazione.html', 4, 'text/html');
        $request = Request::create('/feedback', 'POST', ['attachments' => ['']], [], ['attachments' => [$file]]);

        $validator = Validator::make($request->all(), (new FeedbackReportRequest)->rules());

        $this->assertTrue($validator->errors()->has('attachments.0'), 'L\'allegato deve essere validato anche se un campo vuoto ha lo stesso nome.');
    }

    /**
     * Valori dei giorni di consegna che il listino deve respingere: con 13.45 i valori numerici non interi (decimali,
     * notazione scientifica, esponenti estremi) facevano lanciare MathException a `gte` e la risposta era 500.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function rejectedDeliveryDays(): array
    {
        return [
            'esponenti estremi su entrambi' => ['1e-9999999', '1e9999999'],
            'esponente estremo solo sul minimo' => ['1e-9999999', 5],
            'esponente estremo positivo solo sul minimo' => ['1e9999999', 5],
            'esponente estremo solo sul massimo' => [2, '1e9999999'],
            'esponente estremo negativo solo sul massimo' => [2, '1e-9999999'],
            'notazione scientifica breve' => ['1e1', '2e1'],
            'decimale sul minimo' => ['1.5', 3],
            'decimale sul massimo' => [2, '3.5'],
            'decimale JSON sul massimo' => [2, 3.5],
            'minimo negativo' => [-1, 5],
            'massimo negativo' => [2, -5],
            'minimo zero' => [0, 5],
            'massimo oltre 365' => [2, 366],
            'minimo oltre 365' => [366, 366],
            'massimo minore del minimo' => [5, 3],
            'minimo senza massimo' => [3, null],
        ];
    }

    /**
     * GHSA-c25c-x5r7-2v5m: gte/gt/lt/lte contro un altro campo espandevano esponenti enormi senza limite. Ogni valore
     * respinto deve dare 422 in poco tempo, anche quando è anomalo uno solo dei due campi, senza scrivere nulla nel database.
     */
    #[DataProvider('rejectedDeliveryDays')]
    public function test_rejected_delivery_days_get_422_and_leave_the_database_unchanged(mixed $minimum, mixed $maximum): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        $before = $this->rowCounts();

        $elapsed = $this->measure(fn () => $this->postJson(route('rates.store'), $this->ratePayload(['delivery_days_min' => $minimum, 'delivery_days_max' => $maximum]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($minimum === null || (is_int($minimum) && $minimum >= 1 && $minimum <= 365) ? ['delivery_days_max'] : ['delivery_days_min']));

        $this->assertLessThan(self::MaxSeconds, $elapsed);
        $this->assertSame($before, $this->rowCounts(), 'Una richiesta respinta non deve scrivere nel database.');
    }

    /**
     * La correzione non cambia le regole commerciali: limiti, valori uguali e numeri inviati come testo restano validi.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function acceptedDeliveryDays(): array
    {
        return [
            'limiti minimi' => [1, 1],
            'intervallo ordinario' => [2, 5],
            'limiti estremi' => [1, 365],
            'massimo uguale al minimo' => [365, 365],
            'numeri come testo del form' => ['3', '7'],
            'nessun tempo di consegna' => [null, null],
        ];
    }

    #[DataProvider('acceptedDeliveryDays')]
    public function test_valid_delivery_days_are_still_saved(mixed $minimum, mixed $maximum): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

        $this->postJson(route('rates.store'), $this->ratePayload(['delivery_days_min' => $minimum, 'delivery_days_max' => $maximum]))->assertCreated();

        $rate = ShippingRate::query()->sole();
        $this->assertSame($minimum === null ? null : (int) $minimum, $rate->delivery_days_min);
        $this->assertSame($maximum === null ? null : (int) $maximum, $rate->delivery_days_max);
    }

    /**
     * GHSA-cvfq-f547-rv2g: email lunghissime con domini Unicode costringevano a una normalizzazione IDN costosa.
     * Riguarda le rotte pubbliche di accesso e recupero password. 240 KB stanno sotto il limite di LimitRequestInput:
     * con 13.42 costavano circa un secondo di CPU per richiesta, con 13.45 vengono scartati prima dell'IDN.
     */
    public function test_oversized_unicode_email_on_login_is_rejected_fast(): void
    {
        $email = 'cliente@'.str_repeat('ä', 120000).'.de';
        $rules = (new LoginRequest)->rules();

        $elapsed = $this->measure(fn () => $this->assertTrue(Validator::make(['email' => $email, 'password' => 'x'], ['email' => $rules['email']])->fails()));

        $this->assertLessThan(0.25, $elapsed);
    }

    /**
     * GHSA-jrc9-gpx2-4p3r: distinct era quadratico (con 13.42 circa 4,7 secondi per 8.000 booleani). Via HTTP la regola
     * si raggiunge solo passando da LimitRequestInput, che rifiuta più di 2.000 campi: anche con la versione vulnerabile
     * il caso peggiore restava sotto il secondo. Il test protegge quel limite, che è la difesa effettiva dell'applicazione.
     */
    public function test_request_field_limit_keeps_distinct_postal_codes_bounded(): void
    {
        $this->assertContains('distinct', (new ShippingRateRequest)->rules()['postal_codes.*']);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

        $this->postJson(route('rates.store'), ['postal_codes' => array_fill(0, 2001, true)])->assertStatus(413);
        $this->assertDatabaseCount('shipping_rates', 0);
    }

    /**
     * GHSA-wwq3-m3j5-wv66: su MySQL 0 o false soddisfacevano exists su una colonna testuale. In EA ogni exists
     * su users.slug è accompagnato da uuid; il test verifica sia la regola nuda sia quella dell'applicazione.
     */
    public function test_exists_on_string_slug_rejects_integer_and_boolean_input_on_mysql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Il difetto riguarda solo MySQL/MariaDB.');
        }

        User::factory()->create(['slug' => 'abcdefab-abcd-4abc-8abc-abcdefabcdef']);

        foreach ([0, false, [0]] as $value) {
            $this->assertTrue(Validator::make(['customer_id' => $value], ['customer_id' => ['exists:users,slug']])->fails(), 'Regola nuda: '.json_encode($value));
            $this->assertTrue(Validator::make(['customer_id' => $value], ['customer_id' => ['nullable', 'uuid', 'exists:users,slug']])->fails(), 'Regola EA: '.json_encode($value));
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function ratePayload(array $overrides): array
    {
        return [...['shipping_type' => 'regional', 'city' => 'Aversa', 'area' => 'Caserta', 'postal_code' => '81031', 'postal_codes' => ['81031'], 'price' => '6', 'active' => true], ...$overrides];
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        return collect(Schema::getTableListing(schemaQualified: false))->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->sortKeys()->all();
    }

    private function measure(callable $callback): float
    {
        $start = hrtime(true);
        $callback();

        return (hrtime(true) - $start) / 1e9;
    }
}
