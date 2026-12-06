<?php

namespace Tests;

use App\Models\User;
use App\Notifications\RiderActivationLink;
use App\StaffAuthenticationState;
use App\Support\AccountSessionRevocation;
use App\Support\StaffAuthentication;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpFoundation\Request;

abstract class TestCase extends BaseTestCase
{
    /** Database MySQL ammessi dai test: mai quello di sviluppo e mai un server remoto. */
    private const string TestDatabases = '/\Aea_(logistics_test|logistics_perf|launch_test_[a-f0-9]{16}|baseline_[a-z0-9_]{1,40})\z/';

    protected function setUp(): void
    {
        parent::setUp();

        // Nessuna chiamata HTTP reale dai test (Turnstile, password violate, servizi futuri): ogni richiesta va simulata con Http::fake().
        Http::preventStrayRequests();

        if ($directory = getenv('EA_UI_FIXTURE_DIR')) {
            $this->app->make(Vite::class)->useHotFile($directory.'/vite.hot');
        }
    }

    /** Il controllo precede RefreshDatabase, che migra e svuota il database. */
    protected function setUpTraits()
    {
        $this->assertIsolatedDatabase();
        self::assertIsolatedServices();

        return parent::setUpTraits();
    }

    /**
     * Ambiente, posta e monitoraggio dei test: nessuna email reale, nessun evento verso Sentry, mai l'ambiente di sviluppo.
     * Un errore qui ferma la suite prima di qualsiasi invio.
     */
    public static function assertIsolatedServices(): void
    {
        $problems = array_filter([
            app()->environment('testing') ? null : 'ambiente '.app()->environment(),
            config('mail.default') === 'array' ? null : 'mailer '.config('mail.default'),
            config('auth_security.otp.mailer') === 'array' ? null : 'mailer OTP '.config('auth_security.otp.mailer'),
            blank(config('sentry.dsn')) ? null : 'DSN Sentry impostato',
        ]);
        if ($problems !== []) {
            throw new \RuntimeException('Test interrotti: servizi non isolati ('.implode(', ', $problems).').');
        }
    }

    /**
     * Verifica la connessione realmente configurata, non solo APP_ENV: una suite con migrazioni e svuotamenti non deve
     * mai raggiungere la produzione o il database di sviluppo.
     */
    public static function assertIsolatedDatabase(): void
    {
        $connection = DB::connection()->getConfig();
        $isolated = $connection['driver'] === 'sqlite'
            ? $connection['database'] === ':memory:'
            : in_array($connection['host'], ['127.0.0.1', 'localhost', '::1'], true) && preg_match(self::TestDatabases, (string) $connection['database']) === 1;
        if (! $isolated || app()->environment('production')) {
            throw new \RuntimeException('Test interrotti: la connessione al database non è isolata.');
        }
    }

    /**
     * TrustHosts stores the production host patterns in a static Symfony property; reset it between tests.
     */
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);

        parent::tearDown();
    }

    /**
     * Per i test che verificano molti permessi di fila: la pausa dopo accessi negati ripetuti ha i propri test.
     */
    protected function withoutAccessPauses(): static
    {
        config(['auth_security.access.attempts' => 1000]);

        return $this;
    }

    /**
     * Completes the rider activation from the link received by email (requires a faked RiderActivationLink).
     */
    protected function activateRider(User $rider, string $password): void
    {
        $notification = Notification::sent($rider, RiderActivationLink::class)->last();
        $this->assertNotNull($notification, 'Nessun link di attivazione inviato al rider.');
        $token = basename((string) parse_url($notification->url($rider), PHP_URL_PATH));
        $this->post('/activate', ['email' => $rider->email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password])
            ->assertRedirect(route('login'))->assertSessionHasNoErrors();
    }

    public function actingAs(Authenticatable $user, $guard = null): static
    {
        parent::actingAs($user, $guard);
        $this->withSession(['password_hash_'.($guard ?? config('auth.defaults.guard')) => $user->getAuthPassword()]);
        request()->setLaravelSession(app('session.store'));
        app(AccountSessionRevocation::class)->authorize(request(), $user, $guard ?? config('auth.defaults.guard'));
        app('session.store')->save();

        if (($guard ?? config('auth.defaults.guard')) === 'web' && $user instanceof User && $user->isStaff()) {
            request()->setLaravelSession(app('session.store'));
            app(StaffAuthentication::class)->begin(request(), $user);
            if ($user->email_verified_at !== null) {
                session()->put('staff_authentication.state', StaffAuthenticationState::FullyAuthenticated->value);
                session()->put('staff_authentication.factor_verified_at', now()->timestamp);
            }
            app('session.store')->save();
        }

        return $this;
    }

    public function withSession(array $data): static
    {
        parent::withSession($data);
        app('session.store')->save();

        return $this;
    }

    protected function prepareCookiesForRequest(): array
    {
        $this->defaultCookies[config('session.cookie')] = app('session.store')->getId();

        return parent::prepareCookiesForRequest();
    }

    protected function prepareCookiesForJsonRequest(): array
    {
        return $this->prepareCookiesForRequest();
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    protected function staffCheckoutData(array $data): array
    {
        $review = $this->post('/orders', $data)->assertOk()->assertViewIs('orders.checkout')->viewData('review');
        $this->assertNotNull($review['checkout_token']);

        return [...$review['data'], 'checkout_token' => $review['checkout_token']];
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    protected function checkoutData(array $data, ?string $orderId = null): array
    {
        $path = $orderId ? '/api/v1/customer/orders/'.$orderId.'/checkout' : '/api/v1/customer/orders/checkout';
        $review = $this->postJson($path, $data)->assertOk()->json();
        $this->assertNotNull($review['checkout_token']);

        return [...$data, 'checkout_token' => $review['checkout_token']];
    }
}
