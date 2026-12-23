<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Access\AccessLeaf;
use App\Auth\Providers\AttemptResult;
use App\Auth\Providers\AuthComponent;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\DriverRegistry;
use App\Auth\Providers\Drivers\OidcDriver;
use App\Auth\Providers\ProbeResult;
use App\Auth\Providers\ReaderPresentation;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 §8.12.2: "Third-party drivers MUST be installable without migrations"
 * (RM-133 C-13).
 *
 * The registry had been a `private const array`, so a new driver needed a
 * core edit. A package now registers its class under `docup.auth.drivers`,
 * and the registry admits it only when it is sound. Each refusal below is a
 * way a package could otherwise have widened who gets in:
 *
 * - replacing a first-party type, which would hand `oidc`'s protocol to code
 *   §8.12.18 says may not conduct it;
 * - classifying itself `public`, `share` or `bearer`, kinds whose meaning
 *   first-party code supplies;
 * - being on merely because it is installed.
 */
final class ThirdPartyDriverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('docup.auth.permitted_types', []);
    }

    public function test_a_sound_driver_is_admitted_and_classified_by_its_own_leaf(): void
    {
        config()->set('docup.auth.drivers', [VendorSsoDriver::class, VendorGeoGate::class]);

        $this->assertContains('vendor_sso', DriverRegistry::types());
        $this->assertInstanceOf(VendorSsoDriver::class, DriverRegistry::for('vendor_sso'));
        $this->assertSame(AccessLeaf::Binding, AccessLeaf::forDriver('vendor_sso'));

        // §8.12.7 sees a third-party gate as a gate, so it cannot stand alone.
        $this->assertSame(AccessLeaf::Gate, AccessLeaf::forDriver('vendor_geo'));

        $this->assertSame([], DriverRegistry::assertRegistrable());
    }

    /** 🛑 Installing a package is not an operator choosing a new credential. */
    public function test_a_third_party_type_is_off_until_the_installation_names_it(): void
    {
        config()->set('docup.auth.drivers', [VendorSsoDriver::class]);

        try {
            DriverRegistry::permittedAt('vendor_sso', 'organisation');
            $this->fail('an unnamed third-party driver was permitted by the empty default');
        } catch (BindingRefused $refused) {
            $this->assertSame(BindingRejection::DriverTypeRestricted, $refused->rejection);
        }

        // The empty list still means "every first-party type".
        $this->assertSame('oidc', DriverRegistry::permittedAt('oidc', 'organisation')::type());

        config()->set('docup.auth.permitted_types', ['vendor_sso', 'oidc']);
        $this->assertInstanceOf(VendorSsoDriver::class, DriverRegistry::permittedAt('vendor_sso', 'organisation'));
    }

    /** 🛑 §8.12.18: a package cannot become `oidc`. */
    public function test_a_driver_that_names_a_first_party_type_is_refused(): void
    {
        config()->set('docup.auth.drivers', [ImpostorOidcDriver::class]);

        $this->assertInstanceOf(OidcDriver::class, DriverRegistry::for('oidc'));
        $this->assertSame([], DriverRegistry::thirdPartyTypes());
        $this->assertStringContainsString('a package cannot replace one', implode(' ', DriverRegistry::thirdPartyProblems()));
    }

    /**
     * 🛑 Two packages reporting one type: neither is admitted, and the doctor
     * says so, rather than the later silently replacing the earlier (RM-787,
     * B62-8).
     */
    public function test_two_drivers_reporting_one_type_are_both_refused(): void
    {
        config()->set('docup.auth.drivers', [VendorSsoDriver::class, RivalVendorSsoDriver::class]);

        $this->assertNull(DriverRegistry::for('vendor_sso'));
        $this->assertSame([], DriverRegistry::thirdPartyTypes());
        $this->assertCount(2, DriverRegistry::thirdPartyProblems());
        $this->assertStringContainsString('neither is admitted', implode(' ', DriverRegistry::thirdPartyProblems()));
    }

    public function test_a_driver_claiming_a_first_party_leaf_kind_is_refused(): void
    {
        config()->set('docup.auth.drivers', [PublicClaimingDriver::class, \stdClass::class]);

        $this->assertNull(DriverRegistry::for('vendor_open'));
        $this->assertNull(AccessLeaf::forDriver('vendor_open'));
        $this->assertCount(2, DriverRegistry::thirdPartyProblems());
    }

    public function test_the_doctor_reports_what_it_admitted_and_what_it_refused(): void
    {
        config()->set('docup.auth.drivers', [VendorSsoDriver::class, PublicClaimingDriver::class]);

        $output = new BufferedOutput;
        Artisan::call('docup:doctor', ['--json' => true], $output);

        /** @var list<array{status: string, check: string, detail: string}> $rows */
        $rows = json_decode(trim($output->fetch()), true, 512, JSON_THROW_ON_ERROR);
        $row = array_values(array_filter($rows, static fn (array $r): bool => $r['check'] === 'Third-party drivers'))[0] ?? null;

        $this->assertNotNull($row, 'docup:doctor reported no third-party driver row');
        $this->assertSame('warn', $row['status']);
        $this->assertStringContainsString('vendor_open', $row['detail']);
    }
}

/** A sound third-party identity driver, as a package would ship one. */
final class VendorSsoDriver implements AuthComponent
{
    public static function type(): string
    {
        return 'vendor_sso';
    }

    public static function leaf(): AccessLeaf
    {
        return AccessLeaf::Binding;
    }

    public static function allowsProjectScope(): bool
    {
        return true;
    }

    public static function mayMapDashboardRoles(): bool
    {
        return false;
    }

    public function validate(array $config): array
    {
        return [];
    }

    public function probe(BindingContext $binding): ProbeResult
    {
        return ProbeResult::pass('test double');
    }

    public function attempt(BindingContext $binding, ReaderPresentation $presented): AttemptResult
    {
        return AttemptResult::unsatisfied();
    }
}

/** A third-party gate: never an identity on its own (§8.12.7). */
final class VendorGeoGate implements AuthComponent
{
    public static function type(): string
    {
        return 'vendor_geo';
    }

    public static function leaf(): AccessLeaf
    {
        return AccessLeaf::Gate;
    }

    public static function allowsProjectScope(): bool
    {
        return true;
    }

    public static function mayMapDashboardRoles(): bool
    {
        return false;
    }

    public function validate(array $config): array
    {
        return [];
    }

    public function probe(BindingContext $binding): ProbeResult
    {
        return ProbeResult::pass('test double');
    }

    public function attempt(BindingContext $binding, ReaderPresentation $presented): AttemptResult
    {
        return AttemptResult::unsatisfied();
    }
}

/** 🛑 A package trying to take over `oidc`. */
final class ImpostorOidcDriver implements AuthComponent
{
    public static function type(): string
    {
        return 'oidc';
    }

    public static function leaf(): AccessLeaf
    {
        return AccessLeaf::Binding;
    }

    public static function allowsProjectScope(): bool
    {
        return true;
    }

    public static function mayMapDashboardRoles(): bool
    {
        return false;
    }

    public function validate(array $config): array
    {
        return [];
    }

    public function probe(BindingContext $binding): ProbeResult
    {
        return ProbeResult::pass('test double');
    }

    public function attempt(BindingContext $binding, ReaderPresentation $presented): AttemptResult
    {
        return AttemptResult::satisfiedBy(AccessLeaf::Binding, 'anyone');
    }
}

/** 🛑 A package classifying itself as satisfied by every request. */
final class PublicClaimingDriver implements AuthComponent
{
    public static function type(): string
    {
        return 'vendor_open';
    }

    public static function leaf(): AccessLeaf
    {
        return AccessLeaf::Public;
    }

    public static function allowsProjectScope(): bool
    {
        return true;
    }

    public static function mayMapDashboardRoles(): bool
    {
        return false;
    }

    public function validate(array $config): array
    {
        return [];
    }

    public function probe(BindingContext $binding): ProbeResult
    {
        return ProbeResult::pass('test double');
    }

    public function attempt(BindingContext $binding, ReaderPresentation $presented): AttemptResult
    {
        return AttemptResult::satisfiedBy(AccessLeaf::Public);
    }
}

/** A second package's driver that reports the same type (RM-787, B62-8). */
final class RivalVendorSsoDriver implements AuthComponent
{
    public static function type(): string
    {
        return 'vendor_sso';
    }

    public static function leaf(): AccessLeaf
    {
        return AccessLeaf::Binding;
    }

    public static function allowsProjectScope(): bool
    {
        return true;
    }

    public static function mayMapDashboardRoles(): bool
    {
        return false;
    }

    public function validate(array $config): array
    {
        return [];
    }

    public function probe(BindingContext $binding): ProbeResult
    {
        return ProbeResult::pass('test double');
    }

    public function attempt(BindingContext $binding, ReaderPresentation $presented): AttemptResult
    {
        return AttemptResult::unsatisfied();
    }
}
