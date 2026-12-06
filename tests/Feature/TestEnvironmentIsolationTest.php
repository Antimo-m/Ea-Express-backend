<?php

namespace Tests\Feature;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Le protezioni di Tests\TestCase devono scattare davvero: un test non può inviare email reali, chiamare servizi esterni
 * o girare con la configurazione di sviluppo.
 */
class TestEnvironmentIsolationTest extends TestCase
{
    public function test_suite_runs_with_testing_environment_and_in_memory_mail(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('array', config('auth_security.otp.mailer'));
        $this->assertFalse((bool) config('mail.order_lifecycle_enabled'));
        $this->assertTrue(blank(config('sentry.dsn')));
    }

    public function test_unfaked_outgoing_http_requests_are_blocked(): void
    {
        $this->expectException(StrayRequestException::class);

        Http::get('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    }

    public function test_guard_rejects_a_real_mailer(): void
    {
        config(['mail.default' => 'smtp']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mailer smtp');

        TestCase::assertIsolatedServices();
    }

    public function test_guard_rejects_a_configured_sentry_dsn(): void
    {
        config(['sentry.dsn' => 'https://chiave@esempio.invalid/1']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DSN Sentry');

        TestCase::assertIsolatedServices();
    }
}
