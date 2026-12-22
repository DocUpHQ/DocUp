<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Models\Build;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\DomainMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\VersionUrl;

/**
 * The path a component of a version is served from, as a build is told it
 * (§8.7.11, RM-388).
 *
 * From the host's root and with a slash at both ends, `/en/latest/` or
 * `/docs/en/latest/api/`, which is the form Docusaurus's `baseUrl`,
 * VitePress's `base` and Astro's `base` all take. A path and never a URL:
 * §8.7.10 keeps the canonical URL out of every build, and the same path on
 * another host is the same build.
 *
 * 🛑 **One address, although a version may have several.** These generators
 * write one into every page. It is the canonical mount's (§8.10.2), the address
 * readers and search engines are given; a serving alias at another prefix shows
 * the same site without its styles, and the author guide says so.
 */
final class ServedAddress
{
    /**
     * Where this version's mount of a component is served.
     *
     * @param  ComponentMount|null  $mount  null before the version is composed, when the
     *                                      only place a single component sits is the root (§8.7.3)
     */
    public static function of(ProjectVersion $version, ?ComponentMount $mount): string
    {
        $project = $version->project;
        $domain = self::domainMountOf($version);

        $root = VersionUrl::path(
            pathPrefix: $domain instanceof DomainMount ? (string) $domain->path_prefix : '',
            urlPrefix: $project instanceof Project ? (string) $project->url_prefix : '',
            scheme: self::schemeOf($project, $domain),
            language: (string) $version->language,
            slug: (string) $version->slug,
        );

        $within = trim((string) $mount?->mount_path, '/');

        return $within === '' ? $root : $root.$within.'/';
    }

    /**
     * Whether a component's last successful build was made for one address;
     * false for a component never built.
     *
     * What is known before a repository has been read: a component's generator
     * is a fact about its next commit, and its last one is the best evidence.
     */
    public static function wasWrittenInto(Component $component): bool
    {
        return Build::query()
            ->where('component_id', $component->id)
            ->whereIn('state', ['published', 'success_unpublished'])
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->first()
            ?->base_path !== null;
    }

    /**
     * The domain mount whose address counts: the canonical one, or the first
     * that serves where a project has none.
     *
     * 🛑 A preview is served on its own host and nowhere else (§8.20.1), and
     * every other version is served on every host but those, so each kind of
     * version looks only at its own kind of host.
     */
    private static function domainMountOf(ProjectVersion $version): ?DomainMount
    {
        $preview = $version->kind === 'preview';

        return DomainMount::query()
            ->where('project_id', $version->project_id)
            ->where('mode', '!=', 'redirect')
            ->whereHas('domain', static fn ($domain) => $domain->where('kind', $preview ? '=' : '!=', 'preview'))
            ->when($preview, static fn ($mounts) => $mounts->whereJsonContains('version_scope', (string) $version->slug))
            ->orderByRaw("mode = 'canonical' DESC")
            ->orderBy('position')
            ->orderBy('id')
            ->first();
    }

    /** §10.5: the mount's override, or the project's own scheme. */
    private static function schemeOf(?Project $project, ?DomainMount $domain): string
    {
        $override = $domain?->getAttribute('versioning_scheme_override');

        if (is_string($override) && $override !== '') {
            return $override;
        }

        $scheme = $project?->getAttribute('versioning_scheme');

        return is_string($scheme) && $scheme !== '' ? $scheme : 'lang_and_version';
    }
}
