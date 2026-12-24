<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Http\Middleware\RejectNonCanonicalPath;
use App\Http\Responses\ReaderRefusals;
use App\Seo\AiCrawlers;
use App\Serving\CachePolicy;
use App\Serving\PublicExistence;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\TransportSecurity;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.17's `/.well-known/tdmrep.json` (W3C TDMRep), on a documentation host.
 *
 * > "Refusing training also sends `tdm-reservation: 1` on the project's public
 * > responses and publishes `/.well-known/tdmrep.json` (W3C TDMRep) on its
 * > canonical mount."
 *
 * TDMRep's file is per **host** — `/.well-known/` has one location on an
 * origin — and a host may carry several projects at different prefixes, so
 * the file is the host's: one rule per canonical mount whose project refuses
 * training, with the mount's prefix as its `location`. A serving alias is
 * left out: it is not the project's address, and its `noindex` already asks
 * crawlers to stay away.
 *
 * Built from the routing snapshot the request loads anyway (§8.9.1), so it
 * costs no query of its own and cannot disagree with the header the pages
 * carry, which is read from the same snapshot. A host where no public project
 * reserves its rights answers 404, exactly as an unknown host does: TDMRep
 * reads a missing file as "no reservation expressed", which is the truth.
 *
 * The file is public and briefly cached, by {@see CachePolicy::forTdmRep()}'s decision.
 */
final class TdmRepController
{
    /** @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot */
    public function __construct(private readonly RoutingSnapshotLoader $snapshots) {}

    /** The host's TDMRep file, or 404 when nothing on it reserves its rights. */
    public function __invoke(Request $request): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());
        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        $prefixes = [];

        foreach ($snapshot->mounts as $mount) {
            /*
             * 🛑 §8.12.23, RM-401: only a mount with something public on it.
             * The reservation is for what a crawler can reach, and a file that
             * named a private project's mount would say that one is here, on a
             * host whose pages say that nothing is.
             */
            if ($mount->isIndexable && $mount->project->tdmReservation && PublicExistence::onMount($mount)) {
                $prefixes[] = trim(trim($mount->pathPrefix, '/').'/'.trim((string) ($mount->project->urlPrefix ?? ''), '/'), '/');
            }
        }

        if ($prefixes === []) {
            // The one concealed 404 every unknown address gives, so the two
            // cases above cannot be told from a host that does not exist.
            return TransportSecurity::apply($request, $snapshot, ReaderRefusals::conceal($request, 'tdmrep.none'));
        }

        return TransportSecurity::apply($request, $snapshot, response(AiCrawlers::tdmRepJson($prefixes), 200, [
            'Content-Type' => 'application/json',
            ...CachePolicy::forTdmRep()->headers(),
            'X-Content-Type-Options' => 'nosniff',
            RejectNonCanonicalPath::RESOLVER_HEADER => 'tdmrep.served',
        ]));
    }
}
