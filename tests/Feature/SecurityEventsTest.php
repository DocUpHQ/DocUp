<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\SecurityEvent;
use App\Audit\SecurityEvents;
use App\Auth\Providers\Oidc\OidcAudit;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcRejection;
use App\Auth\Providers\Saml\SamlAudit;
use App\Auth\Providers\Saml\SamlRefused;
use App\Auth\Providers\Saml\SamlRejection;
use App\Logging\RequestId;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Retention\RetentionSweep;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * 🛑 §8.22.2's `security_events`: the one table a raw IP may live in, and the
 * seven days §20.3 allows it there (C-10).
 */
final class SecurityEventsTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        SwallowedErrors::forgetThrottle();

        parent::tearDown();
    }

    /**
     * An event carries the raw address of the request being handled, the
     * request's identifier and the chained event it belongs to.
     */
    public function test_an_event_is_written_with_the_raw_address_of_the_request(): void
    {
        $this->asRequestFrom('198.51.100.7');

        $organisation = Uuid::v7();
        $binding = Uuid::v7();
        $chained = Uuid::v7();

        $id = SecurityEvents::record(
            SecurityEvent::OidcNonceReplayed,
            organisationId: $organisation,
            subjectType: 'auth_provider_binding',
            subjectId: $binding,
            auditEventId: $chained,
        );

        $this->assertNotNull($id);

        $row = DB::table('security_events')->where('id', $id)->first();

        $this->assertNotNull($row);
        $this->assertSame('oidc.nonce_replayed', $row->event);
        $this->assertSame('198.51.100.7', $row->ip_address);
        $this->assertSame($organisation, $row->organisation_id);
        $this->assertSame($binding, $row->subject_id);
        $this->assertSame($chained, $row->audit_event_id);
        $this->assertSame(
            app(RequestId::class)->value(),
            $row->request_id,
            '§8.22.3: the row answers to the identifier the response carried',
        );
    }

    /**
     * 🛑 A replayed SAML assertion writes one security event, with its source
     * address, linked to its audit event: saml.md tells an operator to find
     * where an attack came from, and there was nothing to find (RM-788,
     * B06-14).
     */
    public function test_a_saml_attack_keeps_its_source(): void
    {
        $this->asRequestFrom('198.51.100.9');

        SamlAudit::refused(SamlRefused::of(SamlRejection::AssertionReplayed, 'replayed'), null, null);

        $row = DB::table('security_events')->where('event', 'saml.assertion_replayed')->where('ip_address', '198.51.100.9')->first();

        $this->assertNotNull($row);
        $this->assertTrue(DB::table('audit_events')->where('id', $row->audit_event_id)->where('action', SamlRejection::AssertionReplayed->auditAction())->exists());
    }

    /**
     * A refused sign-in's detail is logged beside its audit event, where an
     * operator can read the status the token endpoint answered with. It was
     * dropped (RM-788, B06-9).
     */
    public function test_a_refusals_detail_reaches_the_log(): void
    {
        $log = Log::spy();

        OidcAudit::refused(OidcRefused::of(OidcRejection::TokenEndpointFailed, 'the token endpoint answered 401'), null, null);

        $log->shouldHaveReceived('info')
            ->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'oidc.token_endpoint_failed')
                && ($context['detail'] ?? null) === 'the token endpoint answered 401'
                && is_string($context['audit_event'] ?? null))
            ->once();
    }

    /** A value that is not an address is not stored as one. */
    public function test_a_value_that_is_not_an_address_is_not_stored(): void
    {
        $this->asRequestFrom('unix:/run/php/php-fpm.sock');

        $id = SecurityEvents::record(SecurityEvent::OidcNonceReplayed);

        $this->assertNotNull($id);
        $this->assertNull(DB::table('security_events')->where('id', $id)->value('ip_address'));
    }

    /**
     * 🛑 A write that fails is counted, and the refusal it describes is not
     * turned into an error.
     */
    public function test_a_write_that_fails_is_counted_and_not_raised(): void
    {
        $before = SwallowedErrors::count(SwallowSite::SecurityEventLog);

        // One byte too long for BINARY(16): refused by strict mode.
        $id = SecurityEvents::record(SecurityEvent::OidcNonceReplayed, organisationId: str_repeat("\x02", 17));

        $this->assertNull($id);
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::SecurityEventLog));
    }

    /**
     * 🛑 §20.3: a raw address is gone after the `security_events` window, and
     * nothing inside it is touched.
     */
    public function test_the_purge_removes_events_past_the_retention_window(): void
    {
        $this->asRequestFrom('203.0.113.9');

        $days = app(Retention::class)->days(RetentionClass::SecurityEvents);

        Carbon::setTestNow(now()->subDays($days + 1));
        $expired = SecurityEvents::record(SecurityEvent::OidcNonceReplayed);

        Carbon::setTestNow(now()->addDays(2));
        $kept = SecurityEvents::record(SecurityEvent::OidcNonceReplayed);

        Carbon::setTestNow();

        $this->assertNotNull($expired);
        $this->assertNotNull($kept);

        $report = app(RetentionSweep::class)->run();

        $this->assertSame(RetentionClass::SecurityEvents->value, $report['security_events']['class']);
        $this->assertGreaterThanOrEqual(1, $report['security_events']['deleted']);

        $this->assertFalse(
            DB::table('security_events')->where('id', $expired)->exists(),
            '🛑 §20.3: a raw address outlived its retention',
        );
        $this->assertTrue(DB::table('security_events')->where('id', $kept)->exists());
    }

    /** Make the container's current request one from this address. */
    private function asRequestFrom(string $address): void
    {
        $this->app->instance('request', Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $address]));
    }
}
