<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use App\Serving\RoutingSnapshotLoader;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A serving hostname and its §8.10.6 state machine (§10.5).
 *
 * This model and `App\Domains` are what drive the table.
 *
 * 🛑 `claimed_host` is a STORED generated column and the application never
 * writes it: it is NULL while `verified_at` is, and carries §8.10.5's unique
 * index otherwise, so a squatter's pending row cannot block the legitimate
 * owner. Listed in `$guarded`, which means fill() drops it WITHOUT an error;
 * forceFill() would send it, and MySQL refuses that (RM-781, B34-6).
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $host punycode A-labels, lowercase (§8.10.7)
 * @property string $kind default_subdomain, custom, apex or preview
 * @property string $state 🛑 §8.10.6: pending → verified → active → failing → suspended
 * @property string|null $verification_method
 * @property string|null $verification_token published in DNS by design
 * @property bool $shared_origin 🛑 §8.10.20, derived from the mount count
 * @property int|null $hsts_max_age §8.10.19; null is off
 * @property bool $hsts_include_subdomains
 * @property bool $hsts_preload
 * @property string $tls_mode 🛑 §8.10.21: `passthrough` is refused on a non-public project
 * @property int $issuance_failures §8.10.13's circuit breaker, separate from `check_failures`
 * @property Carbon|null $issuance_blocked_until
 * @property Carbon|null $tls_last_probed_at §8.10.17
 * @property Carbon|null $tls_not_after what the edge actually served
 * @property string|null $tls_issuer
 * @property string|null $tls_probe_error 🛑 the only issuance-failure observability there is
 * @property int $check_failures
 * @property Carbon|null $verified_at
 * @property Carbon|null $last_checked_at
 * @property Carbon|null $next_check_at
 * @property Carbon|null $failing_since
 * @property Carbon|null $suspended_at
 * @property Carbon|null $shared_origin_acknowledged_at
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
#[Fillable(['host', 'kind', 'hsts_max_age', 'hsts_include_subdomains', 'hsts_preload'])]
final class Domain extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey {
        resolveRouteBinding as resolveRouteBindingByUuid;
    }

    /** @var list<string> */
    protected $guarded = ['id', 'claimed_host'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'kind' => 'custom',
        'state' => 'pending',
        'shared_origin' => false,
        'hsts_include_subdomains' => false,
        'hsts_preload' => false,
        'check_failures' => 0,
        'tls_mode' => 'managed',
        'issuance_failures' => 0,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'shared_origin' => 'boolean',
            'hsts_include_subdomains' => 'boolean',
            'hsts_preload' => 'boolean',
            'check_failures' => 'integer',
            'issuance_failures' => 'integer',
            'issuance_blocked_until' => 'datetime:Y-m-d H:i:s.v',
            'tls_last_probed_at' => 'datetime:Y-m-d H:i:s.v',
            'tls_not_after' => 'datetime:Y-m-d H:i:s.v',
            'verified_at' => 'datetime:Y-m-d H:i:s.v',
            'last_checked_at' => 'datetime:Y-m-d H:i:s.v',
            'next_check_at' => 'datetime:Y-m-d H:i:s.v',
            'failing_since' => 'datetime:Y-m-d H:i:s.v',
            'suspended_at' => 'datetime:Y-m-d H:i:s.v',
            'shared_origin_acknowledged_at' => 'datetime:Y-m-d H:i:s.v',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return HasMany<DomainMount, $this> */
    public function mounts(): HasMany
    {
        return $this->hasMany(DomainMount::class);
    }

    /**
     * Whether something other than the organisation owns this hostname's
     * lifecycle: a project's default subdomain, made with the project, or a
     * preview host, made by the pull-request machinery (§8.10.2, §8.20.1).
     * The organisation may not release or prove either by hand.
     */
    public function isInstallationOwned(): bool
    {
        return in_array($this->kind, ['default_subdomain', 'preview'], true);
    }

    /**
     * 🛑 §8.10.6: "Suspended and unverified hosts MUST be neither served nor
     * certified."
     *
     * Delegated to the serving path's own predicate rather than restated, so
     * the dashboard and the resolver cannot disagree about whether a host is
     * live.
     */
    public function canServe(): bool
    {
        return RoutingSnapshotLoader::canServe(
            $this->kind,
            $this->state,
            $this->verified_at?->toDateTimeString(),
        );
    }

    /**
     * Resolve a route parameter by `host` **or** by UUID (§8.19.1).
     *
     * 🛑 The host is what an operator typed and what their DNS record says, so
     * it is the identifier a `docup domains:verify docs.example.com` or a
     * provisioning script already holds. The UUID form stays first because
     * §8.10.7 stores hosts as lowercase punycode A-labels: a caller who sends
     * `DOCS.Example.COM` or a U-label gets a 404 from this, which is correct —
     * the stored form is canonical and §8.10.7 refuses confusables precisely so
     * that two spellings cannot mean one host.
     *
     * Tenant-safe for the reason {@see Project::resolveRouteBinding()} gives:
     * §8.2.1's global scope filters the query, so knowing a hostname somebody
     * else owns does not resolve it.
     *
     * @param  mixed  $field  `mixed` for contravariance with UrlRoutable
     */
    public function resolveRouteBinding(mixed $value, mixed $field = null): ?Model
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $byUuid = $this->resolveRouteBindingByUuid($value, $field);

        if ($byUuid !== null) {
            return $byUuid;
        }

        return self::query()->where('host', $value)->first();
    }
}
