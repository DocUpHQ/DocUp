<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §20.3's `access_decisions`: every denial, every challenge, and allows
 * aggregated.
 *
 * | Rows | Retention | Rule |
 * |---|---|---|
 * | denials, challenges | 90 days | one row each |
 * | break-glass allows | 90 days | one row each (RM-213) |
 * | aggregated allows | 90 days | "One row per session, version and hour" |
 *
 * ## 🛑 What a denial carries (§8.22.2, §8.22.1, §8.22.3)
 *
 * | Field | Column | Allows too? |
 * |---|---|---|
 * | stable reason code | `reason_code` | yes |
 * | rule id | `rule_id` | yes |
 * | policy generation | `policy_generation` | yes |
 * | binding id | `binding_id` | yes, when a binding admitted the reader |
 * | break-glass window | `break_glass_grant_id` | an override only (§8.12.20) |
 * | `HMAC(daily_salt, ip)` | `ip_hash` | an override only |
 * | user-agent family | `user_agent_family` | an override only |
 * | decision identifier | `request_id` | an override only |
 *
 * The last three are facts about **one request**, and an aggregated allow row
 * stands for many — every anonymous reader of a public version in an hour
 * shares one. Writing the first request's address or identifier onto it would
 * describe one reader and file it under all of them, so an allow row carries
 * none. A denial row is one request, and carries all three: the
 * `X-Request-Id` a reader quotes from a refusal is the row's `request_id`
 * (D2-08).
 *
 * 🛑 **The asymmetry is the feature.** A denial is evidence and each one
 * matters — §8.12.22's containment self-test, §8.12.25's simulator and any
 * incident review all read individual denials. An allow is volume: a reader
 * opening a page with sixty assets authorises sixty times, and sixty rows per
 * page view is the shape that makes an access log unaffordable, then switched
 * off, then absent when it is needed.
 *
 * One allow is evidence too: a read admitted by break-glass (§8.12.20). It is
 * written like a denial, one row with its request's facts and the window that
 * admitted it, because an aggregated row keeps its first decision's facts and
 * would lose the window (RM-213). Overrides are rare by construction, three
 * activations an hour, so this costs nothing the asymmetry was protecting.
 *
 * The aggregation is done by a **nullable unique key** rather than by a branch:
 * `aggregate_key` is a digest for an ordinary allow and NULL for a denial or an
 * override, MySQL permits any number of NULLs in a unique index, and the
 * upsert increments. So which rows aggregate is decided in one place,
 * `aggregateKey()`, and there is no second table to keep in step.
 *
 * ## 🛑 A proposed amendment to §20.3, recorded rather than taken silently
 *
 * §20.3's rule is "one row per session, version **and hour**" — three
 * dimensions. This implementation uses **four**, adding the surface, and the
 * reason is that §17's Phase 21 exit criterion introduced `{proxy, download,
 * search, addons}` as an axis of the decision after §20.3 was written. With
 * three dimensions the `surface` column would hold whichever surface happened
 * to be first in the hour and would be wrong for the rest — a column that lies
 * is worse than a column that is absent. Four dimensions bounds the row count
 * at 4× the stated figure, which is a constant, not a growth rate.
 */
final class DecisionLog
{
    /**
     * Record one decision.
     *
     * 🛑 **Recording must never be able to refuse a request.** The decision has
     * already been made by {@see EffectiveAccess} and the reader is already
     * being answered; a failure here — a missing partition, a full disk, a
     * contended key — must degrade the audit trail and not the service. So
     * every error is caught, and two things make that safe rather than
     * negligent. `pmax`: the partition layout cannot overflow, so the one
     * predictable cause of failure is already handled in the schema. And the
     * catch reports to {@see SwallowedErrors}, which counts it on `/metrics`
     * and logs it: a trail that can stop being written with no signal is not
     * evidence anyone can rely on (Q-18).
     *
     * @param  string|null  $organisationId  raw 16 bytes
     * @param  string|null  $projectId  raw 16 bytes
     * @param  string|null  $versionId  raw 16 bytes
     * @param  string|null  $mountId  raw 16 bytes
     * @param  int  $now  unix seconds, so the caller's clock is the only clock
     * @param  int|null  $policyGeneration  §8.22.2: the project's
     *                                      `policy_generation` the decision was
     *                                      made under — the snapshot's, never
     *                                      re-read, because the row must name
     *                                      the policy that decided
     * @param  list<string>  $readerBindings  UUID text: the bindings the
     *                                        reader's context satisfied
     *                                        (`ReaderContext::$satisfiedBindings`),
     *                                        from which {@see self::bindingId()}
     *                                        picks §8.22.2's binding id
     * @param  string|null  $breakGlassGrantId  raw 16 bytes: the §8.12.20
     *                                          window the reader held
     *                                          (`ReaderContext::$breakGlassId`),
     *                                          recorded on a read it admitted
     *                                          (RM-213). Required, like the two
     *                                          above, so no caller drops it.
     */
    public static function record(
        AccessDecision $decision,
        AccessSurface $surface,
        ?string $organisationId,
        ?string $projectId,
        ?string $versionId,
        ?string $mountId,
        ?string $subject,
        int $authzEpoch,
        int $now,
        ?int $policyGeneration,
        array $readerBindings,
        ?string $breakGlassGrantId,
    ): void {
        try {
            self::write(
                $decision,
                $surface,
                $organisationId,
                $projectId,
                $versionId,
                $mountId,
                $subject,
                $authzEpoch,
                $now,
                $policyGeneration,
                $readerBindings,
                $breakGlassGrantId,
            );
        } catch (\Throwable $failure) {
            // See the method note: the trail degrades, the request does not,
            // and the degradation is counted.
            SwallowedErrors::report(SwallowSite::AccessDecisionLog, $failure);
        }
    }

    /**
     * 🛑 §20.3's keyed digest of a reader subject — never the subject itself.
     *
     * §20.3 gives a raw IP a seven-day retention in `security_events` and calls
     * that "the only place a raw IP exists"; `access_decisions` keeps ninety
     * days, so nothing identifying may reach it. Keyed with the application key
     * rather than plainly hashed, because an unkeyed digest of a small domain —
     * and a session handle is drawn from one — is reversible by enumeration.
     *
     * Returns null for an anonymous reader, which has no subject to key.
     */
    public static function subjectHash(?string $subject): ?string
    {
        if ($subject === null || $subject === '') {
            return null;
        }

        $key = config('app.key');

        return hash_hmac('sha256', $subject, is_string($key) ? $key : '', binary: true);
    }

    /**
     * 🛑 §8.22.2's binding id: the provider binding the reader came through,
     * as this decision counted it.
     *
     * In order:
     *
     * 1. A binding the matched rule names **and** the reader holds. On an
     *    allow that is the binding that admitted the reader — §8.12.25's
     *    "satisfied by binding X". On a denial it is a binding the rule counted
     *    and found insufficient, as when a rule asks for a binding and a
     *    network.
     * 2. Otherwise the first binding the reader holds at all: the identity the
     *    reader arrived with, which the rule did not accept. This is the case
     *    behind "I signed in and was still refused", which a row naming only
     *    the rule cannot answer.
     * 3. Otherwise null. An anonymous reader came through no binding, and a
     *    binding the rule merely names is a fact about the policy, which
     *    `rule_id` and `policy_generation` already identify.
     *
     * An allow that a share link or a bearer token satisfied names no binding
     * even when the reader also holds one: the binding did not admit them, and
     * `satisfied_by` says what did.
     *
     * @param  list<string>  $readerBindings  UUID text
     * @return string|null raw 16 bytes
     */
    public static function bindingId(AccessDecision $decision, array $readerBindings): ?string
    {
        if ($readerBindings === []) {
            return null;
        }

        if ($decision->allowed && $decision->satisfiedBy !== AccessLeaf::Binding) {
            return null;
        }

        foreach ($decision->rule?->requirement->bindingIds() ?? [] as $named) {
            if (in_array($named, $readerBindings, true)) {
                return Uuid::tryToBytes($named);
            }
        }

        return Uuid::tryToBytes($readerBindings[0]);
    }

    /**
     * The hour bucket an ordinary allow aggregates into, or null for a denial
     * or an override, each of which is a row of its own.
     *
     * 16 bytes so it fits the column's `BINARY(16)`, taken from the front of a
     * SHA-256 over the four dimensions. Truncation is safe here: this is a
     * bucket identifier, not a security boundary — a collision would merge two
     * readers' allow counts in one hour, and 128 bits makes that
     * astronomically unlikely in a table scoped to ninety days.
     *
     * @param  string|null  $versionId  raw 16 bytes
     */
    public static function aggregateKey(
        AccessDecision $decision,
        AccessSurface $surface,
        ?string $subjectHash,
        ?string $versionId,
        int $now,
    ): ?string {
        if (! $decision->allowed) {
            // 🛑 NULL, which is what makes the unique key aggregate allows and
            // leave denials alone.
            return null;
        }

        if ($decision->reason->isOverride()) {
            /*
             * 🛑 And an override is a row of its own (RM-213). An aggregated
             * row keeps its first decision's facts, so a break-glass read
             * folded into an ordinary hour would lose the window that
             * admitted it — and §8.12.20's whole account of an override is
             * which window, held by whom, read what.
             */
            return null;
        }

        return substr(hash(
            'sha256',
            implode('|', [
                $subjectHash === null ? 'anonymous' : bin2hex($subjectHash),
                $versionId === null ? 'none' : bin2hex($versionId),
                (string) intdiv($now, 3600),
                $surface->value,
            ]),
            binary: true,
        ), 0, 16);
    }

    /**
     * @param  string|null  $organisationId  raw 16 bytes
     * @param  string|null  $projectId  raw 16 bytes
     * @param  string|null  $versionId  raw 16 bytes
     * @param  string|null  $mountId  raw 16 bytes
     * @param  list<string>  $readerBindings  UUID text
     * @param  string|null  $breakGlassGrantId  raw 16 bytes
     */
    private static function write(
        AccessDecision $decision,
        AccessSurface $surface,
        ?string $organisationId,
        ?string $projectId,
        ?string $versionId,
        ?string $mountId,
        ?string $subject,
        int $authzEpoch,
        int $now,
        ?int $policyGeneration,
        array $readerBindings,
        ?string $breakGlassGrantId,
    ): void {
        $subjectHash = self::subjectHash($subject);
        $aggregateKey = self::aggregateKey($decision, $surface, $subjectHash, $versionId, $now);

        // One request's facts for one request's row; see the class note.
        $transport = $aggregateKey === null ? DecisionTransport::current($now) : new DecisionTransport;

        $row = [
            'id' => Uuid::v7(),
            'decided_on' => date('Y-m-d', $now),
            'decided_at' => date('Y-m-d H:i:s', $now),
            'organisation_id' => $organisationId,
            'project_id' => $projectId,
            'version_id' => $versionId,
            'mount_id' => $mountId,
            'outcome' => $decision->allowed ? 'allow' : ($decision->challenge ? 'challenge' : 'deny'),
            'surface' => $surface->value,
            'status' => $decision->status,
            'reason_code' => $decision->reason->value,
            'rule_id' => $decision->rule?->id === null ? null : Uuid::tryToBytes($decision->rule->id),
            'required_level' => $decision->required->value,
            'established_level' => $decision->established->value,
            'satisfied_by' => $decision->satisfiedBy?->value,
            'subject_hash' => $subjectHash,
            'aggregate_key' => $aggregateKey,
            'occurrences' => 1,
            'authz_epoch' => $authzEpoch,
            'binding_id' => self::bindingId($decision, $readerBindings),
            'policy_generation' => $policyGeneration,
            'ip_hash' => $transport->ipHash,
            'user_agent_family' => $transport->userAgentFamily?->value,
            'request_id' => $transport->requestId,
            // Only where the window admitted the read: a refused reader who
            // held one was not admitted by it.
            'break_glass_grant_id' => $decision->reason->isOverride() ? $breakGlassGrantId : null,
        ];

        if ($aggregateKey === null) {
            DB::table('access_decisions')->insert($row);

            return;
        }

        /*
         * 🛑 One statement, and it has to be. A read-then-write would lose
         * counts under concurrency — which is the normal case here, since the
         * sixty parallel asset requests of one page view are exactly what this
         * aggregation exists for.
         *
         * `occurrences + 1` computed in SQL rather than in PHP, for the reason
         * `Invalidation` gives about epochs: a value computed in the
         * application cannot survive a concurrent writer.
         *
         * 🛑 Everything else is the bucket's first decision, and stays so:
         * `binding_id` and `policy_generation` with `rule_id` and the levels.
         * Updating the generation alone would pair a rule with a policy it was
         * never evaluated under, which is worse than reporting the first.
         */
        DB::statement(
            'INSERT INTO `access_decisions` ('.implode(', ', array_map(
                static fn (string $column): string => '`'.$column.'`',
                array_keys($row),
            )).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')
             ON DUPLICATE KEY UPDATE `occurrences` = `occurrences` + 1, `decided_at` = VALUES(`decided_at`)',
            array_values($row),
        );
    }
}
