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
use App\Models\Domain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Run §8.10.4's proof of control for one hostname, now.
 *
 * 🛑 The verifier comes from the **container**, never from the request.
 * §8.10.6 requires at least two independent resolvers that must agree, and the
 * check must be SSRF-hardened — a resolver set a caller could influence is a
 * proof that proves nothing, and this endpoint's whole output is "this
 * organisation may serve this hostname". `AppServiceProvider` binds it to
 * `DomainVerifier::fromConfig()`, which is the installation's own set;
 * constructing it here instead would have left no seam a test could reach,
 * because proving a hostname needs two resolvers that both see a record.
 *
 * POST and not PUT: the call talks to the network and records an attempt whether
 * it passes or not (§8.10.6 retains every check for 400 days), so it is not
 * idempotent and must not advertise itself as such.
 */
final class DomainProofController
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

    /** @throws DomainRefused 422, when the proof is absent or the resolvers disagreed */
    public function __invoke(Request $request, string $domain): JsonResponse
    {
        $resolved = $this->locate(Domain::class, $domain);

        // The installation proves these, not the organisation (RM-798, B17-16).
        if ($resolved->isInstallationOwned()) {
            throw $this->notFound();
        }

        $proven = $this->domains->prove($resolved, $this->verifier, $this->actor($request));

        return new JsonResponse(['data' => Presenter::domain($proven)]);
    }
}
