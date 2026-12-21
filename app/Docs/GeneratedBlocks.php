<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

use App\Access\DecisionTable;
use App\Addons\ReadTheDocsMapping;
use App\Auth\Providers\Federation\ProvisioningLatency;
use App\Branding\TokenRegistry;
use App\Composition\ModeBehaviour;
use App\Composition\SinglePass\Composer;
use App\Redirects\UrlCases;
use App\Unsafe\UnsafeMode;

/**
 * The blocks of DocUp's own documentation that are generated, not written.
 *
 * 🛑 **Three requirements make this a correctness mechanism rather than a
 * convenience.** §8.7.13 says the mode × behaviour matrix MUST be "a table in
 * the operator documentation and asserted by tests"; §8.4.2 makes the JSON
 * Schema the single statement of the `.docup.yaml` contract; and §8.7.12's
 * per-preset `single_pass` precedence is a closed table whose whole point is
 * that adding a preset forces a decision. Each of the three is a place where
 * a hand-maintained page becomes a second source of truth, and a second
 * source of truth that is **wrong** is worse than an absent one — an operator
 * reading a stale matrix switches modes on it.
 *
 * So each block lives between a pair of HTML comments in a committed page,
 * `docup:docs:render` fills them, `--check` reports a difference, and a test
 * runs `--check`. The pages stay readable in the repository without running
 * anything, which is the property a generated-at-build-time page loses.
 */
final class GeneratedBlocks
{
    /**
     * Where each block lives, as `page => [block name => renderer]`.
     *
     * Paths are relative to the repository root. Listed here rather than
     * discovered, so a block whose markers were deleted is a failing check
     * rather than a block that silently stops being generated.
     *
     * @return array<string, array<string, callable(): string>>
     */
    public static function all(): array
    {
        return [
            'docs/operator/docs/composition.md' => [
                'mode-matrix' => ModeBehaviour::toMarkdown(...),
                'single-pass-precedence' => Composer::precedenceMarkdown(...),
            ],
            'docs/reference/docs/index.md' => [
                'docup-yaml' => self::schemaReference(...),
            ],
            /*
             * 🛑 §17's Phase 20 exit criterion asks for "a documented table
             * of twelve URL cases", and this is what makes it documented
             * rather than asserted: the same `UrlCases` the test drives is
             * what renders here. The alternative is prose that drifts, as §8.7.13's
             * matrix did before it was generated.
             */
            /*
             * 🛑 §8.22.11: "All installation-level escape hatches MUST live in
             * one 'unsafe modes' registry". `docs/operator/docs/branding.md` points
             * at this page for that registry, and the page generates it from
             * `UnsafeMode` so it cannot drift from the enum the banners, the audit
             * events and `doctor` all read.
             */
            'docs/operator/docs/operations.md' => [
                'unsafe-modes' => UnsafeMode::toMarkdown(...),
            ],
            /*
             * Every DOCUP_ variable in one table (RM-91). `.env.example`
             * explains each beside the line an operator edits; this is the
             * index. Rendered from that file and `config/`, so a variable added
             * to either appears here without anyone remembering to add it.
             */
            /*
             * Every retention class and the job that sweeps it (RM-149).
             * Seven jobs share twenty-six classes, so "which one deletes this?"
             * needs a map, and a hand-kept one named an unswept class that
             * had gained an owner.
             */
            'docs/operator/docs/data-protection.md' => [
                'retention-owners' => RetentionOwners::toMarkdown(...),
            ],
            /*
             * §13/5's licence boundaries (RM-151). Generated so that a new
             * copyleft dependency fails `--check` until its boundary is written.
             */
            'NOTICE' => [
                'licence-boundaries' => NoticeBoundaries::toText(...),
            ],
            /*
             * §8.4.13's fourteen-variable table, owed to the migration guide
             * and absent from it until RM-109. Rendered from the map that
             * injects the variables, so it cannot list one that is not set.
             */
            'docs/operator/docs/migrating.md' => [
                'readthedocs-variables' => ReadTheDocsVariables::toMarkdown(...),
            ],
            'docs/operator/docs/configuration.md' => [
                'configuration-reference' => ConfigurationReference::toMarkdown(...),
            ],
            'docs/operator/docs/redirects.md' => [
                'url-cases' => UrlCases::toMarkdown(...),
            ],
            /*
             * 🛑 §12.3 asks for "a **generated exhaustive decision table** as
             * its test", and §17's Phase 21 exit criterion asserts the 48-case
             * matrix "at 100%". Both read the same `DecisionTable`, so the
             * table an operator reads is the one the suite drove — which is
             * the property that matters most here of anywhere: an operator who
             * reads a stale access matrix makes a project public on it.
             */
            'docs/operator/docs/access.md' => [
                'decision-table' => DecisionTable::toMarkdown(...),
            ],
            /*
             * 🛑 §8.12.15: "Revocation bounds MUST be taken from the one
             * invalidation registry in §10.8 and MUST NOT be restated as a
             * number anywhere else." A deprovisioning latency written into
             * the operator documentation as "about ten minutes" stops
             * being true the day the grant TTL changes, and prose does not
             * fail a build. So the page asks, and prints what it is told.
             */
            'docs/operator/docs/directories.md' => [
                'deprovisioning-latency' => ProvisioningLatency::explain(...),
            ],
            /*
             * 🛑 §17's Phase 27 deliverable is "the ~45-token registry itself,
             * **published as a table in the operator documentation** with each
             * token's name, type, grammar and cascade level". A hand-written
             * table beside a registry in code is two registries, and the one
             * in the documentation is the one that goes stale — which is what
             * §8.7.13's matrix did before this mechanism existed. The table an
             * operator reads is rendered from the registry the validator uses.
             */
            'docs/operator/docs/branding.md' => [
                'token-table' => TokenRegistry::toMarkdown(...),
            ],
            /*
             * 🛑 §8.15.9: "The ~45 branding tokens MUST be published with a
             * documented mapping to Read the Docs' 33 addon CSS custom
             * properties, so a migrating project's custom CSS has a stated
             * translation."
             *
             * Generated, for the reason the token table above is: a
             * hand-written mapping beside the data it describes is two sources
             * of truth, and the one in the documentation is the one that goes
             * stale. This one has a sharper edge than most — a migrating team
             * reads it once, writes their overrides from it, and does not come
             * back to check.
             */
            'docs/operator/docs/addons.md' => [
                'readthedocs-mapping' => ReadTheDocsMapping::toMarkdown(...),
            ],
            /*
             * 🛑 §8.19.7 asks for the CLI to be "inventoried in one place in
             * the documentation", and generating it is what makes the page the
             * one place rather than the second one. A hand-written inventory
             * beside a command registry is two registries, and the page is the
             * one that goes stale — the same failure §8.7.13's matrix had
             * before this mechanism existed, with a sharper consequence here:
             * an operator writes a cron entry from this page once and does not
             * come back to check that the command still exists.
             *
             * The minimum-set table is no longer published (RM-349). It records
             * what §8.19.7 asks for, which is a maintainers' question about the
             * specification rather than an operator's about the product, and
             * `CliInventoryTest` holds it to the registry directly.
             */
            'docs/operator/docs/cli.md' => [
                'command-inventory' => CommandInventory::toMarkdown(...),
            ],
            /*
             * 🛑 §12.2: capabilities "enumerable from code and rendered as a
             * table in the operator documentation" (C-19). The page is what an
             * operator reads before handing somebody a role, so a capability
             * a role gained in code and not on the page is the dangerous
             * direction of drift.
             */
            'docs/operator/docs/roles.md' => [
                'capability-matrix' => CapabilityMatrix::toMarkdown(...),
            ],
        ];
    }

    /** The `.docup.yaml` reference, from the schema that enforces it. */
    public static function schemaReference(): string
    {
        $path = base_path('resources/schema/docup-yaml-v1.schema.json');

        /** @var array<string, mixed> $schema */
        $schema = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return SchemaReference::render($schema);
    }

    /**
     * Replace one marked block in a page's contents.
     *
     * @throws \RuntimeException when the markers are missing, because a page
     *                           that lost them would otherwise be silently
     *                           left with whatever it last contained
     */
    public static function replace(string $contents, string $block, string $body): string
    {
        $begin = '<!-- BEGIN GENERATED: '.$block.' -->';
        $end = '<!-- END GENERATED: '.$block.' -->';

        $from = strpos($contents, $begin);
        $to = strpos($contents, $end);

        if ($from === false || $to === false || $to < $from) {
            throw new \RuntimeException('no "'.$block.'" markers to fill');
        }

        return substr($contents, 0, $from + strlen($begin))
            ."\n\n".trim(self::withoutCitations($body))."\n\n"
            .substr($contents, $to);
    }

    /**
     * A generated block's text, with its bracketed specification citations
     * removed.
     *
     * 🛑 The specification is not published (RM-349). The registries these
     * blocks are rendered from cite it, which is right in code a maintainer
     * reads beside the specification and wrong on a page an operator reads:
     * "(§8.17.3, §8.17.4)" is a reference nobody reading the manual can
     * follow. A citation woven into a sentence cannot be cut without breaking
     * the sentence, so those are reworded at their source instead, and
     * `NoSpecificationCitationsTest` fails on any that remain.
     */
    public static function withoutCitations(string $text): string
    {
        $citation = '(?:§ ?|SPEC )\d+(?:\.\d+)*';

        return (string) preg_replace('/ ?\((?:'.$citation.')(?:(?:, | and |; )(?:'.$citation.'))*\)/u', '', $text);
    }
}
