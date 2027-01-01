<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Domains\HeaderAllowlist;
use App\Domains\HeaderPolicies;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Domain;
use App\Models\HttpHeaderPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.10.22's per-domain response headers (§8.19.1).
 *
 * 🛑 **The permitted names are published, not discovered by being refused.**
 * §8.10.22's allowlist has eleven members and no client can guess which; a
 * form built against a 422-per-attempt API is a form whose every wrong answer
 * costs a round trip. The listing carries
 * {@see HeaderAllowlist::NAMES} for the same reason the variables listing
 * carries its caps: the enforced set and the published set must be one set.
 *
 * 🛑 **`PUT`, not `POST`**, for {@see ComponentVariableController}'s reason:
 * the resource is `(domain, header name)`, the table has a unique index on
 * exactly that pair, and an operator re-applying a domain's configuration
 * must be idempotent rather than a 409 nobody can act on.
 */
final class HeaderPolicyController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  HeaderPolicies  $policies  the write path for a domain's response headers (§8.10.22)
     */
    public function __construct(private readonly HeaderPolicies $policies) {}

    /** A domain's response headers, and the names that may be set (§8.10.22). */
    public function index(Request $request, string $domain): JsonResponse
    {
        $resolved = $this->locate(Domain::class, $domain);

        /** @var list<HttpHeaderPolicy> $policies */
        $policies = array_values(
            HttpHeaderPolicy::query()
                ->where('domain_id', $resolved->id)
                ->orderBy('name')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(
                static fn (HttpHeaderPolicy $p): array => Presenter::headerPolicy($p),
                $policies,
            ),
            'permitted_names' => HeaderAllowlist::NAMES,
            'limits' => [
                'max_value_bytes' => HeaderPolicies::MAX_VALUE_BYTES,
                'max_domain_bytes' => HeaderPolicies::MAX_DOMAIN_BYTES,
            ],
            /*
             * 🛑 Published at the collection as well as on each policy,
             * because a client listing an empty collection before setting its
             * first header is the client that needs to know whether the edge
             * emits these. It does, since RM-816.
             */
            'emitted_at_edge' => HeaderPolicies::EMITTED_AT_EDGE,
        ]);
    }

    /** Set one response header on a domain (§8.10.22). */
    public function update(Request $request, string $domain, string $name): JsonResponse
    {
        $validated = $request->validate([
            'value' => ['required', 'string'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $policy = $this->policies->set(
            domain: $this->locate(Domain::class, $domain),
            name: $name,
            value: (string) $validated['value'],
            enabled: ! array_key_exists('enabled', $validated) || (bool) $validated['enabled'],
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::headerPolicy($policy)]);
    }

    /** Remove one response header from a domain (§8.10.22). */
    public function destroy(Request $request, string $domain, string $name): JsonResponse
    {
        $resolved = $this->locate(Domain::class, $domain);

        $policy = HttpHeaderPolicy::query()
            ->where('domain_id', $resolved->id)
            ->where('name', strtolower($name))
            ->first();

        if (! $policy instanceof HttpHeaderPolicy) {
            throw $this->notFound();
        }

        $this->policies->forget($policy, $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
