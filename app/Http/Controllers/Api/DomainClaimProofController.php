<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\DomainClaim;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Prove an organisation-level parent claim (§8.10.4).
 *
 * 🛑 The most consequential call in §8.10, which is why it is its own endpoint
 * rather than a field on the claim: once proven, "any host under it binds with
 * no further proof **and no other organisation may bind under it**". It is
 * simultaneously a convenience for its owner and a permanent exclusion of
 * everybody else.
 */
final class DomainClaimProofController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  Domains  $domains  hostnames: claim, prove, serve and release
     * @param  DomainVerifier  $verifier  §8.10.4's proofs, checked against agreeing resolvers
     */
    public function __construct(
        private readonly Domains $domains,
        private readonly DomainVerifier $verifier,
    ) {}

    /** @throws DomainRefused 422, when the apex TXT record is absent */
    public function __invoke(Request $request, string $claim): JsonResponse
    {
        $resolved = $this->locate(DomainClaim::class, $claim);

        $proven = $this->domains->proveParent($resolved, $this->verifier, $this->actor($request));

        return new JsonResponse(['data' => Presenter::domainClaim($proven)]);
    }
}
