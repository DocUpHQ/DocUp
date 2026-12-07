<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * One Read the Docs subproject relationship.
 *
 * ```
 * { "alias": "plugin", "child": { ...a project object... } }
 * ```
 *
 * 🛑 **The alias is the URL, and that is the whole of §8.21.2.** Read the Docs
 * serves a subproject at `https://example-project.readthedocs.io/projects/<alias>/<lang>/<version>/`
 * — its own documentation spells it out — and the alias defaults to the child's
 * slug but is independently settable, so it is *not* safe to derive. DocUp's
 * answer is a collection with §7's `projects` prefix convention
 * (`Collections::CONVENTIONS`), which produces the same
 * path, and the alias carries across verbatim.
 *
 * 🛑 One thing Read the Docs guarantees that simplifies this: "Adding a custom
 * domain to a subproject is not allowed, since your documentation will always
 * be served from the domain of the parent project." So a subproject contributes
 * no domain claim, and the parent's domain is the only one in play.
 */
final readonly class RtdSubproject
{
    private function __construct(
        public string $alias,
        public RtdProject $child,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws PortabilityRefused when the payload is not a subproject relationship
     */
    public static function fromApi(array $payload): self
    {
        $child = $payload['child'] ?? null;

        if (! is_array($child)) {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceMalformed,
                'a subproject relationship with no child project',
            );
        }

        /** @var array<string, mixed> $child */
        $project = RtdProject::fromApi($child);

        /*
         * 🛑 The alias falls back to the child's slug, which is what Read the
         * Docs does when none was given — and it is checked as a slug either
         * way, because the alias is operator-supplied text that becomes a URL
         * path segment.
         */
        $alias = $payload['alias'] ?? null;

        return new self(
            alias: RtdSlug::looksUsable($alias) ? (string) $alias : $project->slug,
            child: $project,
        );
    }
}
