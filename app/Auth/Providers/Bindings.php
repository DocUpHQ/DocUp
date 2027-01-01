<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Access\PolicyLinter;
use App\Access\ReaderPolicies;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Providers\Oidc\AuthorisationRequest;
use App\Auth\Providers\Oidc\OidcExchange;
use App\Auth\Providers\Saml\SamlExchange;
use App\Auth\RoleResolver;
use App\Auth\Scope;
use App\Credentials\EnvelopeCipher;
use App\Credentials\SealedSecret;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Models\Project;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Readers\PasswordReaders;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Tls\CertificateStore;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * §8.12.3's binding resolution: the only class that reads or writes
 * `auth_provider_bindings`.
 *
 * > "Bindings MUST be scoped at installation, organisation or project level
 * > with **most-specific-of-type** resolution, so one installation Okta binding
 * > serves 200 projects while project 201 brings its own Entra tenant."
 *
 * ## 🛑 "Most specific **of type**", which is not "most specific"
 *
 * The three words carry the whole design. Resolution is per **driver type**, so
 * a project that configures its own `password` binding keeps the installation's
 * `oidc` one — it does not shadow it. Plain most-specific-wins would mean
 * configuring anything at project scope silently removed everything the
 * installation offered, and the first reader to notice would be one who could
 * no longer sign in.
 *
 * So the resolved set is: for each type, the project's if it has one, else the
 * organisation's, else the installation's.
 *
 * ## 🛑 Secrets are opened per binding and never cached
 *
 * The resolved **set** is cached on the project's authz epoch, because it is a
 * query on the hot path. The opened secrets are not: §8.12.2's "envelope-
 * encrypted secrets no API or UI ever returns" is a statement about where the
 * plaintext may exist, and a cache is a place it must not. So the cache holds
 * rows and {@see self::contextFor()} opens on demand.
 */
final readonly class Bindings
{
    /**
     * @param  EnvelopeCipher  $cipher  seals a binding's secrets at rest and opens
     *                                  them on demand
     * @param  PasswordReaders  $passwordReaders  ends the sessions an old password
     *                                            opened, when the password changes
     */
    public function __construct(
        private EnvelopeCipher $cipher,
        private PasswordReaders $passwordReaders,
    ) {}

    /**
     * 🛑 Every binding that bears on a project, most specific of each type.
     *
     * Cached on the project's `authz_epoch`, which §10.8 bumps on a "policy,
     * rule, **binding**, visibility change" — so a binding edit takes effect on
     * the next request with no purge, exactly as a policy edit does. The epoch
     * is in the key, so a bump addresses a key that has never been written and
     * there is no stale entry to read.
     *
     * 🛑 `DB::table`, not Eloquent: the serving path declares no tenant context
     * and an installation-scoped binding has a NULL `organisation_id`, which
     * §8.2.1's global scope would filter away — the same reason
     * {@see RoleResolver} queries `role_assignments` directly.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string|null  $organisationId  raw 16 bytes
     * @return list<array<string, mixed>> the resolved rows: for each type, every
     *                                    one in service at its most specific scope
     */
    public function forProject(string $projectId, ?string $organisationId, int $authzEpoch): array
    {
        $key = 'authz:bindings:'.bin2hex($projectId).':'.$authzEpoch;

        /** @var list<array<string, mixed>> $rows */
        $rows = Cache::remember($key, 300, function () use ($projectId, $organisationId): array {
            /*
             * 🛑 Only bindings in service (RM-438): `active`, and `degraded`,
             * which keeps its place because §8.12.19 forbids falling back from
             * it. A draft, an unverified or a disabled binding serves nobody,
             * and ranking it hid the working one it was going to replace.
             *
             * Oldest first, by id, so which of two answers is never left to the
             * database.
             */
            $candidates = self::reaching($projectId, $organisationId)
                ->whereIn('state', array_map(static fn (BindingState $state): string => $state->value, BindingState::inService()))
                ->orderBy('id')
                ->get([
                    'id', 'scope_type', 'scope_id', 'organisation_id', 'realm', 'type', 'name',
                    'config', 'config_version', 'shareable', 'state', 'epoch',
                    'envelope_version', 'kek_fingerprint', 'wrapped_key', 'ciphertext',
                ]);

            /*
             * 🛑 Most specific **of type**, decided by a rank rather than by an
             * ordered query — so the rule is readable here and does not depend
             * on a `CASE` expression in SQL that a future index change could
             * reorder.
             */
            $rank = ['installation' => 0, 'organisation' => 1, 'project' => 2];
            $best = [];

            foreach ($candidates as $row) {
                $type = (string) $row->type;
                $scope = (string) $row->scope_type;
                $weight = $rank[$scope] ?? -1;

                if ($weight < 0) {
                    /*
                     * A scope this code has not been taught. Skipped rather
                     * than ranked, because an unranked scope that sorted first
                     * would silently become the most specific.
                     */
                    continue;
                }

                /*
                 * 🛑 §8.12.4 on the read path too (L-08). A row the
                 * write path refuses, such as an organisation-scope `ldap`
                 * binding written by an older release or by hand, is not used. It
                 * would otherwise outrank the installation's own binding of the
                 * type, which is the binding the requirement says is the only
                 * one there may be. A type this installation does not register
                 * is left to the code after this, as before: the rule is about
                 * the three drivers it names.
                 */
                if (in_array($type, DriverRegistry::types(), true) && ! DriverRegistry::scopePermits($type, $scope)) {
                    continue;
                }

                $existing = $best[$type] ?? null;

                if ($existing === null || $weight > $existing['weight']) {
                    $best[$type] = ['weight' => $weight, 'rows' => [(array) $row]];
                } elseif ($weight === $existing['weight']) {
                    // Two of a type at one scope are both in force: a rule may name either (§12.3).
                    $best[$type]['rows'][] = (array) $row;
                }
            }

            return array_merge(...array_values(array_map(
                static fn (array $entry): array => $entry['rows'],
                $best,
            )));
        });

        return $rows;
    }

    /**
     * The bindings that reach a project and serve nobody at the moment: drafts,
     * and the unverified and disabled ones. For {@see PolicyLinter}, which tells
     * an operator that a rule names one of these and not that it is missing.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string|null  $organisationId  raw 16 bytes
     * @return array<string, string> type, by id as UUID text
     */
    public function outOfService(string $projectId, ?string $organisationId): array
    {
        $types = [];

        foreach (self::reaching($projectId, $organisationId)
            ->whereNotIn('state', array_map(static fn (BindingState $state): string => $state->value, BindingState::inService()))
            ->get(['id', 'type']) as $row) {
            $types[Uuid::toText((string) $row->id)] = (string) $row->type;
        }

        return $types;
    }

    /** Every binding whose scope covers a project (§8.12.3), in any state. */
    private static function reaching(string $projectId, ?string $organisationId): Builder
    {
        return DB::table('auth_provider_bindings')->where(static function (Builder $query) use ($projectId, $organisationId): void {
            $query->where('scope_type', 'installation')
                ->orWhere(static fn (Builder $q): Builder => $q->where('scope_type', 'project')->where('scope_id', $projectId));

            if ($organisationId !== null) {
                $query->orWhere(static fn (Builder $q): Builder => $q->where('scope_type', 'organisation')->where('scope_id', $organisationId));
            }
        });
    }

    /**
     * 🛑 §10.8: a binding change is one of the causes of an `authz_epoch` bump,
     * for every project the binding reaches (RM-430). Called in the transaction
     * of the write it is about.
     *
     * {@see self::forProject()} is cached under that epoch and a grant carries
     * it, so without this a disabled provider went on signing readers in for
     * five minutes, a leaked password that had just been replaced went on
     * opening sessions, and grants already out lasted up to ten.
     */
    private static function settle(string $bindingId, ?string $actorId = null): void
    {
        $row = DB::table('auth_provider_bindings')->where('id', $bindingId)->first(['scope_type', 'scope_id', 'organisation_id']);
        $reach = $row === null ? null : Scope::tryFrom((string) $row->scope_type);

        if ($row !== null && $reach !== null) {
            Invalidation::bumpAuthzWithin(
                reach: $reach,
                scopeId: is_string($row->scope_id) ? $row->scope_id : null,
                cause: 'binding',
                organisationId: is_string($row->organisation_id) ? $row->organisation_id : null,
                actorId: $actorId,
            );
        }
    }

    /**
     * One resolved row as a driver sees it, with its secrets opened.
     *
     * 🛑 **Opened here and nowhere else**, and a failure to open is a
     * **degraded** binding rather than an exception.
     *
     * The direction is §8.12.19's: a binding whose envelope will not open —
     * `APP_KEY` rotated without `APP_PREVIOUS_KEYS`, a restored database
     * without its key — cannot authenticate anybody, and the choice is between
     * denying with a 503 that names the binding and crashing the request. A
     * crash is a 500 with no explanation on every page of a project; a
     * degraded binding is §8.12.19's own answer, with a health page.
     *
     * @param  array<string, mixed>  $row
     */
    public function contextFor(array $row): BindingContext
    {
        $id = is_string($row['id'] ?? null) ? $row['id'] : '';
        $type = is_string($row['type'] ?? null) ? $row['type'] : '';
        $state = BindingState::tryFrom(is_string($row['state'] ?? null) ? $row['state'] : '')
            /*
             * 🛑 An unrecognised state is `disabled`, the safest of the five: a
             * column value this code has not been taught must authenticate
             * nobody, and `degraded` would raise an operator alert for a row
             * that may simply be from a future version.
             */
            ?? BindingState::Disabled;

        $config = [];

        if (is_string($row['config'] ?? null)) {
            $decoded = json_decode((string) $row['config'], true, 8);
            $config = is_array($decoded) ? $decoded : [];
        }

        $secrets = [];

        if (is_string($row['ciphertext'] ?? null) && $row['ciphertext'] !== '') {
            try {
                $secrets = $this->cipher->open(
                    new SealedSecret(
                        is_numeric($row['envelope_version'] ?? null) ? (int) $row['envelope_version'] : 0,
                        is_string($row['kek_fingerprint'] ?? null) ? $row['kek_fingerprint'] : '',
                        is_string($row['wrapped_key'] ?? null) ? $row['wrapped_key'] : '',
                        (string) $row['ciphertext'],
                    ),
                    self::aad($id),
                );
            } catch (\Throwable $sealed) {
                /*
                 * 🛑 Degraded, not thrown. See the method note: §8.12.19 has an
                 * answer for a provider that cannot currently work, and it is a
                 * 503 naming the binding rather than a 500 naming nothing.
                 * Counted (RM-238): a KEK rotated without its predecessor
                 * degrades every binding at once, and that must reach an alert.
                 */
                SwallowedErrors::report(SwallowSite::BindingSecretsOpen, $sealed);
                $state = BindingState::Degraded;
                $secrets = [];
            }
        }

        return new BindingContext(
            id: $id,
            type: $type,
            name: is_string($row['name'] ?? null) ? $row['name'] : '',
            config: $config,
            secrets: $secrets,
            state: $state,
            shareable: (bool) ($row['shareable'] ?? false),
            projectId: ($row['scope_type'] ?? null) === 'project' && is_string($row['scope_id'] ?? null)
                ? $row['scope_id']
                : null,
            organisationId: is_string($row['organisation_id'] ?? null) ? $row['organisation_id'] : null,
            epoch: is_numeric($row['epoch'] ?? null) ? (int) $row['epoch'] : 0,
        );
    }

    /**
     * Create a binding, in `draft`.
     *
     * 🛑 §8.12.19's default, and the reason it is not a parameter: a binding
     * that could be created `active` would be a binding created without the
     * probe and the test login the requirement demands. The only way to
     * `active` is through {@see self::transition()}, which checks both.
     *
     * @param  array<string, mixed>  $config  non-secret
     * @param  array<string, string>  $secrets  sealed before storage; never
     *                                          returned by anything afterwards
     * @param  'installation'|'organisation'|'project'  $scopeType
     *
     * @throws BindingRefused
     */
    public function create(
        string $scopeType,
        ?string $scopeId,
        string $type,
        string $name,
        array $config = [],
        array $secrets = [],
        ?string $organisationId = null,
        bool $shareable = false,
        ?string $actorId = null,
    ): string {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($scopeType, $scopeId, $type, $name, $config, $secrets, $organisationId, $shareable, $actorId): string {
            /*
             * 🛑 §8.12.4's two gates — the driver's own capability and the
             * installation's restriction — before anything is written.
             */
            $driver = DriverRegistry::permittedAt($type, $scopeType);

            $normalised = $driver->validate($config);

            if ($type === 'oidc') {
                // §8.12.18 (RM-439): this provider answers at the binding's own address. See AuthorisationRequest.
                $normalised[AuthorisationRequest::CALLBACK] = AuthorisationRequest::OWN_CALLBACK;
            }

            $id = Uuid::toBytes(Uuid::v7());

            $row = [
                'id' => $id,
                'organisation_id' => $organisationId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'type' => $type,
                'name' => mb_substr($name, 0, 120),
                'config' => (string) json_encode($normalised),
                'config_version' => 1,
                'shareable' => $shareable,
                'state' => BindingState::Draft->value,
                'epoch' => 1,
                'created_at' => now()->format('Y-m-d H:i:s.v'),
                'updated_at' => now()->format('Y-m-d H:i:s.v'),
            ];

            $secrets = self::secretsFor($type, $secrets);

            if ($secrets !== []) {
                $sealed = $this->cipher->seal($secrets, self::aad($id));

                $row['envelope_version'] = $sealed->version;
                $row['kek_fingerprint'] = $sealed->kekFingerprint;
                $row['wrapped_key'] = $sealed->wrappedKey;
                $row['ciphertext'] = $sealed->ciphertext;
            }

            DB::table('auth_provider_bindings')->insert($row);

            Audit::record(
                action: 'authz.binding.created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'auth_provider_binding',
                subjectId: $id,
                /*
                 * 🛑 §8.22.5: identifiers and fixed vocabulary. The config is not
                 * here — a client id is non-secret but it is still somebody's
                 * tenant identifier, and the audit chain is not the place to copy
                 * a configuration into.
                 */
                payload: ['type' => $type, 'scope' => $scopeType, 'state' => BindingState::Draft->value],
            );

            /*
             * §8.18.1's "new IdP binding created", for the organisation's owners
             * (RM-192). A new way to sign in to their organisation is the event
             * an owner who did not make it most needs to hear about. An
             * installation binding has no organisation, so no organisation's
             * owners to tell, and is not dispatched here.
             */
            if ($organisationId !== null) {
                app(Notifications::class)->dispatch(
                    event: NotificationEvent::IdpBindingCreated,
                    organisationId: $organisationId,
                    data: ['identifier' => $type],
                );
            }

            return $id;
        });
    }

    /**
     * 🛑 §8.12.19's progression, enforced.
     *
     * Three refusals, each with its own reason code and each one an operator
     * would otherwise reach for:
     *
     * - a transition the state machine does not allow
     *   ({@see BindingState::mayTransitionTo()});
     * - `verifying → active` **without a passed probe**;
     * - `verifying → active` **without a human test login**.
     *
     * The last two are the requirement's "and": "MUST NOT leave `verifying`
     * until an automated probe passes **and** a human completes a test login".
     *
     * @throws BindingRefused
     */
    public function transition(
        string $bindingId,
        BindingState $next,
        ?string $actorId = null,
        ?string $cause = null,
    ): void {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($bindingId, $next, $actorId, $cause): void {
            // Locked, so a probe finishing meanwhile cannot change the state under this decision (RM-787, B04-16).
            $row = DB::table('auth_provider_bindings')
                ->where('id', $bindingId)
                ->lockForUpdate()
                ->first(['organisation_id', 'state', 'probe', 'verified_by', 'verified_at', 'type']);

            if ($row === null) {
                throw BindingRefused::of(BindingRejection::UnknownDriver, 'no such binding');
            }

            $current = BindingState::tryFrom((string) $row->state) ?? BindingState::Disabled;

            if (! $current->mayTransitionTo($next)) {
                throw BindingRefused::of(
                    BindingRejection::TransitionNotPermitted,
                    $current->value.' → '.$next->value.' is not a permitted transition (§8.12.19)',
                );
            }

            if ($next === BindingState::Active) {
                $probe = is_string($row->probe) ? json_decode((string) $row->probe, true, 8) : null;

                if (! is_array($probe) || ($probe['passed'] ?? false) !== true) {
                    throw BindingRefused::of(
                        BindingRejection::TransitionNotPermitted,
                        'a binding may not become active until its probe passes (§8.12.19)',
                    );
                }

                if ($row->verified_by === null || $row->verified_at === null) {
                    throw BindingRefused::of(
                        BindingRejection::TransitionNotPermitted,
                        'a binding may not become active until a human completes a test login (§8.12.19)',
                    );
                }
            }

            /*
             * 🛑 Back to verifying from disabled, degraded or active, the old
             * proofs go. A binding verified in January, disabled, and given a
             * new secret in June went straight back to active on January's
             * probe and test login (RM-787, B04-6).
             */
            $reproving = $next === BindingState::Verifying && $current !== BindingState::Draft && $current !== BindingState::Verifying;

            DB::transaction(static function () use ($bindingId, $next, $current, $actorId, $reproving): void {
                DB::table('auth_provider_bindings')->where('id', $bindingId)->update([
                    ...($reproving ? ['probe' => null, 'verified_by' => null, 'verified_at' => null] : []),
                    'state' => $next->value,
                    /*
                     * 🛑 Entering `active` clears the failure counter, so the five
                     * failures that degraded a binding last month do not degrade it
                     * again on its first blip this month.
                     */
                    'probe_failures' => $next === BindingState::Active ? 0 : DB::raw('`probe_failures`'),
                    'epoch' => DB::raw('`epoch` + 1'),
                    'updated_at' => now()->format('Y-m-d H:i:s.v'),
                ]);

                if ($current->isInService() || $next->isInService()) {
                    self::settle($bindingId, $actorId);
                }
            });

            Audit::record(
                action: 'authz.binding.state_changed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: is_string($row->organisation_id) ? $row->organisation_id : null,
                actorId: $actorId,
                subjectType: 'auth_provider_binding',
                subjectId: $bindingId,
                payload: [
                    'from' => $current->value,
                    'to' => $next->value,
                    'cause' => $cause ?? 'operator',
                ],
            );
        });
    }

    /**
     * 🛑 §8.12.19's human half: record that somebody completed a test login.
     *
     * Its own method, and it takes a `User`'s id rather than a boolean, because
     * "who said this provider works" is the question an incident asks and a
     * boolean cannot answer.
     */
    public function recordTestLogin(string $bindingId, string $userId): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($bindingId, $userId): void {
            $organisationId = DB::table('auth_provider_bindings')->where('id', $bindingId)->value('organisation_id');

            DB::table('auth_provider_bindings')->where('id', $bindingId)->update([
                'verified_by' => $userId,
                'verified_at' => now()->format('Y-m-d H:i:s.v'),
                'updated_at' => now()->format('Y-m-d H:i:s.v'),
            ]);

            Audit::record(
                action: 'authz.binding.test_login',
                actorType: ActorType::User,
                // On the binding's organisation's chain: it was on the
                // installation's, where the organisation's auditor cannot see it.
                organisationId: is_string($organisationId) ? $organisationId : null,
                actorId: $userId,
                subjectType: 'auth_provider_binding',
                subjectId: $bindingId,
                payload: ['result' => 'passed'],
            );
        });
    }

    /**
     * Run a binding's probe and record the verdict.
     *
     * 🛑 **Consecutive** failures degrade it, and the counter resets on a pass.
     * One failed probe is a network and {@see BindingState::DEGRADE_AFTER_FAILURES}
     * is a provider — degrading on the first would make every transient DNS
     * blip take a project's documentation offline with a 503, which is the
     * behaviour operators disable a feature to escape.
     */
    /**
     * One binding, by id, as a driver context.
     *
     * 🛑 **Not cached**, unlike {@see self::forProject()}. This exists for
     * the OIDC callback, which resolves the binding a stored exchange
     * names — a login completes against the binding's state *now*, not as some
     * earlier request's epoch saw it. A binding degraded or disabled while the
     * reader was at their identity provider must deny, which is §8.12.19, and
     * a cache keyed on `authz_epoch` would hold the stale answer for its five
     * minutes.
     *
     * One indexed read per login, which is not a hot path: the reader has just
     * made several round trips to somebody else's directory.
     *
     * @param  string  $bindingId  raw 16 bytes
     */
    public function byId(string $bindingId): ?BindingContext
    {
        $row = DB::table('auth_provider_bindings')
            ->where('id', $bindingId)
            ->first([
                'id', 'scope_type', 'scope_id', 'organisation_id', 'type', 'name',
                'config', 'shareable', 'state', 'epoch',
                'envelope_version', 'kek_fingerprint', 'wrapped_key', 'ciphertext',
            ]);

        return $row === null ? null : $this->contextFor((array) $row);
    }

    /**
     * Whether a binding is `active`, reading its state and nothing else.
     *
     * §8.24.8 (RM-361): an agent's grant is refused on its next request once
     * the binding its reader signed in through is disabled, degraded or gone.
     * Read on every such request, so it touches no secret: one indexed read
     * of one column.
     *
     * @param  string  $bindingId  raw 16 bytes
     */
    public function isActive(string $bindingId): bool
    {
        return DB::table('auth_provider_bindings')->where('id', $bindingId)->value('state') === BindingState::Active->value;
    }

    /**
     * What an operator calls each of these bindings, and nothing else of them.
     *
     * @param  list<string>  $bindingIds  raw 16 bytes each
     * @return array<string, string> by id; a binding that is gone is absent
     */
    public function namesOf(array $bindingIds): array
    {
        $names = [];

        foreach ($bindingIds === [] ? [] : DB::table('auth_provider_bindings')->whereIn('id', $bindingIds)->get(['id', 'name']) as $row) {
            $names[(string) $row->id] = (string) $row->name;
        }

        return $names;
    }

    /**
     * The binding types an agent's reader may sign in through (§8.24.8):
     * those that establish a reader identity. `portal_session` is the
     * dashboard's own sign-in and is offered whether or not a row names it.
     */
    public const array AGENT_SIGN_IN_TYPES = ['oidc', 'saml', 'password'];

    /**
     * §8.24.8's sign-in choices for an agent: the organisation's active,
     * identity-bearing bindings of installation or organisation scope.
     *
     * 🛑 Never a project's own binding. "A project reachable only through a
     * project-scoped binding is reachable by agents only through a reader
     * token": a grant reaches the whole organisation, and a project's own
     * provider vouches for that project's readers only.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @return list<BindingContext> installation scope first, then by name
     */
    public function forAgents(string $organisationId): array
    {
        $rows = DB::table('auth_provider_bindings')
            ->whereIn('type', self::AGENT_SIGN_IN_TYPES)
            ->where(static function ($query) use ($organisationId): void {
                $query->where('scope_type', 'installation')
                    ->orWhere(static function ($scoped) use ($organisationId): void {
                        $scoped->where('scope_type', 'organisation')->where('scope_id', $organisationId);
                    });
            })
            ->orderByRaw("scope_type = 'organisation'")
            ->orderBy('name')
            ->get([
                'id', 'scope_type', 'scope_id', 'organisation_id', 'type', 'name',
                'config', 'shareable', 'state', 'epoch',
                'envelope_version', 'kek_fingerprint', 'wrapped_key', 'ciphertext',
            ]);

        $contexts = [];

        foreach ($rows as $row) {
            $context = $this->contextFor((array) $row);

            if ($context->isUsable() && DriverRegistry::scopePermits($context->type, (string) $row->scope_type)) {
                $contexts[] = $context;
            }
        }

        return $contexts;
    }

    /**
     * Run a binding's own probe and record the result. Consecutive failures
     * degrade an active binding, and a pass moves a degraded one back to
     * verifying. A binding that is gone, or has no driver, fails the probe
     * rather than throwing.
     *
     * @param  string  $bindingId  raw 16 bytes
     */
    public function probe(string $bindingId): ProbeResult
    {
        $row = DB::table('auth_provider_bindings')
            ->where('id', $bindingId)
            ->first([
                'id', 'scope_type', 'scope_id', 'organisation_id', 'type', 'name',
                'config', 'shareable', 'state', 'epoch',
                'envelope_version', 'kek_fingerprint', 'wrapped_key', 'ciphertext',
            ]);

        if ($row === null) {
            return ProbeResult::fail('no such binding');
        }

        $driver = DriverRegistry::for((string) $row->type);

        if ($driver === null) {
            return ProbeResult::fail('no driver is registered for type "'.$row->type.'"');
        }

        $context = $this->contextFor((array) $row);
        $result = $driver->probe($context);

        $state = BindingState::tryFrom((string) $row->state) ?? BindingState::Disabled;

        /*
         * 🛑 `is_numeric` then cast, never a bare cast of a query-builder
         * value, and level 9 refuses the cast outright.
         * A `value()` returns `mixed`, and a NULL column cast to int is 0,
         * which would silently reset the failure counter on every probe of a
         * row whose counter had never been written.
         */
        $previous = $result->passed
            ? 0
            : DB::table('auth_provider_bindings')->where('id', $bindingId)->value('probe_failures');

        $failures = $result->passed
            ? 0
            : (is_numeric($previous) ? (int) $previous : 0) + 1;

        DB::table('auth_provider_bindings')->where('id', $bindingId)->update([
            'probe' => (string) json_encode($result->toArray()),
            'probe_failures' => $failures,
            'updated_at' => now()->format('Y-m-d H:i:s.v'),
        ]);

        /*
         * 🛑 The two automatic transitions, and they are the only two.
         *
         * `active → degraded` on repeated failure, and `degraded → verifying`
         * on a pass. Note what the second is **not**: it is not
         * `degraded → active`. §8.12.19 requires a human test login to reach
         * `active`, and a provider that recovered has unproven configuration
         * again — the probe says the installation can reach it, not that a
         * person can get in.
         */
        if ($state === BindingState::Active && ! $result->passed && $failures >= BindingState::DEGRADE_AFTER_FAILURES) {
            $this->forceState($bindingId, BindingState::Active, BindingState::Degraded, 'probe_failed');
        }

        if ($state === BindingState::Degraded && $result->passed) {
            $this->forceState($bindingId, BindingState::Degraded, BindingState::Verifying, 'probe_recovered');
        }

        return $result;
    }

    /**
     * A binding's state, read alone: for a reader session that has to know
     * whether the method that signed it in still vouches for it (RM-484).
     *
     * 🛑 A binding that is gone, or a state this code has not been taught,
     * reads as `disabled`, which vouches for nobody.
     *
     * @param  string  $bindingId  raw 16 bytes
     */
    public static function stateOf(string $bindingId): BindingState
    {
        $state = DB::table('auth_provider_bindings')->where('id', $bindingId)->value('state');

        return BindingState::tryFrom(is_string($state) ? $state : '') ?? BindingState::Disabled;
    }

    /**
     * The names of every binding in one state, across the installation: for
     * doctor's sign-in methods check (RM-500).
     *
     * @return list<string>
     */
    public static function namesIn(BindingState $state): array
    {
        return array_values(array_filter(
            DB::table('auth_provider_bindings')->where('state', $state->value)->orderBy('name')->pluck('name')->all(),
            'is_string',
        ));
    }

    /**
     * Every binding of one type, by id, across the installation: for
     * housekeeping that belongs to a driver (RM-494).
     *
     * @return list<string> raw 16 bytes each
     */
    public static function idsOfType(string $type): array
    {
        return array_values(array_filter(
            DB::table('auth_provider_bindings')->where('type', $type)->pluck('id')->all(),
            'is_string',
        ));
    }

    /**
     * 🛑 RM-683 (§8.22.6): free an organisation's sign-in methods for its
     * purge. Their credentials, the identities they vouched for and their
     * pending sign-ins are deleted, so the organisation's cascade can take
     * the bindings. §8.12.19 forbids deleting a binding something still
     * names, which is why those keys RESTRICT; the organisation's cascade
     * reached the bindings first and refused the whole delete, which
     * stopped every retention sweep. An ordinary deletion is still refused.
     */
    public function releaseOrganisation(string $organisationId): void
    {
        /** @var list<string> $ids */
        $ids = DB::table('auth_provider_bindings')->where('organisation_id', $organisationId)->pluck('id')->all();

        $this->releaseBindings($ids, deleteThem: false);
    }

    /**
     * 🛑 RM-685 (§8.22.6): a purged project's own sign-in methods go with it:
     * their sealed secrets, the reader identities they vouched for (and those
     * readers' names and sessions), their credentials and pending sign-ins.
     * They hung from the organisation only, so a purged project left its
     * identity provider's client secret and its readers behind for as long as
     * the organisation lasted, out of reach of every page and command.
     *
     * @param  string  $projectId  raw 16 bytes
     */
    public function releaseProject(string $projectId): void
    {
        /** @var list<string> $ids */
        $ids = DB::table('auth_provider_bindings')->where('scope_type', 'project')->where('scope_id', $projectId)->pluck('id')->all();

        $this->releaseBindings($ids, deleteThem: true);
    }

    /**
     * What holds these bindings in place, deleted; then the bindings, when asked.
     *
     * @param  list<string>  $ids  raw 16 bytes each
     */
    private function releaseBindings(array $ids, bool $deleteThem): void
    {
        if ($ids === []) {
            return;
        }

        foreach ($ids as $id) {
            app(OidcExchange::class)->forgetBinding($id);
            app(SamlExchange::class)->forgetBinding($id);
        }

        DB::table(ReaderCredentials::TABLE)->whereIn('binding_id', $ids)->delete();
        DB::table('reader_identities')->whereIn('binding_id', $ids)->delete();

        if ($deleteThem) {
            DB::table('auth_provider_bindings')->whereIn('id', $ids)->delete();
        }
    }

    /**
     * Delete a binding, refusing while a policy rule names it.
     *
     * 🛑 §8.12.19: "A referenced binding MUST NOT be deletable." A rule names
     * a binding inside its JSON requirement, which no foreign key covers, so
     * this is the only check there is (RM-487). Without it a binding nobody
     * had signed in through yet, or one of the types that leave no row, was
     * deleted and the rule naming it refused its readers for ever, with
     * nothing said until the nightly linter ran.
     *
     * 🛑 Readers are a different matter. Every sign-in leaves a reader
     * identity, and nothing else removes one, so a used binding could never
     * be deleted and the message told the operator to revoke what revoking
     * does not remove. So a binding still in use is refused with the way out:
     * disable it, which signs its readers out at once, and then delete it,
     * which removes its readers' identities, their sessions and their
     * credentials in the same transaction. The audit log keeps when each was
     * issued and revoked.
     *
     * @throws BindingRefused
     */
    public function delete(string $bindingId, ?string $actorId = null): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($bindingId, $actorId): void {
            $naming = app(ReaderPolicies::class)->rulesNamingBinding($bindingId);

            if ($naming !== []) {
                throw BindingRefused::of(
                    BindingRejection::StillReferenced,
                    count($naming).' policy rule(s) name this binding ('.implode(', ', $naming)
                    .'); remove or change them first (§8.12.19)',
                );
            }

            $row = DB::table('auth_provider_bindings')->where('id', $bindingId)->first(['organisation_id', 'state']);
            $organisationId = $row?->organisation_id;
            $disabled = $row !== null && $row->state === BindingState::Disabled->value;

            $credentials = DB::table('reader_credentials')->where('binding_id', $bindingId)->count();
            $identities = DB::table('reader_identities')->where('binding_id', $bindingId)->count();

            if (($credentials > 0 || $identities > 0) && ! $disabled) {
                throw BindingRefused::of(
                    BindingRejection::StillReferenced,
                    'this binding has '.$credentials.' credential(s) and '.$identities
                    .' reader identity(ies); disable it first, which signs its readers out, then delete it (§8.12.19)',
                );
            }

            /*
             * A sign-in attempt keeps its exchange row for an hour past expiry,
             * and the row's key restricts this delete. An active binding with
             * no readers was refused by MySQL as a 500 for that hour (RM-782,
             * B36-7). Spent and expired attempts are let go; one still in
             * progress is a refusal that says so, unless the binding is
             * disabled, which has already stopped it.
             */
            $inProgress = app(OidcExchange::class)->inProgress($bindingId) + app(SamlExchange::class)->inProgress($bindingId);

            if ($inProgress > 0 && ! $disabled) {
                throw BindingRefused::of(
                    BindingRejection::StillReferenced,
                    $inProgress.' sign-in(s) through this binding are in progress; disable it first, or try again in ten minutes (§8.12.19)',
                );
            }

            DB::transaction(static function () use ($bindingId, $actorId, $disabled): void {
                // Before the row goes, because it says which projects it reached.
                self::settle($bindingId, $actorId);

                // Sign-ins in flight first: their foreign keys restrict the delete.
                app(OidcExchange::class)->forgetBinding($bindingId);
                app(SamlExchange::class)->forgetBinding($bindingId);

                if ($disabled) {
                    DB::table('reader_credentials')->where('binding_id', $bindingId)->delete();
                    // Their sessions go with them (`docs_sessions` cascades).
                    DB::table('reader_identities')->where('binding_id', $bindingId)->delete();
                }

                DB::table('auth_provider_bindings')->where('id', $bindingId)->delete();
            });

            Audit::record(
                action: 'authz.binding.deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: is_string($organisationId) ? $organisationId : null,
                actorId: $actorId,
                subjectType: 'auth_provider_binding',
                subjectId: $bindingId,
                payload: [
                    'result' => 'deleted',
                    'credentials_removed' => (string) ($disabled ? $credentials : 0),
                    'identities_removed' => (string) ($disabled ? $identities : 0),
                ],
            );
        });
    }

    /**
     * 🛑 A `password` binding's secret is its **hash**, never the password
     * (§8.12.16: Argon2id at the configured parameters). The password driver
     * reads `password_hash`; an operator types a password. So a `password`
     * key is hashed into `password_hash` here, on the way into the envelope,
     * and the plaintext is dropped — no interface has to know the driver's
     * storage format, and no interface can store the plaintext by mistake
     * (RM-2: the API, CLI and dashboard all pass through here).
     *
     * @param  array<string, string>  $secrets
     * @return array<string, string>
     */
    private static function secretsFor(string $type, array $secrets): array
    {
        if ($type !== 'password' || ! isset($secrets['password'])) {
            return $secrets;
        }

        $secrets['password_hash'] = Hash::make($secrets['password']);
        unset($secrets['password']);

        return $secrets;
    }

    /**
     * Seal a binding's secrets, replacing whatever was there.
     *
     * 🛑 Bumps `config_version` and `epoch`, so a cached resolution and a
     * cached driver instance are both addressed differently on the next
     * request — no purge, the mechanism §10.8 uses throughout.
     *
     * @param  array<string, string>  $secrets
     */
    public function setSecrets(string $bindingId, array $secrets, ?string $actorId = null): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($bindingId, $secrets, $actorId): void {
            $row = DB::table('auth_provider_bindings')->where('id', $bindingId)->first(['type', 'organisation_id']);
            $type = $row?->type;
            $secrets = self::secretsFor(is_string($type) ? $type : '', $secrets);

            $sealed = $this->cipher->seal($secrets, self::aad($bindingId));

            DB::transaction(function () use ($bindingId, $sealed, $type, $secrets, $actorId): void {
                DB::table('auth_provider_bindings')->where('id', $bindingId)->update([
                    /*
                     * 🛑 A new secret has been tried by nobody, so the proofs of the
                     * old one go. An active binding stays active, since a rotation
                     * must not take sign-in offline, but once disabled or degraded it
                     * comes back only through a new probe and test login (RM-787,
                     * B04-6).
                     */
                    'probe' => null,
                    'verified_by' => null,
                    'verified_at' => null,
                    'envelope_version' => $sealed->version,
                    'kek_fingerprint' => $sealed->kekFingerprint,
                    'wrapped_key' => $sealed->wrappedKey,
                    'ciphertext' => $sealed->ciphertext,
                    'config_version' => DB::raw('`config_version` + 1'),
                    'epoch' => DB::raw('`epoch` + 1'),
                    'updated_at' => now()->format('Y-m-d H:i:s.v'),
                ]);

                // Before the sessions end: until the epoch moves, the old password still opens new ones.
                self::settle($bindingId, $actorId);

                /*
                 * 🛑 A new password ends every session the old one opened (RM-51 C-05). A
                 * reader keeps a session after the credential page, so without this a rotation
                 * meant to remove the people who knew the old password would leave them reading
                 * until their sessions expired.
                 */
                if ($type === 'password' && isset($secrets['password_hash'])) {
                    $this->passwordReaders->endSessions($bindingId);
                }
            });

            Audit::record(
                action: 'authz.binding.secrets_set',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                // 🛑 The organisation's chain, which its auditor reads; the installation's hid a password change from them (RM-806, B20-9).
                organisationId: self::organisationOf($row?->organisation_id),
                actorId: $actorId,
                subjectType: 'auth_provider_binding',
                subjectId: $bindingId,
                /*
                 * 🛑 The **keys** only, never a value. An operator needs to know
                 * which secrets a binding holds; nobody needs the chain to hold
                 * one.
                 */
                payload: ['keys' => implode(',', array_keys($secrets))],
            );
        });
    }

    /** The binding's organisation as the audit chain keys it, or null for the installation. */
    private static function organisationOf(mixed $organisationId): ?string
    {
        return is_string($organisationId) && $organisationId !== '' ? $organisationId : null;
    }

    /** A state change the state machine did not authorise, for the two automatic ones. */
    private function forceState(string $bindingId, BindingState $expected, BindingState $next, string $cause): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($bindingId, $expected, $next, $cause): void {
            /*
             * 🛑 Only from the state the probe read. The probe's network calls
             * take seconds, and an operator who disabled the binding meanwhile
             * had it set to degraded, and later to verifying: their decision
             * silently undone (RM-787, B04-16). Nothing changed, nothing is
             * audited.
             */
            $changed = DB::transaction(static function () use ($bindingId, $expected, $next): int {
                $changed = DB::table('auth_provider_bindings')
                    ->where('id', $bindingId)
                    ->where('state', $expected->value)
                    ->update([
                        // A recovered provider is reachable, which says nothing of whether a person can get in.
                        ...($next === BindingState::Verifying ? ['verified_by' => null, 'verified_at' => null] : []),
                        'state' => $next->value,
                        'epoch' => DB::raw('`epoch` + 1'),
                        'updated_at' => now()->format('Y-m-d H:i:s.v'),
                    ]);

                if ($changed > 0) {
                    self::settle($bindingId);
                }

                return $changed;
            });

            if ($changed === 0) {
                return;
            }

            Audit::record(
                action: 'authz.binding.state_changed',
                actorType: ActorType::System,
                // On the organisation's chain, as above (RM-806, B04-10, B07-11).
                organisationId: self::organisationOf(DB::table('auth_provider_bindings')->where('id', $bindingId)->value('organisation_id')),
                subjectType: 'auth_provider_binding',
                subjectId: $bindingId,
                payload: ['to' => $next->value, 'cause' => $cause],
            );
        });
    }

    /**
     * 🛑 The envelope's additional authenticated data, binding a ciphertext to
     * its row.
     *
     * The argument {@see CertificateStore::aad()} makes: without it, a
     * ciphertext moved between two rows opens cleanly, and a binding would
     * authenticate readers with another binding's secret — with every row in
     * the database looking correct.
     */
    public static function aad(string $bindingId): string
    {
        return 'auth_provider_binding|'.bin2hex($bindingId);
    }

    /**
     * The id of a project-scoped binding with this exact name, uncached.
     *
     * 🛑 Deliberately bypasses {@see forProject()}'s 300-second cache, and
     * exists because that cache makes every other read here useless for
     * deciding whether a row is present *now*.
     *
     * A caller standing a binding up idempotently — {@see
     * \App\Docs\DogfoodProvisioner::publish()} is the first — must know
     * whether to create or adopt, and a cached answer from before the last
     * create says "absent" and produces a unique-constraint violation on the
     * second run. §8.12.4 reserves these tables to this namespace for reads as
     * well as writes, so the lookup belongs here rather than in the caller
     * reaching past the boundary.
     *
     * @param  Project|string  $project  the project, or its id as raw 16 bytes
     * @return string|null the binding id as raw 16 bytes, or null
     */
    public function idForName(Project|string $project, string $name): ?string
    {
        $projectId = $project instanceof Project ? $project->id : $project;

        $id = DB::table('auth_provider_bindings')
            ->where('scope_type', 'project')
            ->where('scope_id', $projectId)
            ->where('name', $name)
            ->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Every binding in scope for a project, as driver contexts.
     *
     * The one method the serving path calls.
     *
     * @return list<BindingContext>
     */
    public function contextsFor(Project|string $project, ?string $organisationId = null, int $authzEpoch = 0): array
    {
        $projectId = $project instanceof Project ? $project->id : $project;
        $organisationId ??= $project instanceof Project ? $project->organisation_id : null;

        return array_map(
            fn (array $row): BindingContext => $this->contextFor($row),
            $this->forProject($projectId, $organisationId, $authzEpoch),
        );
    }

    /**
     * A project's own bindings, oldest first, as rows, for the API.
     *
     * 🛑 Here because this namespace is the one reader of
     * `auth_provider_bindings` (§8.12.2): every column a caller could leak a
     * secret from passes through one place. The presenter that turns a row
     * into a response says only whether secrets exist.
     *
     * @return list<\stdClass>
     */
    public function rowsForProject(Project $project): array
    {
        return array_values(DB::table('auth_provider_bindings')
            ->where('scope_type', 'project')
            ->where('scope_id', $project->id)
            ->orderBy('created_at')
            ->get()
            ->all());
    }

    /**
     * One of the installation's own bindings, or null (RM-372).
     *
     * Installation scope only, so an id that names an organisation's or a
     * project's binding is null here.
     */
    public function rowForInstallation(string $reference): ?\stdClass
    {
        $id = Uuid::tryToBytes($reference);

        return $id === null ? null : DB::table('auth_provider_bindings')
            ->where('id', $id)
            ->where('scope_type', 'installation')
            ->first();
    }

    /**
     * The installation's own bindings, which serve every organisation
     * (§8.12.3, RM-411), oldest first.
     *
     * @return list<\stdClass>
     */
    public function rowsForInstallation(): array
    {
        return array_values(DB::table('auth_provider_bindings')
            ->where('scope_type', 'installation')
            ->orderBy('created_at')
            ->get()
            ->all());
    }

    /**
     * The bindings an organisation holds for every one of its projects
     * (RM-372), oldest first.
     *
     * Organisation scope only: a project's own bindings and the installation's
     * are listed where they are configured, so each is changed in one place.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @return list<\stdClass>
     */
    public function rowsForOrganisation(string $organisationId): array
    {
        return array_values(DB::table('auth_provider_bindings')
            ->where('scope_type', 'organisation')
            ->where('scope_id', $organisationId)
            ->orderBy('created_at')
            ->get()
            ->all());
    }

    /**
     * One of an organisation's own bindings, or null (RM-372).
     *
     * 🛑 Organisation scope and this organisation only: an id that names a
     * project's binding, the installation's or another organisation's is
     * null, as if it did not exist.
     *
     * @param  string  $organisationId  raw 16 bytes
     */
    public function rowForOrganisation(string $organisationId, string $reference): ?\stdClass
    {
        $id = Uuid::tryToBytes($reference);

        return $id === null ? null : DB::table('auth_provider_bindings')
            ->where('id', $id)
            ->where('scope_type', 'organisation')
            ->where('scope_id', $organisationId)
            ->first();
    }

    /**
     * One of a project's own bindings, by its textual id, or null — so another
     * project's binding, or another organisation's, is "not found".
     */
    public function rowForProject(Project $project, string $reference): ?\stdClass
    {
        $id = Uuid::tryToBytes($reference);

        return $id === null ? null : DB::table('auth_provider_bindings')
            ->where('id', $id)
            ->where('scope_type', 'project')
            ->where('scope_id', $project->id)
            ->first();
    }
}
