<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Access\AccessLeaf;
use App\Auth\Providers\Drivers\HeaderTrustDriver;
use App\Auth\Providers\Drivers\IpAllowlistDriver;
use App\Auth\Providers\Drivers\LdapDriver;
use App\Auth\Providers\Drivers\MtlsDriver;
use App\Auth\Providers\Drivers\OidcDriver;
use App\Auth\Providers\Drivers\PasswordDriver;
use App\Auth\Providers\Drivers\PortalSessionDriver;
use App\Auth\Providers\Drivers\PublicDriver;
use App\Auth\Providers\Drivers\ReaderTokenDriver;
use App\Auth\Providers\Drivers\SamlDriver;
use App\Auth\Providers\Drivers\SharedLinkDriver;
use App\Unsafe\UnsafeMode;
use Illuminate\Container\Container;

/**
 * 🛑 §8.12.2's registry: what makes `auth_provider_bindings.type` a free string
 * safe to store.
 *
 * The column is a string because "Third-party drivers MUST be installable
 * without migrations", and a string column accepts anything. This class is the
 * constraint that an enum would otherwise have been — with the difference that
 * adding a driver is a line here rather than a schema change.
 *
 * ## 🛑 Two invariants, both asserted by a test
 *
 * 1. **Every registered driver's type is classified by §8.12.17.**
 *    {@see AccessLeaf::forDriver()} is that table as a function and returns
 *    null for a type it has not been taught; {@see self::assertRegistrable()}
 *    refuses such a driver. The reason is §8.12.7: the satisfiability invariant
 *    "is defined over that classification", so a driver whose leaf kind nobody
 *    declared would be a driver the invariant cannot reason about — and the
 *    silent default would be `binding`, i.e. an identity nobody granted.
 * 2. **Every driver's declared leaf matches §8.12.17's.** A driver reports its
 *    kind and the table decides it, so the two must agree; a mismatch is a
 *    driver trying to reclassify itself, which is how `ip_allowlist` would
 *    become authentication.
 *
 * ## 🛑 §8.12.4's restriction is applied here and not in the UI
 *
 * > "The installation operator MUST be able to restrict which driver types
 * > project administrators may configure, with a logged escape hatch."
 *
 * A UI-only restriction is one the API does not have. {@see self::permittedAt()}
 * is the one place that answers "may this scope configure this type", so the
 * dashboard and the API ask the same function.
 */
final class DriverRegistry
{
    /**
     * §8.12.17's v1-mandatory set: "the six `any`-scope drivers plus `oidc`".
     *
     * 🛑 `oidc` is registered only with §8.12.18's framework-enforced protocol
     * validation: a registry entry without that enforcement would be a driver that
     * validates its own protocol, which the requirement forbids by name. The
     * exchange lives in `App\Auth\Providers\Oidc` behind classes with no
     * options, so {@see OidcDriver} conducts no protocol at all.
     *
     * 🛑 `saml` meets the same condition: §8.12.18's
     * validation is enforced by the framework and not by the driver. The whole
     * XML boundary — `SafeXml`, `SignatureVerifier`, `ResponseValidator`,
     * `AssertionReplayCache` — is `final` and takes no options, so
     * `SamlDriver` conducts no protocol and cannot weaken any of it.
     *
     * 🛑 `ldap` meets the same condition, with one addition: it is
     * **installation-scope only** (§8.12.4), which {@see LdapDriver::allowsProjectScope()}
     * returns false for and {@see self::permittedAt()} enforces. §8.12.18's four
     * LDAP requirements live in `App\Auth\Providers\Ldap` behind `final`
     * classes with no options — so `LdapDriver` conducts no protocol either.
     *
     * 🛑 `mtls` and `header_trust` are the last two
     * entries in §8.12.17's table, both installation-scope only and both
     * authenticating a reader from a fact the TLS terminator established.
     * §8.12.18's shape again: `App\Auth\Providers\Mtls` is `final` and
     * optionless, and {@see EdgeAssertion} is the only
     * channel by which such a fact reaches a driver — an assertion from an
     * untrusted peer is not refused, it is unrepresentable.
     *
     * 🛑 `header_trust` is additionally **off by default**, which §8.12.17
     * says of no other driver, and {@see self::REQUIRES_NAMING} is that.
     *
     * @var array<string, class-string<AuthComponent>>
     */
    private const array DRIVERS = [
        'public' => PublicDriver::class,
        'portal_session' => PortalSessionDriver::class,
        'password' => PasswordDriver::class,
        'shared_link' => SharedLinkDriver::class,
        'reader_token' => ReaderTokenDriver::class,
        'ip_allowlist' => IpAllowlistDriver::class,
        'oidc' => OidcDriver::class,
        'saml' => SamlDriver::class,
        'ldap' => LdapDriver::class,
        'mtls' => MtlsDriver::class,
        'header_trust' => HeaderTrustDriver::class,
    ];

    /**
     * 🛑 §8.12.17's "off by default", which no other mechanism expresses.
     *
     * | Driver | Scope column |
     * |---|---|
     * | `ldap` | installation only |
     * | `mtls` | installation only |
     * | `header_trust` | installation only, **off by default** |
     *
     * One of eleven drivers is marked so, and {@see self::allowedByInstallation()}
     * would not have delivered it: an **unset** `permitted_types` means "every
     * registered type", so merely registering `header_trust` would have turned
     * it **on** by default. The spec's instruction and the mechanism's default
     * pointed opposite ways.
     *
     * So a type named here is permitted only when `permitted_types` **names
     * it**. The permissive default does not reach it, an empty list does not
     * reach it, and §8.22.11's `DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES`
     * does not either — which is deliberate. That flag is a *blanket*
     * escape hatch, and a driver the specification says is off by default
     * should require being **named**, not swept in by a blanket meant for
     * something else. Naming it costs one entry in one environment variable;
     * §20.4's invariant is "no security control sits behind a flag that
     * defaults open", and this is the same instinct applied to the hatch
     * itself.
     *
     * 🛑 A list here rather than a method on {@see AuthComponent}, and the
     * trade-off is worth stating because the interface would have read better.
     * §8.12.2 requires that "third-party drivers MUST be installable without
     * migrations", and a new interface method breaks every driver written
     * against the published contract — for a property only DocUp's own
     * specification assigns, to one of DocUp's own drivers. The *mechanism* is
     * this class's single responsibility ("the one place that answers 'may this
     * scope configure this type'"), so the list lives where the enforcement is.
     *
     * @var list<string>
     */
    private const array REQUIRES_NAMING = ['header_trust'];

    /**
     * Every registered type.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        return array_keys(self::drivers());
    }

    /**
     * §8.12.2's installable drivers: the first-party list, then every sound
     * third-party driver registered under `docup.auth.drivers`
     * (RM-133 C-13).
     *
     * 🛑 First-party entries are written first and a third-party type that
     * names one is refused rather than merged, so a package can never replace
     * `oidc` or `saml` — whose protocol validation §8.12.18 requires the
     * framework, not the driver, to enforce.
     *
     * @return array<string, class-string<AuthComponent>>
     */
    private static function drivers(): array
    {
        return self::DRIVERS + self::thirdParty();
    }

    /**
     * The sound third-party drivers, by type.
     *
     * @return array<string, class-string<AuthComponent>>
     */
    private static function thirdParty(): array
    {
        $sound = [];

        foreach (self::thirdPartyCandidates() as $class) {
            if (self::thirdPartyProblem($class) === null && is_subclass_of($class, AuthComponent::class)) {
                $sound[$class::type()] = $class;
            }
        }

        return $sound;
    }

    /**
     * What `docup:doctor` reports: each registered third-party driver the
     * registry refused, and why.
     *
     * @return list<string>
     */
    public static function thirdPartyProblems(): array
    {
        $problems = [];

        foreach (self::thirdPartyCandidates() as $class) {
            $problem = self::thirdPartyProblem($class);

            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * The third-party types admitted, for `docup:doctor` and `docup:auth:list`.
     *
     * @return list<string>
     */
    public static function thirdPartyTypes(): array
    {
        return array_keys(self::thirdParty());
    }

    /**
     * §8.12.17's classification of a sound third-party driver, which only the
     * driver can supply: {@see AccessLeaf::forDriver()} consults this for a
     * type its table does not name, so §8.12.7's satisfiability invariant
     * sees a third-party `gate` as a gate.
     */
    public static function thirdPartyLeaf(string $type): ?AccessLeaf
    {
        $class = self::thirdParty()[$type] ?? null;

        return $class === null ? null : $class::leaf();
    }

    /**
     * @return list<string>
     */
    private static function thirdPartyCandidates(): array
    {
        /*
         * No application, no configuration, so no third-party drivers. The
         * classification in §8.12.17 is pure and is unit-tested without a
         * booted framework (Tests\Unit\Access\SatisfiabilityTest); asking
         * the container for `config` there throws instead of answering.
         */
        if (! Container::getInstance()->bound('config')) {
            return [];
        }

        // `mixed`, deliberately. Psalm's Laravel plugin types a config key by
        // the shipped default, here an empty list, and then calls every read
        // of an operator's configured drivers unreachable.
        /** @var mixed $configured */
        $configured = config('docup.auth.drivers');

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter($configured, is_string(...)));
    }

    /**
     * Why a registered third-party class is not admitted, or null when it is.
     *
     * 🛑 Only `binding` and `gate`. `public` is satisfied by every request;
     * `share` and `bearer` are §12.3's narrowed credentials, whose scope lives
     * in `reader_credentials` and is applied by first-party code a package
     * cannot reach. A third-party driver claiming one of them would be
     * classified as something it cannot honour.
     */
    private static function thirdPartyProblem(string $class): ?string
    {
        if (! class_exists($class) || ! is_subclass_of($class, AuthComponent::class)) {
            return $class.' is not an '.AuthComponent::class;
        }

        $type = $class::type();

        if (preg_match('/\A[a-z][a-z0-9_]{2,39}\z/', $type) !== 1) {
            return $class.' reports type "'.$type.'", which is not a lower-case identifier of 3 to 40 characters';
        }

        if (array_key_exists($type, self::DRIVERS)) {
            return $class.' reports type "'.$type.'", which is a first-party driver; a package cannot replace one';
        }

        /*
         * 🛑 Neither of two classes reporting one type is admitted. The later
         * one replaced the earlier, without a word, and existing bindings of
         * that type were then checked by a different package, possibly a gate
         * where there had been a binding (RM-787, B62-8).
         */
        $rivals = array_values(array_filter(
            array_unique(self::thirdPartyCandidates()),
            static fn (string $other): bool => $other !== $class
                && class_exists($other)
                && is_subclass_of($other, AuthComponent::class)
                && $other::type() === $type,
        ));

        if ($rivals !== []) {
            return $class.' reports type "'.$type.'", which '.implode(', ', $rivals).' also reports; neither is admitted';
        }

        if (! in_array($class::leaf(), [AccessLeaf::Binding, AccessLeaf::Gate], true)) {
            return $class.' ("'.$type.'") reports leaf "'.$class::leaf()->value.'"; a third-party driver is a binding or a gate (SPEC 8.12.17)';
        }

        return null;
    }

    /**
     * The driver for a type, or null.
     *
     * 🛑 Resolved through the container so a driver may take dependencies —
     * `SharedLinkDriver` needs the credential store and the rate limiter — but
     * **only** from this list. A driver resolved by a type string a request
     * supplied would be arbitrary class instantiation; the list is what makes
     * the string a key rather than a class name.
     */
    public static function for(string $type): ?AuthComponent
    {
        $class = self::drivers()[$type] ?? null;

        /*
         * 🛑 No `instanceof AuthComponent` guard, and Larastan is why: the
         * array is typed `class-string<AuthComponent>`, so the check is
         * statically unreachable and level 8 refuses it as always-true. The
         * type is the guard, which is the stronger form — a class that did not
         * implement the interface could not be added to the list at all.
         */
        return $class === null ? null : app($class);
    }

    /**
     * The driver for a type, or refuse.
     *
     * @throws BindingRefused
     */
    public static function require(string $type): AuthComponent
    {
        $driver = self::for($type);

        if ($driver === null) {
            throw BindingRefused::of(BindingRejection::UnknownDriver, $type);
        }

        return $driver;
    }

    /**
     * 🛑 Whether a scope may configure a type (§8.12.4).
     *
     * Two gates, in order, because they fail for different reasons and an
     * operator needs to know which:
     *
     * 1. The **driver's own** capability. `ldap`, `mtls` and `header_trust` are
     *    installation-only because they "reach into the operator's internal
     *    network or depend on facts only the TLS terminator can establish". No
     *    configuration lifts that — it is a property of the driver. Refused at
     *    organisation scope as well as project scope: see
     *    {@see self::scopePermits()}.
     * 2. The **installation's** restriction, which an operator sets and which
     *    §8.12.4 gives "a logged escape hatch". That is the unsafe flag
     *    `DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES`, already in §8.22.11's
     *    registry.
     *
     * @param  'installation'|'organisation'|'project'  $scopeType
     *
     * @throws BindingRefused
     */
    public static function permittedAt(string $type, string $scopeType): AuthComponent
    {
        $driver = self::require($type);

        if (! self::scopePermits($type, $scopeType)) {
            throw BindingRefused::of(
                BindingRejection::ScopeNotPermitted,
                $type.' is installation-scope only (§8.12.4)',
            );
        }

        if (! self::allowedByInstallation($type)) {
            throw BindingRefused::of(
                BindingRejection::DriverTypeRestricted,
                $type.' is not in docup.auth.permitted_types',
            );
        }

        return $driver;
    }

    /**
     * 🛑 §8.12.4's scope rule for one type, as a predicate the read path
     * shares with {@see self::permittedAt()}.
     *
     * > "`ldap`, `mtls` and `header_trust` MUST be **installation-scope
     * > only**."
     *
     * Not `$scopeType === 'project'`, which lets an **organisation**-scope binding
     * of all three pass (L-08). An
     * organisation administrator is a tenant role, and the requirement exists
     * to keep tenants from pointing a directory at the operator's internal
     * network or from relying on facts only the TLS terminator can establish
     * (§19 decision 18). Installation-only therefore means every scope but
     * the installation's. The capability is still read from
     * {@see AuthComponent::allowsProjectScope()}, whose name predates the
     * organisation scope: false means installation-only.
     *
     * An unknown type or scope answers false. {@see self::permittedAt()}
     * reports an unknown type as such before it gets here, and a scope this
     * code has not been taught must not be the one that admits a driver.
     */
    public static function scopePermits(string $type, string $scopeType): bool
    {
        $class = self::drivers()[$type] ?? null;

        if ($class === null) {
            return false;
        }

        return match ($scopeType) {
            'installation' => true,
            'organisation', 'project' => $class::allowsProjectScope(),
            default => false,
        };
    }

    /**
     * §8.12.4's installation-level restriction.
     *
     * 🛑 An **unset** list means every registered type is permitted, which is
     * the only safe default for an *allowlist of features* rather than of
     * credentials: an empty default would make a fresh installation unable to
     * configure any authentication at all, and the first thing an operator
     * would do is find the flag that disables the check.
     *
     * 🛑 The escape hatch is §8.22.11's existing
     * `DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES`, so there is no second
     * unsafe flag — the architecture test asserts every one of them lives in
     * that registry.
     */
    private static function allowedByInstallation(string $type): bool
    {
        $permitted = config('docup.auth.permitted_types');
        $permitted = is_array($permitted) ? $permitted : [];
        $named = in_array($type, $permitted, true);

        /*
         * 🛑 Checked **before** the unsafe flag and before the permissive
         * default, because for these types neither applies. See
         * {@see self::REQUIRES_NAMING}: §8.12.17 says "off by default", and
         * both of the usual routes to "permitted" are routes nobody chose for
         * this driver in particular.
         */
        if (in_array($type, self::REQUIRES_NAMING, true)) {
            return $named;
        }

        /*
         * 🛑 A third-party type is off until named, for the same reason
         * (RM-133): `composer require` is not an operator deciding to accept a
         * new kind of credential, and a permissive default would make it one.
         */
        if (! array_key_exists($type, self::DRIVERS)) {
            return $named;
        }

        // §8.22.11: one registry, one parse. UnsafeMode's docblock records
        // what the three different spellings of this read used to mean.
        if (UnsafeMode::AllowUnlistedAuthTypes->isOn()) {
            return true;
        }

        if ($permitted === []) {
            return true;
        }

        return $named;
    }

    /**
     * 🛑 The two registry invariants, as one assertion the test calls.
     *
     * Not run per request: it is a property of the committed code, so it
     * belongs to the architecture suite rather than to the serving path. Here
     * rather than in the test so that the *rule* lives beside the registry and
     * the test only has to call it.
     *
     * @return list<string> the violations, empty when the registry is sound
     */
    public static function assertRegistrable(): array
    {
        $problems = [];

        foreach (self::drivers() as $type => $class) {
            /*
             * The interface is guaranteed by `class-string<AuthComponent>`, so
             * what is left to assert is the two things a type system cannot:
             * that the driver agrees with the key it is registered under, and
             * that §8.12.17 classifies it.
             */
            $driver = app($class);

            if ($driver::type() !== $type) {
                $problems[] = $class.' is registered as "'.$type.'" and reports "'.$driver::type().'"';
            }

            /*
             * 🛑 §8.12.17's table is the authority. A driver whose type that
             * function does not classify cannot be reasoned about by §8.12.7's
             * satisfiability invariant.
             */
            $classified = AccessLeaf::forDriver($type);

            if ($classified === null) {
                $problems[] = $type.' is not classified by §8.12.17 (AccessLeaf::forDriver)';

                continue;
            }

            if ($driver::leaf() !== $classified) {
                $problems[] = $type.' reports leaf "'.$driver::leaf()->value
                    .'" and §8.12.17 says "'.$classified->value.'"';
            }
        }

        return $problems;
    }

    /**
     * 🛑 Guard against a driver resolving to something that is not one.
     *
     * @throws \RuntimeException
     */
    public static function assertSound(): void
    {
        $problems = self::assertRegistrable();

        if ($problems !== []) {
            throw new \RuntimeException('driver registry is unsound: '.implode('; ', $problems));
        }
    }
}
