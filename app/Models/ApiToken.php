<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\CidrRange;
use App\Auth\Scope;
use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A dashboard API token (§8.13.6).
 *
 * 🛑 One of the **two separate token families** §8.13.6 insists on keeping
 * apart: these authenticate a human's automation against the dashboard API.
 * Reader credentials are a different table, a different lifetime and a
 * different trust model, and conflating them is how a long-lived automation
 * token ends up granting documentation access.
 *
 * No `$fillable`: {@see ApiTokens} is the only thing that may mint
 * one, because minting is where §8.13.6's prohibition on installation-scope
 * administrative capability is enforced.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $user_id
 * @property string $name
 * @property string $token_hash
 * @property Scope $scope_type
 * @property string|null $scope_id
 * @property list<string> $capabilities
 * @property string $token_hash_prefix
 * @property Carbon $expires_at never null: §8.13.6's expiry is mandatory,
 *                              and the column has been NOT NULL since it
 *                              was created
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property string|null $cidr_allowlist
 * @property string|null $rotated_from_id
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class ApiToken extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'scope_type' => Scope::class,
            'expires_at' => 'datetime:Y-m-d H:i:s.v',
            'last_used_at' => 'datetime:Y-m-d H:i:s.v',
            'revoked_at' => 'datetime:Y-m-d H:i:s.v',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** Whether the token is neither revoked nor expired. */
    public function isUsable(): bool
    {
        return $this->revoked_at === null
            && $this->expires_at->isFuture();
    }

    /**
     * §8.13.6's optional CIDR binding.
     *
     * 🛑 **Null or empty means UNBOUND and usable from anywhere**,
     * which is the default and is what most tokens are. An unset binding is not
     * an empty allowlist — conflating the two would make every existing
     * token stop working the moment this was enforced.
     *
     * 🛑 But a bound token presented from an address we do not know
     * fails **closed**. The address comes from `$request->ip()`, which is only
     * the reader's once §8.9.4's trusted-proxy list is configured
     * (the `TrustEdgeProxies` middleware — named in prose rather than with
     * `{@see}`, because Pint turns that into an import and the Laravel
     * architecture preset rightly refuses a model that depends on
     * middleware); before Phase 26b it
     * was the edge's. A binding compared against an address nobody resolved is
     * a binding that admits whoever the proxy happens to be, so "no address"
     * is a refusal rather than a pass.
     */
    public function allowsAddress(?string $address): bool
    {
        $ranges = $this->cidrRanges();

        if ($ranges === []) {
            return true;
        }

        if ($address === null || $address === '') {
            return false;
        }

        return CidrRange::anyCovers($ranges, $address);
    }

    /** Whether this token is bound to a set of addresses at all. */
    public function isAddressBound(): bool
    {
        return $this->cidrRanges() !== [];
    }

    /**
     * The binding, as a list.
     *
     * Stored as one comma-separated string in a `varchar(255)` because
     * §10's schema put it there in Phase 02 and a bounded list of ranges is
     * not a table. Canonicalised at mint, so what is split here is what the
     * operator was shown.
     *
     * @return list<string>
     */
    public function cidrRanges(): array
    {
        $configured = $this->cidr_allowlist;

        if (! is_string($configured) || trim($configured) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $configured)),
            static fn (string $range): bool => $range !== '',
        ));
    }

    /**
     * 🛑 The successor this token was rotated into, if any.
     *
     * Read by {@see ApiTokens::rotate()} to refuse a second rotation, so a
     * family never holds more than two live secrets.
     *
     * @return HasOne<self, $this>
     */
    public function successor(): HasOne
    {
        return $this->hasOne(self::class, 'rotated_from_id');
    }

    /**
     * The token this one replaced, if it was minted by a rotation.
     *
     * @return BelongsTo<self, $this>
     */
    public function rotatedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rotated_from_id');
    }

    /** Whether this token carries a capability. */
    public function grants(Capability $capability): bool
    {
        return in_array($capability->value, $this->capabilities, true);
    }

    /**
     * 🛑 Whether this token's **scope** reaches the subject of an action
     * (§8.13.6, §8.19.2).
     *
     * 🛑 **This is the second column Phase 26b's lesson applies to.** The note
     * on {@see self::allowsAddress()} records `cidr_allowlist` being "written
     * at mint and read by nothing", so a token bound to an office range was
     * usable from anywhere. `scope_type` and `scope_id` were in that same
     * state until Phase 33: stored, audited, shown to the operator, and
     * consulted by no request. A credential an operator deliberately narrowed
     * to one project was an organisation-wide credential, and the only thing
     * that kept the usual case honest was that a `project_admin`'s *roles*
     * happen to be project-scoped too — so the hole opened exactly when an
     * `org_admin` did the careful thing and minted a narrow token for CI.
     *
     * 🛑 Scope is checked **in addition to** capability, never instead of it.
     * Capability asks "may this action be taken at all"; scope asks "on this
     * subject". Both, because a token narrowed to one project must still be
     * refused a capability its holder has lost
     * (`RequireTokenCapability`), and a token holding
     * every capability must still be refused another project.
     *
     * @param  Scope  $level  what the capability acts on, from
     *                        {@see Capability::appliesAtScope()}
     * @param  Project|null  $project  the project the request addresses, where
     *                                 the route names one
     */
    public function reaches(Scope $level, ?Project $project): bool
    {
        return match ($this->scope_type) {
            /*
             * An organisation-scoped token is the default {@see ApiTokens::mint()}
             * hands out, and it acts anywhere inside its own organisation —
             * which the global scope of §8.2.1 already confines it to. An
             * installation-scoped one is no broader in practice: §8.13.6 forbids
             * a token from holding any installation-administrative capability at
             * all, so there is nothing an installation scope unlocks that an
             * organisation scope does not.
             */
            Scope::Installation, Scope::Organisation => true,

            /*
             * 🛑 A narrowed token is refused every action **broader** than its
             * scope, not merely actions on other projects. Allowing an
             * organisation-level action — creating a project, minting a token,
             * reading the audit log — would make the narrowing cosmetic: one
             * mint call and the holder has the credential they were not given.
             */
            Scope::Collection => $level === Scope::Project
                && $project instanceof Project
                && $this->collectionHolds($project),

            Scope::Project => $level === Scope::Project
                && $project instanceof Project
                && $this->scope_id === $project->id,
        };
    }

    /**
     * Whether the collection this token is scoped to holds a project.
     *
     * 🛑 Membership is read from `collection_projects` on each request rather
     * than snapshotted into the token, because §8.2.5 lets a project leave a
     * collection and a credential that remembered the old membership would
     * outlive the decision to remove it — the same live-versus-snapshot
     * argument `RequireTokenCapability` makes about
     * the holder's roles.
     */
    private function collectionHolds(Project $project): bool
    {
        $collectionId = $this->scope_id;

        if (! is_string($collectionId) || $collectionId === '') {
            return false;
        }

        return CollectionProject::query()
            ->where('collection_id', $collectionId)
            ->where('project_id', $project->id)
            ->exists();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
