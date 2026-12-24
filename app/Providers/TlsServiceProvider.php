<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Providers;

use App\Domains\AgreeingResolvers;
use App\Egress\AddressGuard;
use App\Egress\TlsHandshakeProbe;
use App\Notifications\Notifications;
use App\Tls\CertificateRefused;
use App\Tls\IssuanceBreaker;
use App\Tls\IssuanceBudgets;
use App\Tls\IssuancePermission;
use App\Tls\PermissionEndpoint;
use App\Tls\PermittedHosts;
use App\Tls\TlsProber;
use App\Tls\WildcardExpiry;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\ServiceProvider;

/**
 * Binds §8.10's TLS automation, and enforces §8.10.12 at boot.
 *
 * 🛑 The boot check is the phase's own exit criterion: "Configuring the
 * permission endpoint as HTTPS on a served hostname is **refused at
 * validation**, not discovered at first handshake."
 *
 * Discovering it at first handshake means discovering it never —
 * {@see PermissionEndpoint} spells out why the deadlock produces no log
 * line anywhere. So the installation refuses to start instead, which is the
 * same posture `BuildServiceProvider` takes to §8.5.11's unsandboxed runner
 * and for the same reason: a configuration that cannot work should fail
 * where somebody is watching.
 */
final class TlsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PermittedHosts::class);

        /*
         * 🛑 Bound, not `singleton`, and the distinction matters for one
         * reason: `config('domains.resolvers')` is read when the object is
         * built, and `docup:doctor` runs in the same process as a test that
         * has just changed it. A singleton would hand the second caller the
         * first caller's resolver list.
         *
         * `fromConfig()` stays the one place the list is built — §8.10.7 needs
         * the verifier and the issuance endpoint asking the SAME resolvers, and
         * two places reading the key is two places that can disagree about
         * which hostname verified.
         */
        $this->app->bind(AgreeingResolvers::class, static fn (): AgreeingResolvers => AgreeingResolvers::fromConfig());

        $this->app->singleton(IssuanceBudgets::class, static fn (): IssuanceBudgets => new IssuanceBudgets);
        $this->app->singleton(IssuanceBreaker::class, static fn (): IssuanceBreaker => new IssuanceBreaker);

        $this->app->singleton(IssuancePermission::class, fn (): IssuancePermission => new IssuancePermission(
            $this->app->make(PermittedHosts::class),
            $this->app->make(IssuanceBudgets::class),
            $this->app->make(IssuanceBreaker::class),
            AgreeingResolvers::fromConfig(),
            $this->app->make(RateLimiter::class),
        ));

        // RM-612: a domain on the edge's own private address is probed (§8.10.17).
        $this->app->singleton(TlsProber::class, fn (): TlsProber => new TlsProber($this->handshake(ingressAddresses: AgreeingResolvers::declaredIngress())));

        $this->app->bind(WildcardExpiry::class, fn (): WildcardExpiry => new WildcardExpiry(
            $this->handshake(permitPrivateAddress: true),
            $this->app->make(Notifications::class),
            $this->app->make(Repository::class),
        ));
    }

    /** @param  list<string>  $ingressAddresses */
    private function handshake(bool $permitPrivateAddress = false, array $ingressAddresses = []): TlsHandshakeProbe
    {
        return new TlsHandshakeProbe(
            $this->app->make(AddressGuard::class),
            is_int(config('tls.probe.timeout_seconds')) ? config('tls.probe.timeout_seconds') : 5,
            $permitPrivateAddress,
            $ingressAddresses,
        );
    }

    /**
     * Refuse to boot with a permission endpoint that cannot work (§8.10.12).
     *
     * @throws CertificateRefused when the configured endpoint is a deadlock
     */
    public function boot(): void
    {
        /*
         * 🛑 Skipped under the unit-test runner for the reason
         * `BuildServiceProvider` skips its own check: a test that wants to
         * exercise the refusal calls the validator directly, and one that
         * does not should not have to configure TLS to boot. The rule is
         * asserted both ways in `TlsConfigurationTest`:
         * `test_https_on_a_served_hostname_is_a_validation_error()` and
         * `test_the_usable_endpoint_shapes_are_accepted()`.
         */
        if ($this->app->runningUnitTests()) {
            return;
        }

        self::assertEndpointsUsable();
    }

    /**
     * Both endpoints the edge asks at handshake time, each held to §8.10.12.
     * The certificate endpoint was never checked, though the manual says
     * DocUp refuses to boot with either set to https on a served hostname
     * (RM-780, B37-4).
     *
     * @throws CertificateRefused when either endpoint is a deadlock
     */
    public static function assertEndpointsUsable(): void
    {
        foreach (['tls.permission_endpoint', 'tls.certificate_endpoint'] as $key) {
            $endpoint = config($key);

            PermissionEndpoint::assertUsable(is_string($endpoint) ? $endpoint : '');
        }
    }
}
