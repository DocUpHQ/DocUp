<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Domain;
use App\Models\HttpHeaderPolicy;
use App\Serving\CaddyInterceptHandoff;
use App\Serving\NginxAccelHandoff;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.10.22's per-domain response headers — the write half, which did not
 * exist.
 *
 * Phase 18 built the allowlist and its byte-identical proxy twin, and
 * {@see HeaderAllowlist::assertUsable()} had no caller anywhere in the
 * application: `DomainRejection::HeaderNotAllowed` was unreachable because
 * nothing could store a header in the first place. §8.19.1 names header
 * policies as an API family, so this phase is where that shows up — the same
 * shape as §8.7.8's grants in round five, and the reason this phase keeps
 * writing the rule down: *a rule nothing could violate because nothing could
 * write the row has its first real test in the endpoint that can.*
 *
 * This is the only writer. Two rules make a row here safe and both live here:
 * the allowlist, and the refusal of a value carrying a control character.
 */
final class HeaderPolicies
{
    /**
     * 🛑 **Whether the edge emits these yet, which it does not.**
     *
     * §8.10.22 has two halves: an operator may *set* a per-domain header, and
     * the edge must *emit* it. This phase builds the first. The second is a
     * change to both {@see CaddyInterceptHandoff} and
     * {@see NginxAccelHandoff} guarded by §8.9.8's partition
     * test, on a two-driver CI matrix — a serving-path change, not an API one.
     *
     * The constant exists rather than being a comment because of what the
     * alternative looks like to an operator: they set a Content-Security-Policy
     * through the API, the API answers `200`, and no response ever carries it.
     * That is the silent-degradation shape this specification warns about
     * repeatedly, so the API publishes this flag on every policy and a test
     * asserts it does. When emission lands, this flips and that test changes
     * with it.
     */
    public const EMITTED_AT_EDGE = false;

    /**
     * The per-header cap. The column holds 2048; this is the same number
     * stated where its reason can be read: a Content-Security-Policy with
     * per-host source lists is the longest value this table will hold and
     * routinely passes 1 KB, so a tighter cap would refuse the one header
     * most worth setting.
     */
    public const MAX_VALUE_BYTES = 2048;

    /**
     * All of one domain's values together.
     *
     * A response header block has to fit the edge's own buffer and every CDN
     * in front of it, and the failure when it does not is not a refusal —
     * nginx answers `502`, and a CDN may truncate. 8192 is the smallest
     * default among the proxies DocUp ships against, so the refusal happens
     * here, where it can name the limit, rather than there.
     */
    public const MAX_DOMAIN_BYTES = 8192;

    /**
     * Set or replace one header on a domain.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws DomainRefused
     */
    public function set(
        Domain $domain,
        string $name,
        string $value,
        bool $enabled = true,
        ?string $actorId = null,
    ): HttpHeaderPolicy {
        $name = strtolower(trim($name));

        // §8.10.22's allowlist, through the validator Phase 18 wrote and
        // nothing called.
        HeaderAllowlist::assertUsable([$name => $value]);

        $this->assertValueUsable($value);

        return DB::transaction(function () use ($domain, $name, $value, $enabled, $actorId): HttpHeaderPolicy {
            $existing = HttpHeaderPolicy::query()
                ->where('domain_id', $domain->id)
                ->where('name', $name)
                ->first();

            $this->assertWithinBudget($domain, $name, $value);

            if ($existing instanceof HttpHeaderPolicy) {
                $existing->forceFill([
                    'value' => $value,
                    'enabled' => $enabled,
                ])->save();

                $policy = $existing;
            } else {
                $policy = new HttpHeaderPolicy;
                $policy->forceFill([
                    'id' => Uuid::v7(),
                    'organisation_id' => $domain->organisation_id,
                    'domain_id' => $domain->id,
                    'name' => $name,
                    'value' => $value,
                    'enabled' => $enabled,
                ])->save();
            }

            Audit::record(
                action: $existing instanceof HttpHeaderPolicy
                    ? 'domain.header_policy_updated'
                    : 'domain.header_policy_set',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $domain->organisation_id,
                actorId: $actorId,
                subjectType: 'http_header_policy',
                subjectId: $policy->id,
                payload: [
                    'host' => $domain->host,
                    'header' => $name,
                    'enabled' => $enabled,
                    /*
                     * The value's length, not the value. A header value is
                     * operator-authored content and an audit log is read by
                     * more people than may set one; the length is enough to
                     * reconstruct what changed.
                     */
                    'value_bytes' => strlen($value),
                ],
            );

            return $policy;
        });
    }

    /**
     * Remove one header from a domain.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     */
    public function forget(HttpHeaderPolicy $policy, ?string $actorId = null): void
    {
        DB::transaction(function () use ($policy, $actorId): void {
            $name = $policy->name;
            $organisationId = $policy->organisation_id;
            $id = $policy->id;

            $policy->delete();

            Audit::record(
                action: 'domain.header_policy_removed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'http_header_policy',
                subjectId: $id,
                payload: ['header' => $name],
            );
        });
    }

    /**
     * 🛑 No control character, in any encoding of one.
     *
     * CR and LF are the response-splitting pair, and the rest of C0 is here
     * because a NUL truncates the value in some C-based proxies and a
     * vertical tab is accepted as whitespace by others — a value that means
     * one thing to the application and another to the edge is the same bug
     * wearing a different byte.
     *
     * @throws DomainRefused
     */
    private function assertValueUsable(string $value): void
    {
        if ($value === '' || trim($value) === '') {
            throw DomainRefused::of(DomainRejection::HeaderValueUnsafe, 'empty');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw DomainRefused::of(DomainRejection::HeaderValueUnsafe, 'control character');
        }

        if (strlen($value) > self::MAX_VALUE_BYTES) {
            throw DomainRefused::of(
                DomainRejection::HeaderValueTooLarge,
                (string) self::MAX_VALUE_BYTES,
            );
        }
    }

    /**
     * The domain's other headers plus this one.
     *
     * Computed over the **others** so replacing a long value with a short one
     * is never refused for the space the long one took.
     *
     * @throws DomainRefused
     */
    private function assertWithinBudget(Domain $domain, string $name, string $value): void
    {
        $total = strlen($name) + strlen($value);

        $others = HttpHeaderPolicy::query()
            ->where('domain_id', $domain->id)
            ->where('name', '!=', $name)
            ->get();

        foreach ($others as $other) {
            $total += strlen($other->name) + strlen($other->value);
        }

        if ($total > self::MAX_DOMAIN_BYTES) {
            throw DomainRefused::of(
                DomainRejection::HeaderBudgetExceeded,
                (string) self::MAX_DOMAIN_BYTES,
            );
        }
    }
}
