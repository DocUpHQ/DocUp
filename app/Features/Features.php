<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Features;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\Exceptions\AuditKeyMissing;
use App\Features\Exceptions\FeatureDelegated;
use App\Features\Exceptions\FeatureNotScoped;
use App\Features\Exceptions\FeatureRegistryInvalid;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.22.10's feature-flag registry: the one resolver, and the one writer.
 *
 * 🛑 "The system MUST support feature flags through a simple
 * configuration-driven registry scoped to installation, organisation and
 * project, auditing every flip, with the invariant that 🛑 no security control
 * sits behind a flag that defaults open."
 *
 * Four properties, each load-bearing:
 *
 * 1. **Configuration-driven.** `config/features.php` declares every flag. A
 *    flag that is not declared cannot be resolved, set or audited —
 *    {@see Feature} is an enum, so a typo is a type error rather than a quiet
 *    `false`.
 * 2. **Three scopes, narrowest first.** Project, then organisation, then the
 *    installation's configured value, then the declared default. Each step is
 *    only consulted if the flag declares that scope, so a flag with no
 *    organisation scope cannot be turned on for one tenant by writing a row.
 * 3. **Every flip audited.** {@see set()} writes the audit event in the same
 *    transaction as the override, per §8.22.4. A flip recorded in a row and
 *    not in the log would be a change of posture with no trail, which is what
 *    the clause is about.
 * 4. 🛑 **No security control behind a flag that defaults open.** Checked, not
 *    asserted: {@see assertRegistryIsSound()} refuses a declaration whose
 *    default equals its open value, `FeatureRegistryTest` fails CI on one, and
 *    `doctor` reports it. The check needs the declaration to say which way
 *    open is, because for some flags the weakening value is `false` — a
 *    protection switched off — and a rule assuming `true` means open would
 *    pass every one of those while they failed.
 *
 * ## 🛑 Resolution is fail-CLOSED on a broken declaration
 *
 * An unsound declaration throws rather than resolving to the default. The
 * alternative — log a warning and carry on — means a security flag whose
 * default was edited to the open value behaves as edited, which is the exact
 * failure the invariant exists to prevent, arriving as a config typo instead
 * of a decision.
 */
final class Features
{
    /** @var array<string, bool> resolved values, per request */
    private array $resolved = [];

    /**
     * Whether a feature is on for the given scope.
     *
     * @param  string|null  $organisationId  raw 16 bytes, or null
     * @param  string|null  $projectId  raw 16 bytes, or null
     *
     * @throws FeatureDelegated when another component owns the decision
     * @throws FeatureRegistryInvalid when the declaration breaks §8.22.10's invariant
     */
    public function enabled(Feature $feature, ?string $organisationId = null, ?string $projectId = null): bool
    {
        $this->assertRegistryIsSound($feature);

        $delegate = $this->declaration($feature)['delegated'] ?? null;

        if (is_string($delegate)) {
            throw FeatureDelegated::to($feature, $delegate);
        }

        $cacheKey = $feature->value.':'.bin2hex((string) $organisationId).':'.bin2hex((string) $projectId);

        if (array_key_exists($cacheKey, $this->resolved)) {
            return $this->resolved[$cacheKey];
        }

        return $this->resolved[$cacheKey] = $this->resolve($feature, $organisationId, $projectId);
    }

    /**
     * Set or clear an override, auditing the flip.
     *
     * @param  string|null  $scopeId  raw 16 bytes; null only for the installation scope
     * @param  bool|null  $value  null CLEARS the override, restoring the wider scope
     * @param  string|null  $actorId  raw 16 bytes, or null for the console
     *
     * @throws FeatureNotScoped when the flag does not declare that scope
     * @throws FeatureDelegated when another component owns the decision
     */
    public function set(
        Feature $feature,
        FeatureScope $scope,
        ?string $scopeId,
        ?bool $value,
        ?string $actorId = null,
        string $actorRole = 'console',
    ): void {
        $this->assertRegistryIsSound($feature);

        $delegate = $this->declaration($feature)['delegated'] ?? null;

        if (is_string($delegate)) {
            throw FeatureDelegated::to($feature, $delegate);
        }

        if (! $this->hasScope($feature, $scope)) {
            throw FeatureNotScoped::for($feature, $scope);
        }

        if (! in_array($scope, FeatureScope::storable(), true) || $scopeId === null) {
            /*
             * 🛑 Installation scope is the environment's, and this method does
             * not write `.env`. Offering it here would produce a row that
             * looks authoritative and is overridden by the file on the next
             * deploy.
             */
            throw FeatureNotScoped::installation($feature);
        }

        $previous = $this->storedOverride($feature, $scope, $scopeId);

        if ($previous === $value) {
            // Not a flip. Writing an event would make "every flip is audited"
            // mean "every save is audited", and a log is read by grepping it.
            return;
        }

        DB::transaction(function () use ($feature, $scope, $scopeId, $value, $previous, $actorId, $actorRole): void {
            if ($value === null) {
                DB::delete(
                    'DELETE FROM `feature_flag_overrides`
                      WHERE `flag` = ? AND `scope_type` = ? AND `scope_id` = ?',
                    [$feature->value, $scope->value, $scopeId],
                );
            } else {
                DB::statement(
                    'INSERT INTO `feature_flag_overrides`
                        (`id`, `flag`, `scope_type`, `scope_id`, `enabled`, `set_by`, `actor_label`,
                         `created_at`, `updated_at`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))
                     ON DUPLICATE KEY UPDATE
                        `enabled` = VALUES(`enabled`),
                        `set_by` = VALUES(`set_by`),
                        `actor_label` = VALUES(`actor_label`),
                        `updated_at` = NOW(3)',
                    [
                        Uuid::v7(),
                        $feature->value,
                        $scope->value,
                        $scopeId,
                        $value ? 1 : 0,
                        $actorId,
                        $actorRole,
                    ],
                );
            }

            $state = match ($value) {
                true => 'enabled',
                false => 'disabled',
                null => 'cleared',
            };

            Audit::record(
                action: $feature->auditAction().'.'.$state,
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $scope === FeatureScope::Organisation ? $scopeId : null,
                actorId: $actorId,
                subjectType: 'feature_flag',
                subjectId: $scopeId,
                reasonCode: 'feature_flag_set',
                payload: [
                    'flag' => $feature->value,
                    'scope' => $scope->value,
                    'from' => $previous,
                    'to' => $value,
                    /*
                     * The role, never a name: §8.22.5 keeps labels out of the
                     * chained payload so that erasure can tombstone them.
                     */
                    'actor_role' => $actorRole,
                    'describes' => $this->describes($feature),
                ],
            );
        });

        $this->flush();
    }

    /**
     * 🛑 §8.22.10's invariant, as a check.
     *
     * @throws FeatureRegistryInvalid
     */
    public function assertRegistryIsSound(?Feature $only = null): void
    {
        foreach ($only === null ? Feature::cases() : [$only] as $feature) {
            $declaration = $this->declaration($feature);

            $default = $declaration['default'] ?? null;

            if (! is_bool($default)) {
                throw FeatureRegistryInvalid::undeclared($feature, 'default');
            }

            $scopes = $declaration['scopes'] ?? null;

            if (! is_array($scopes) || $scopes === []) {
                throw FeatureRegistryInvalid::undeclared($feature, 'scopes');
            }

            if (($declaration['security'] ?? null) !== true) {
                continue;
            }

            $open = $declaration['open'] ?? null;

            if (! is_bool($open)) {
                throw FeatureRegistryInvalid::undeclared($feature, 'open');
            }

            if ($default === $open) {
                throw FeatureRegistryInvalid::defaultsOpen($feature);
            }
        }
    }

    /**
     * Every flag as a row, for the registry report and `doctor`.
     *
     * @return list<array{flag: string, default: bool, scopes: list<string>, security: bool, open: bool|null, env: string|null, describes: string, delegated: string|null, installation: bool, overrides: int}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach (Feature::cases() as $feature) {
            $declaration = $this->declaration($feature);

            /** @var list<string> $scopes */
            $scopes = array_values(array_filter(
                (array) ($declaration['scopes'] ?? []),
                static fn (mixed $scope): bool => is_string($scope),
            ));

            $delegated = $declaration['delegated'] ?? null;

            $rows[] = [
                'flag' => $feature->value,
                'default' => (bool) ($declaration['default'] ?? false),
                'scopes' => $scopes,
                'security' => ($declaration['security'] ?? null) === true,
                'open' => is_bool($declaration['open'] ?? null) ? (bool) $declaration['open'] : null,
                'env' => is_string($declaration['env'] ?? null) ? (string) $declaration['env'] : null,
                'describes' => $this->describes($feature),
                'delegated' => is_string($delegated) ? $delegated : null,
                'installation' => $this->installationValue($feature),
                'overrides' => $this->overrideCount($feature),
            ];
        }

        return $rows;
    }

    /**
     * Drop the per-request resolution cache.
     *
     * {@see set()} calls this, because an override written in a request must
     * be visible to the rest of it. It is also what a caller that reloads
     * configuration mid-process — a queue worker between jobs, a test that
     * changes a declared default — has to call: the cache exists so a flag
     * resolved twice in one request cannot answer differently, which is
     * precisely what makes it stale when the configuration underneath it
     * changes.
     */
    public function flush(): void
    {
        $this->resolved = [];
    }

    /**
     * 🛑 Record the installation value of every flag set in the environment,
     * when it differs from the last one recorded (§8.22.10).
     *
     * A flag set in `.env` changes without passing through {@see self::set()},
     * so turning telemetry, the advisory check or the installation's analytics
     * on or off wrote no audit event, while the manual said every flag change
     * is audited (RM-805, B34-3). The scheduler calls this hourly; the audit
     * log itself is the memory of the last value, so there is nothing else to
     * keep in step. A flag still at its default, never recorded, writes
     * nothing.
     *
     * @return list<string> the audit actions written
     *
     * @throws AuditKeyMissing when no audit key is configured
     */
    public function recordInstallationValues(): array
    {
        $written = [];

        foreach (Feature::cases() as $feature) {
            $declaration = $this->declaration($feature);
            $config = $declaration['config'] ?? null;

            if (! is_string($config)) {
                continue;
            }

            $default = (bool) ($declaration['default'] ?? false);
            $value = self::affirmative(config($config), $default);
            $state = $value ? 'enabled' : 'disabled';

            $last = DB::table('audit_events')
                ->whereNull('organisation_id')
                ->whereIn('action', [$feature->auditAction().'.enabled', $feature->auditAction().'.disabled'])
                // The installation chain's own order.
                ->orderByDesc('sequence')
                ->value('action');

            $unchanged = is_string($last)
                ? $last === $feature->auditAction().'.'.$state
                : $value === $default;

            if ($unchanged) {
                continue;
            }

            Audit::record(
                action: $feature->auditAction().'.'.$state,
                actorType: ActorType::System,
                reasonCode: 'feature_flag_environment',
                payload: [
                    'flag' => $feature->value,
                    'scope' => 'installation',
                    'source' => 'environment',
                ],
            );

            $written[] = $feature->auditAction().'.'.$state;
        }

        return $written;
    }

    /** Whether a flag declares a scope. */
    public function hasScope(Feature $feature, FeatureScope $scope): bool
    {
        $scopes = (array) ($this->declaration($feature)['scopes'] ?? []);

        return in_array($scope->value, $scopes, true);
    }

    /** One line about what the flag governs, for a report or an audit payload. */
    public function describes(Feature $feature): string
    {
        $describes = $this->declaration($feature)['describes'] ?? null;

        return is_string($describes) ? $describes : $feature->value;
    }

    /** @return array<string, mixed> */
    private function declaration(Feature $feature): array
    {
        /** @var array<string, mixed> $declaration */
        $declaration = (array) config('features.flags.'.$feature->value, []);

        return $declaration;
    }

    private function resolve(Feature $feature, ?string $organisationId, ?string $projectId): bool
    {
        foreach (FeatureScope::storable() as $scope) {
            $id = $scope === FeatureScope::Project ? $projectId : $organisationId;

            if ($id === null || ! $this->hasScope($feature, $scope)) {
                continue;
            }

            $stored = $this->storedOverride($feature, $scope, $id);

            if ($stored !== null) {
                return $stored;
            }
        }

        return $this->installationValue($feature);
    }

    /**
     * The installation's value: the configured one where the flag declares
     * that scope, and the declared default otherwise.
     */
    private function installationValue(Feature $feature): bool
    {
        $declaration = $this->declaration($feature);
        $default = ($declaration['default'] ?? false) === true;

        if (! $this->hasScope($feature, FeatureScope::Installation)) {
            return $default;
        }

        $key = $declaration['config'] ?? null;

        if (! is_string($key)) {
            return $default;
        }

        /*
         * 🛑 `config()`, never `env()`. Nothing else in `app/` reads the
         * environment directly, and the reason is not style: `php artisan
         * config:cache` makes `env()` return null in every process that is not
         * the one which built the cache. A feature flag read that way falls to
         * its default on a cached-config deployment, so an operator who turned
         * telemetry on would silently have it off — and the same read on a
         * flag whose safe value was `true` would silently turn a protection
         * off.
         *
         * 🛑 Parsed strictly, for the reason §20.4's registry has the same
         * parse: `(bool) "no"` is true, and a flag governing a privacy control
         * must not be opened by a value nobody meant as a yes. An unreadable
         * value falls to the DECLARED default, which for a security flag is
         * the safe one. `App\Unsafe\UnsafeMode`'s docblock carries the
         * measurement.
         */
        return self::affirmative(config($key), $default);
    }

    /**
     * Whether a setting is unset or one of the spellings {@see self::affirmative()}
     * reads; false for anything it would replace with its default (RM-686).
     */
    public static function readable(mixed $value): bool
    {
        if ($value === null || is_bool($value) || $value === 0 || $value === 1) {
            return true;
        }

        return is_string($value)
            && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'enabled', '0', 'false', 'no', 'off', 'disabled', ''], true);
    }

    /**
     * Parse an environment value strictly, falling back to the declared
     * default when it says neither yes nor no.
     */
    public static function affirmative(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (! is_string($value)) {
            return $default;
        }

        $normalised = strtolower(trim($value));

        if (in_array($normalised, ['1', 'true', 'yes', 'on', 'enabled'], true)) {
            return true;
        }

        if (in_array($normalised, ['0', 'false', 'no', 'off', 'disabled', ''], true)) {
            return false;
        }

        return $default;
    }

    private function storedOverride(Feature $feature, FeatureScope $scope, string $scopeId): ?bool
    {
        /** @var object{enabled: int|string}|null $row */
        $row = DB::selectOne(
            'SELECT `enabled`
               FROM `feature_flag_overrides`
               WHERE `flag` = ? AND `scope_type` = ? AND `scope_id` = ?',
            [$feature->value, $scope->value, $scopeId],
        );

        return $row === null ? null : ((int) $row->enabled) === 1;
    }

    private function overrideCount(Feature $feature): int
    {
        /** @var object{total: int|string}|null $row */
        $row = DB::selectOne(
            'SELECT COUNT(*) AS total FROM `feature_flag_overrides` WHERE `flag` = ?',
            [$feature->value],
        );

        return $row === null ? 0 : (int) $row->total;
    }
}
