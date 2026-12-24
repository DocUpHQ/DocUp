<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Domain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hostnames (§8.10, §8.19.1).
 *
 * 🛑 **Creation does not verify, and the response says so.** §8.10.4 forbids a
 * byte served before proof, and {@see Domains::add()} therefore returns a
 * `pending` row carrying a challenge token. A script that adds a domain and
 * immediately expects it to serve has to publish DNS and call `verify` — so the
 * 201 body carries §8.10.8's per-case DNS instructions rather than making the
 * caller fetch them from a second endpoint they would have to know about.
 *
 * 🛑 **`DELETE` is §8.10.9's release, not a delete.** The row goes and a 90-day
 * tombstone stays, because a dangling CNAME outlives the row and without the
 * tombstone the next organisation to claim the host inherits the traffic. The
 * response says `released` and names the tombstone's expiry, so a caller cannot
 * read a 204 as "gone, reusable by anyone".
 *
 * 🛑 **Verification talks to the network**, through {@see DomainVerifier}, which
 * is SSRF-hardened by §8.10.6 and demands two agreeing resolvers. It is
 * constructed from configuration rather than injected, because this endpoint
 * must use the installation's own resolver set — a verifier a caller could
 * influence is a verifier that proves nothing.
 */
final class DomainController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Domains  $domains  hostnames: claim, prove, serve and release */
    public function __construct(private readonly Domains $domains) {}

    /** Every hostname in the token's organisation. */
    public function index(Request $request): JsonResponse
    {
        /** @var list<Domain> $domains */
        $domains = array_values(Domain::query()->orderBy('host')->get()->all());

        return new JsonResponse([
            'data' => array_map(fn (Domain $domain): array => Presenter::domain($domain), $domains),
        ]);
    }

    /** Add a hostname, unproven (§8.10.4). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253'],
            /*
             * `custom` and `apex` only. `default_subdomain` is the
             * installation's own and is created with a project; `preview`
             * belongs to §8.20.1's pull-request machinery, which
             * {@see Domains::mount()} refuses to mount by hand. A caller who
             * could name either would be claiming a hostname kind whose
             * lifecycle something else owns.
             */
            'kind' => ['sometimes', 'in:custom,apex'],
        ]);

        $domain = $this->domains->add(
            $this->organisationFromToken($request),
            (string) $validated['host'],
            (string) ($validated['kind'] ?? 'custom'),
            $this->actor($request),
        );

        return new JsonResponse([
            'data' => Presenter::domain($domain),
            'dns' => Presenter::dns($domain),
        ], 201);
    }

    /** One hostname, with where its verification stands (§8.10). */
    public function show(Request $request, string $domain): JsonResponse
    {
        $resolved = $this->locate(Domain::class, $domain);

        return new JsonResponse([
            'data' => Presenter::domain($resolved),
            'dns' => Presenter::dns($resolved),
        ]);
    }

    /** Release the hostname into §8.10.9's 90-day tombstone. */
    public function destroy(Request $request, string $domain): JsonResponse
    {
        $resolved = $this->locate(Domain::class, $domain);

        /*
         * 🛑 Not a project's default address, nor a preview host: 404, as the
         * dashboard lists neither. A clean-up script deleting every pending
         * domain released each project's default address, which nothing can
         * create again, and tombstoned the name for 90 days (RM-798, B17-16).
         * Here, not in release(), because deleting a project releases its
         * default address through release() on purpose.
         */
        if ($resolved->isInstallationOwned()) {
            throw $this->notFound();
        }

        $tombstone = $this->domains->release($resolved, $this->actor($request));

        return new JsonResponse([
            'data' => [
                'host' => $resolved->host,
                'state' => 'released',
                // Null for a hostname nobody proved: it leaves no tombstone (RM-499).
                'reclaimable_until' => $tombstone?->expires_at?->toJSON(),
            ],
        ]);
    }
}
