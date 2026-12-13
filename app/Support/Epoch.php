<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * 🛑 §10.8's invalidation registry — one registry, eight epochs.
 *
 * §10.8 opens with the reason it exists: "One registry, because ten
 * uncoordinated counters produce an irreproducible stale-authorisation bug.
 * Every epoch below MUST declare what bumps it, which caches key on it, its
 * maximum tolerated staleness, its fail-closed behaviour when the feed is
 * unavailable, and **one test proving a bump takes effect within its bound**."
 *
 * So each case here answers all five questions, beside the case rather than in a
 * document that drifts from it — the fifth by naming its test
 * ({@see self::provenBy()}). An epoch whose properties live somewhere else is
 * an epoch nobody can reason about at 3am, which is the only time anybody reads
 * about cache invalidation.
 *
 * 🛑 **Eight since Phase 40 (RM-50).** Phase 30 amended §10.8 with an eighth
 * row, `search_policy_generation`, and the code registry kept seven, so the
 * test that asserts every epoch declares §10.8's five answers could not see
 * the one §8.12.21's search gate turns on. A counter in the specification's
 * table and missing from this enum is the uncoordinated counter §10.8 exists to
 * prevent.
 *
 * **Declared is not the same as implemented.** §17 gives the registry to
 * Phase 04 and says it is "extended by each epoch's owning phase". Declaring an
 * epoch is not inventing a feature — it is recording a commitment the
 * specification already made, in the one place that is supposed to hold it.
 * {@see self::isImplemented()} says which are live, so the registry cannot
 * quietly imply protection that does not exist.
 */
enum Epoch: string
{
    /** §8.9.10: in the resolution cache key, so staleness is structurally 0. */
    case Routing = 'routing_epoch';

    /** §12: policy, rule, binding and visibility changes. */
    case Authz = 'authz_epoch';

    /** §8.12: reader deprovision, group change, session revoke. */
    case Identity = 'identity_epoch';

    /**
     * §8.13.3: privilege changes, for the dashboard session and the grant.
     *
     * One epoch held in two counters: `users.permission_epoch`, which a
     * dashboard session is stamped with, and `projects.permission_epoch`, a
     * term of the grant's combined epoch. {@see Invalidation::bumpPermission()}
     * moves both in one call.
     */
    case Permission = 'permission_epoch';

    /** §8.8.4: publish and rollback, for the manifest cache. */
    case Serving = 'serving_epoch';

    /** §8.16: reindex, for the search filter. */
    case SearchGeneration = 'search_generation';

    /** §8.12.21: policy writes, for search gating. */
    case PolicyGeneration = 'policy_generation';

    /**
     * §8.12.21: the policy generation the live index was built under.
     *
     * Written by a reindex, to the `policy_generation` the indexer read
     * **before** it wrote anything, so a policy write racing the pass leaves
     * this behind `policy_generation` and the gate closed.
     */
    case SearchPolicyGeneration = 'search_policy_generation';

    /** What bumps it (§10.8). */
    public function bumpedBy(): string
    {
        return match ($this) {
            self::Routing => 'domain, mount, redirect, version pointer change',
            self::Authz => 'policy, rule, binding, visibility change',
            self::Identity => 'reader deprovision, group change, session revoke',
            /*
             * 🛑 Wider than §10.8's "role assignment change", and the two
             * additions are amendments proposed in Phase 40 rather than
             * liberties. §8.2.9's inheritance flag adds or removes every
             * organisation role on a project without touching a row, and
             * §8.7.8 makes team membership a permission. §8.13.3 regenerates
             * "on privilege change", and both are one.
             */
            self::Permission => 'role assignment change, role inheritance change, team membership change',
            self::Serving => 'publish, rollback',
            self::SearchGeneration => 'reindex',
            self::PolicyGeneration => 'policy write',
            self::SearchPolicyGeneration => 'reindex, to the `policy_generation` read before the index is written',
        };
    }

    /** Which caches key on it (§10.8). */
    public function keys(): string
    {
        return match ($this) {
            self::Routing => 'resolution cache',
            self::Authz => 'decision caches, grant `ep`',
            self::Identity => 'grant `ep`',
            /*
             * 🛑 Not §10.8's "dashboard permission cache", because there is
             * none: RoleResolver reads `role_assignments` on every request.
             * What keys on it is the session identifier §8.13.3 regenerates
             * and, since Phase 40, the grant whose `members` level a role
             * confers. An amendment to §10.8's row is proposed to match.
             */
            self::Permission => 'dashboard session identifier, grant `ep`',
            self::Serving => 'manifest cache',
            self::SearchGeneration => 'search filter',
            self::PolicyGeneration => 'search gating',
            self::SearchPolicyGeneration => 'search gating — the comparand `policy_generation` is tested against',
        };
    }

    /**
     * Maximum tolerated staleness (§10.8).
     *
     * 🛑 The two zeroes are achieved structurally rather than promised.
     * `routing_epoch` is **in the cache key** (§8.9.10), so a bump addresses
     * different keys and there is no window in which a stale entry can be read
     * at all. `serving_epoch` moves under the §8.8.4 compare-and-swap, inside
     * the transaction holding the version row — so there is no moment at which
     * the pointer and the epoch disagree.
     *
     * An epoch whose staleness is "0" because something is *purged* promptly
     * would be a different and much weaker claim.
     */
    public function maxStaleness(): string
    {
        return match ($this) {
            self::Routing => '0 (in key)',
            self::Authz, self::Identity => '1 request at Tier A/B; grant TTL + feed interval at Tier C',
            /*
             * The dashboard half is §10.8's "1 request". The reader half is a
             * term of the grant, so it inherits the grant's bounds exactly as
             * `authz_epoch` and `identity_epoch` do.
             */
            self::Permission => '1 request in the dashboard and at Tier A/B; grant TTL + feed interval at Tier C',
            self::Serving => '0 (CAS)',
            self::SearchGeneration, self::PolicyGeneration, self::SearchPolicyGeneration => 'fail closed',
        };
    }

    /**
     * Whether an unavailable feed must fail closed (§10.8).
     *
     * 🛑 §8.12.21 makes the search epochs fail closed, and the asymmetry is
     * deliberate: a stale *routing* answer serves the wrong page, which is bad;
     * a stale *search gating* answer returns documents the reader may not read,
     * which is a disclosure. So search degrades to returning nothing rather than
     * to returning what it last knew.
     */
    public function failsClosed(): bool
    {
        return match ($this) {
            self::SearchGeneration, self::PolicyGeneration, self::SearchPolicyGeneration => true,
            default => false,
        };
    }

    /** The phase that owns the bumping behaviour (§17). */
    public function ownedByPhase(): string
    {
        return match ($this) {
            self::Routing => 'P04',
            self::Serving => 'P03',
            self::Authz => 'P21',
            self::Identity => 'P22',
            /*
             * P40, not P02. Phase 02 created `users.permission_epoch` and the
             * session it was meant to key, and nothing moved it until Phase 40
             * (RM-79). The registry names the phase that owns the behaviour,
             * and naming one that never had it is the mistake the
             * SearchGeneration note below records.
             */
            self::Permission => 'P40',
            self::SearchGeneration => 'P29',
            self::PolicyGeneration => 'P21',
            // P29's indexer captures it and P29's single UPDATE writes it.
            self::SearchPolicyGeneration => 'P29',
        };
    }

    /**
     * 🛑 The test proving a bump takes effect within its bound — §10.8's fifth
     * answer, as `Class::method`.
     *
     * Named here so the registry answers all five questions in one place, and
     * so a test can check that every named method exists: a renamed or deleted
     * proving test fails the build rather than leaving an epoch whose bound
     * nothing proves while the registry still claims one. The strings are
     * inert; nothing in the application loads them.
     */
    public function provenBy(): string
    {
        return match ($this) {
            self::Routing => 'Tests\Feature\Serving\InvalidationEpochTest::test_a_routing_bump_takes_effect_within_zero_requests',
            self::Authz => 'Tests\Feature\Access\ReaderAuthorisationTest::test_a_policy_write_bumps_both_epochs_and_takes_effect_next_request',
            self::Identity => 'Tests\Feature\Readers\ReaderSessionTest::test_revoking_a_session_stops_service_on_the_next_request',
            self::Permission => 'Tests\Feature\Readers\ReaderSessionTest::test_a_dashboard_role_revoked_mid_session_denies_on_the_next_request',
            self::Serving => 'Tests\Feature\Serving\InvalidationEpochTest::test_a_publish_bumps_the_serving_epoch_with_the_pointer',
            self::SearchGeneration => 'Tests\Feature\Search\ExitCriteriaTest::test_republishing_bumps_the_generation_with_no_window_in_which_both_answer',
            self::PolicyGeneration => 'Tests\Feature\Search\ExitCriteriaTest::test_a_project_whose_search_generation_lags_its_policy_generation_has_search_disabled',
            self::SearchPolicyGeneration => 'Tests\Feature\Serving\InvalidationEpochTest::test_a_policy_write_during_a_reindex_leaves_search_disabled',
        };
    }

    /**
     * Whether anything bumps it yet.
     *
     * 🛑 Honest about the gap rather than silent. A registry that lists an
     * epoch reads as a working control, so one with a column, a declaration and
     * nothing that moves it has to say so: an unenforced control that looks
     * enforced is worse than an absent one. Since Phase 40 every case is live,
     * and the method stays so that the next epoch §10.8 adds is declared before
     * it is built, and admits it.
     */
    public function isImplemented(): bool
    {
        return match ($this) {
            // 🛑 Phase 21 made `authz_epoch` and `policy_generation` live;
            // Phase 22 makes `identity_epoch` live, because it is the phase
            // that creates something to revoke. `App\Readers\ReaderSessions`
            // bumps it on every session revoke, and §8.12.15's "takes effect on
            // the next request" is that bump meeting the combined epoch inside
            // a presented grant.
            //
            // 🛑 Phase 29 makes `search_generation` live: `Invalidation::
            // advanceSearchGeneration()` is the one writer, called by
            // `App\Search\Indexer` at the end of a pass, and §8.16.7's "no
            // window in which both generations answer" is that single UPDATE.
            // Its owning phase was listed as P16 until this phase found it:
            // §17 puts search in Phase 29 and Phase 16 only reserved the
            // column, so the registry was naming a phase that never owned it.
            // The same UPDATE writes `search_policy_generation`, which was live
            // from then and missing from this enum until Phase 40 (RM-50).
            //
            // 🛑 Phase 40 (RM-79) makes `permission_epoch` live, owed since
            // Phase 02. `App\Auth\RoleAssignments` is the one writer of
            // `role_assignments` and bumps it on every grant and revoke;
            // `App\Organisations\Teams` and the §8.2.9 inheritance flag bump it
            // too. The dashboard compares it on every request
            // (`RegenerateSessionOnPrivilegeChange`), and the grant carries it
            // as the third term of the combined epoch.
            self::Routing, self::Serving, self::Authz, self::Identity, self::Permission,
            self::PolicyGeneration, self::SearchGeneration, self::SearchPolicyGeneration => true,
        };
    }
}
