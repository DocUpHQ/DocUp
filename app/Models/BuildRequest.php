<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One normalised trigger (§8.5.3).
 *
 * 🛑 **`unchanged`, `skipped` and `superseded` are terminal and are not
 * failures.** §8.5.4 is explicit that a skip rule "MUST resolve to `skipped`
 * and never `failed`", and §8.5.2 gives the digest short-circuit its own
 * terminal state. The three are separate because an operator staring at a
 * version that is not rebuilding needs to know which happened: the inputs were
 * identical, a rule they wrote said no, or a newer request replaced this one.
 * Collapsing them into one "not built" state is how a misconfigured skip rule
 * goes unnoticed for a month.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $project_version_id
 * @property string|null $component_id
 * @property string $trigger
 * @property string|null $integration_id
 * @property string|null $delivery_id
 * @property string|null $requested_by
 * @property string|null $request_id §15.1; null only on rows that predate the column
 * @property string $state
 * @property string|null $outcome_identifier
 * @property string|null $plan_digest
 * @property string|null $build_id
 * @property bool $payload_truncated
 * @property Carbon|null $created_at
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class BuildRequest extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** States from which nothing further happens. */
    public const TERMINAL = ['completed', 'unchanged', 'skipped', 'superseded', 'rejected', 'failed'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'state' => 'queued',
        'payload_truncated' => false,

        /*
         * 🛑 §8.5.10's default, declared on the model as well as in the
         * schema. A request built in memory and never saved - which is how
         * most of the pipeline's tests construct one - would otherwise read
         * `null` here, and `null !== true` is the right answer by accident
         * rather than by statement.
         */
        'from_fork' => false,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payload_truncated' => 'boolean',
            'from_fork' => 'boolean',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return BelongsTo<ProjectVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(ProjectVersion::class, 'project_version_id');
    }

    /** @return BelongsTo<Build, $this> */
    public function build(): BelongsTo
    {
        return $this->belongsTo(Build::class);
    }

    /**
     * 🛑 §8.5.10's "fork **and pull-request** builds", as one predicate.
     *
     * > "Fork and pull-request builds MUST receive **no secrets at all** and
     * > MUST have egress force-downgraded to the allowlist."
     *
     * Two clauses, and only the fork half was implemented: `from_fork`
     * guarded the credential and the component variables, so a pull request
     * **from a branch of the repository itself** was handed the
     * organisation's git credential and every component variable, including
     * the secret ones. That is the common case — most pull requests are not
     * from forks — so the requirement was being met for the minority and
     * missed for the majority, by code whose comment quoted the whole
     * sentence.
     *
     * §8.20.2 states the same rule from the other side and without the fork
     * qualifier at all: "Preview builds MUST receive **no credentials and no
     * user-defined environment variables**." A preview is unreviewed code on
     * a branch; push access to a branch is not consent to run with the
     * production index token in a build nobody has read.
     *
     * The pull-request half is **derived**, not stored: a preview build is a
     * build of a `kind = 'preview'` version, which is this installation's own
     * data and cannot disagree with itself. `from_fork` is stored because its
     * only source is a provider payload that can change under us — see
     * `version_previews.from_fork`. One predicate, so the three control
     * points cannot drift apart.
     */
    public function untrustedSource(): bool
    {
        if ($this->from_fork === true) {
            return true;
        }

        /*
         * 🛑 Fail closed, and read the version deleted or not. Through the
         * relation a soft-deleted version was no version, so a preview
         * deleted between planning and fetching (by a member, or by an
         * automation rule when its branch left the base repository) answered
         * "trusted", and the pull request's code built with the git login and
         * every secret (RM-781, B34-2). Only a version that exists and is not
         * a preview is trusted. A question about this request's own row, so
         * no tenant scope is needed to keep it inside its organisation.
         */
        $kind = ProjectVersion::query()
            ->withoutGlobalScopes()
            ->whereKey($this->project_version_id)
            ->value('kind');

        return $kind !== 'channel' && $kind !== 'release';
    }

    /** Who asked for the build: a user's raw id, or null when nobody did. */
    public function requester(): ?string
    {
        return is_string($this->requested_by) ? $this->requested_by : null;
    }

    /**
     * Whether a person chose to publish now, which §8.8.5's pin yields to.
     *
     * Only a Build now from the dashboard: `api` is a token, which a pipeline
     * holds. One answer for a build that runs and one that is reused, which
     * gave different ones until RM-791 (B13-22).
     */
    public function isDeliberate(): bool
    {
        return $this->trigger === 'manual' && $this->requester() !== null;
    }

    /** Whether the request has been settled, one way or another. */
    public function isTerminal(): bool
    {
        return in_array($this->state, self::TERMINAL, true);
    }

    /**
     * Settle the request without a build.
     *
     * One method for the three non-failure outcomes, so the identifier is
     * always set alongside the state. A state without its identifier is a
     * request whose reason was lost, and the reason is the whole value of
     * distinguishing them.
     */
    public function settle(string $state, string $outcomeIdentifier): void
    {
        $this->forceFill([
            'state' => $state,
            'outcome_identifier' => $outcomeIdentifier,
        ])->save();
    }
}
