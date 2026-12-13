<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Domains\Domains;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\DomainClaim;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.10.4's organisation-level parent claims.
 *
 * 🛑 **A proven claim is the strongest thing in §8.10 and that is why it has
 * its own resource.** Once `_docup-challenge.<apex>` is proven, "any host under
 * it binds with no further proof **and no other organisation may bind under
 * it**" — so a claim is simultaneously a convenience for its owner and a
 * permanent exclusion of everybody else. Folding it into the domain resource
 * would have made the most consequential act in the area look like a flag on a
 * hostname.
 *
 * There is deliberately no `DELETE`. Withdrawing a claim would release every
 * host bound under it in one call, and §8.10.9's tombstone exists precisely
 * because releasing a hostname is not a quiet operation. Until §8.10 says what
 * withdrawal means for the hosts beneath, the API does not invent it.
 */
final class DomainClaimController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Domains  $domains  hostnames: claim, prove, serve and release */
    public function __construct(private readonly Domains $domains) {}

    /** Every claim this organisation has made, proven or not. */
    public function index(Request $request): JsonResponse
    {
        /** @var list<DomainClaim> $claims */
        $claims = array_values(DomainClaim::query()->orderBy('apex')->get()->all());

        return new JsonResponse([
            'data' => array_map(fn (DomainClaim $claim): array => Presenter::domainClaim($claim), $claims),
        ]);
    }

    /** Claim an apex, unproven. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'apex' => ['required', 'string', 'max:253'],
        ]);

        $claim = $this->domains->claimParent(
            $this->organisationFromToken($request),
            (string) $validated['apex'],
            $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::domainClaim($claim)], 201);
    }
}
