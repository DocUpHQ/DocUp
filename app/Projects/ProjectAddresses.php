<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\RoutingSnapshotLoader;
use App\Versions\VersioningScheme;

/**
 * Where a project is served, for the dashboard to show and link to
 * (§17 P48, D2; RM-319).
 *
 * Read from `domain_mounts`, which is what the routing snapshot reads
 * (§8.10.2): an address listed here is one a request can arrive at, and a
 * project with no mount has no address, whatever its slug suggests.
 *
 * 🛑 This describes; it decides nothing. Whether a reader is let in is
 * `EffectiveAccess`'s answer at the edge (§12.1), and whether a hostname is
 * served is the domain's state (§8.10.6). A link drawn from here can lead to
 * a refusal, and that is correct.
 *
 * 🛑 `state` is the address as a reader meets it, not the row as stored. A
 * project's own subdomain stays `pending` in `domains` and is served from the
 * moment it exists, because its proof is the installation's apex. Shown raw,
 * the page told an owner that a working address was waiting for DNS (RM-319).
 * Whether it serves is `RoutingSnapshotLoader::canServe()`'s answer, the
 * edge's own, so the page and the edge cannot disagree.
 */
final class ProjectAddresses
{
    /**
     * Every place the project is mounted, its canonical address first.
     *
     * @return list<array{mount: string, domain: string, host: string, path_prefix: string, mode: string, kind: string, state: string, serving: bool, url: string}>
     */
    public function of(Project $project): array
    {
        $mounts = DomainMount::query()
            ->where('project_id', $project->id)
            ->orderByRaw("mode = 'canonical' desc")
            ->orderBy('position')
            ->orderBy('path_prefix')
            ->get();

        /** @var array<string, Domain> $domains */
        $domains = Domain::query()
            ->whereIn('id', $mounts->pluck('domain_id')->all())
            ->get()
            ->keyBy(static fn (Domain $domain): string => $domain->id)
            ->all();

        $rows = [];

        foreach ($mounts as $mount) {
            $domain = $domains[$mount->domain_id] ?? null;

            if (! $domain instanceof Domain) {
                continue;
            }

            $serving = RoutingSnapshotLoader::canServe($domain->kind, $domain->state, $domain->verified_at?->toDateTimeString());

            $rows[] = [
                // Null only before a row is saved; these were read back.
                'mount' => (string) $mount->uuid,
                'domain' => (string) $domain->uuid,
                'host' => $domain->host,
                'path_prefix' => $mount->path_prefix,
                'mode' => $mount->mode,
                'kind' => $domain->kind,
                'state' => $serving && $domain->state === 'pending' ? 'active' : $domain->state,
                'serving' => $serving,
                'url' => self::base($domain->host, $mount->path_prefix).'/',
            ];
        }

        return $rows;
    }

    /**
     * The address a version's front page is read at, under the project's
     * canonical mount, or null when the project is mounted nowhere.
     *
     * The path is §7.3's, by the project's scheme (§8.6.9): language and
     * version, version alone, or nothing at all for a single-version project.
     *
     * @param  list<array{mode: string, host: string, path_prefix: string}>  $addresses  {@see self::of()}'s rows
     */
    public function ofVersion(Project $project, ProjectVersion $version, array $addresses): ?string
    {
        $home = $addresses[0] ?? null;

        if ($home === null) {
            return null;
        }

        $scheme = VersioningScheme::tryFrom((string) $project->getAttribute('versioning_scheme'))
            ?? VersioningScheme::LangAndVersion;

        $segments = match ($scheme) {
            VersioningScheme::LangAndVersion => [$version->language, $version->slug],
            VersioningScheme::MultiVersion => [$version->slug],
            VersioningScheme::SingleVersion => [],
        };

        return self::base($home['host'], $home['path_prefix'])
            .'/'.($segments === [] ? '' : implode('/', array_map('rawurlencode', $segments)).'/');
    }

    /** `https://host/prefix`, with no trailing slash. */
    private static function base(string $host, string $pathPrefix): string
    {
        $prefix = trim($pathPrefix, '/');

        return 'https://'.$host.($prefix === '' ? '' : '/'.$prefix);
    }
}
