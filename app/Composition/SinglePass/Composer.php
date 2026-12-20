<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition\SinglePass;

use App\Builds\Toolchain\ToolchainPreset;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Composition\ModeBehaviour;
use App\Config\DocupConfig;

/**
 * 🛑 §8.7.12's "DocUp generating the playbook or include file", and the
 * per-preset precedence §17's Phase 15 asks to be documented.
 *
 * > "**Deliverables:** … **server-generated** playbook and include files
 * > from the resolved plan, with documented per-preset precedence when a
 * > repository ships its own"
 *
 * The precedence is {@see self::precedence()} and it is a **closed table**:
 * every shipped preset has an entry, and a preset with no generator is
 * refused rather than built. That is the whole of the phase's safety
 * argument in one place — a toolchain DocUp cannot write the source list
 * for is a toolchain where the repository writes it, which is precisely
 * what §8.7.12 forbids.
 *
 * 🛑 **A refusal is the right answer for the other six**, not a fallback to
 * `mount`. Falling back would mean a project set to `single_pass` quietly
 * serving the other mode's behaviours — different 404 chain, different
 * cross-reference mechanism, different failure domain — which is the
 * ambiguity §8.7.13 calls "the single largest specification risk in the
 * composition area".
 */
final readonly class Composer
{
    /**
     * What happens to a repository's own generator configuration, per
     * preset. Rendered into the operator documentation and asserted by a
     * test, for the reason §8.7.13 gives about the mode matrix.
     *
     * A method rather than a constant. A constant's expression is evaluated
     * when the class is compiled, where no coverage driver sees it, so §9.4's
     * mutation gate counted every word of this table as untested and could
     * run no test against it. Here, `ModeBehaviourTest` holds every word to
     * the committed documentation.
     *
     * @return array<string, string>
     */
    public static function precedence(): array
    {
        return [
            'antora' => 'DocUp writes the playbook into `/workspace/composition` and points Antora at it '
                .'with no `--fetch`. A repository\'s own `antora-playbook.yml` stays on disk and is '
                .'**never read**, so it can neither add a source nor redirect one. Each source\'s own '
                .'`antora.yml` is still authoritative for its component name, version and nav — that is '
                .'the source\'s own content, not the site\'s shape.',

            'mkdocs' => 'Not supported. `mkdocs-monorepo-plugin` composes through `!include`, which reads '
                .'a path out of the included file — so a contributing repository would be able to name a '
                .'fourth source from inside its own `mkdocs.yml`, and only the project may choose its sources. Composing MkDocs '
                .'safely means DocUp generating a file per source and discarding each repository\'s own, '
                .'and that is a different feature from including theirs.',

            // §8.7.12 names `sphinx-multiproject`; this is why it is not used,
            // recorded as a proposed amendment to §8.7.12.
            'sphinx' => 'Not supported. `sphinx-multiproject` selects **one** docset per build through a '
                .'`PROJECT` environment variable: it builds many docsets from one repository, not one site '
                .'from many repositories. Sphinx\'s answer to this shape is intersphinx, which is `mount` '
                .'mode and its cross-references.',

            'mdbook' => 'Not supported. mdBook has one `SUMMARY.md` and one source root by design.',
            'docusaurus' => 'Not supported. Multi-instance plugins compose docsets inside one repository, '
                .'not across checkouts, and the configuration that would do it is the repository\'s own JavaScript.',
            'vitepress' => 'Not supported, for the same reason as Docusaurus: the configuration is executable '
                .'and is the repository\'s.',
            'starlight' => 'Not supported, for the same reason as Docusaurus.',
        ];
    }

    /** @param  AntoraPlaybook  $antora  the Antora playbook for a plan (§8.7.12) */
    public function __construct(private AntoraPlaybook $antora = new AntoraPlaybook) {}

    /**
     * Generate the composition for one preset, or refuse.
     *
     * @param  list<SourceSlot>  $slots  every contributing source, primary first
     * @param  DocupConfig  $primary  the primary component's configuration
     * @param  array<string, string>  $refs  the ref each source was pinned at, keyed by
     *                                       the hex of its source id, for its edit links
     *
     * @throws CompositionRefused when the preset cannot be composed, or the
     *                            composition it would need is incomplete
     */
    public function compose(
        ToolchainPreset $preset,
        array $slots,
        DocupConfig $primary,
        string $uiBundle,
        array $refs = [],
    ): GeneratedComposition {
        if ($preset->key !== 'antora') {
            throw CompositionRefused::of(
                CompositionRejection::SinglePassUnsupportedToolchain,
                $preset->name.' cannot be composed in a single pass: '
                    .(self::precedence()[$preset->key] ?? 'no precedence is documented for this preset'),
            );
        }

        return $this->antora->generate($slots, $primary, $uiBundle, $refs);
    }

    /** Whether a preset can be composed at all, for a check before a build row exists. */
    public function supports(ToolchainPreset $preset): bool
    {
        return $preset->key === 'antora';
    }

    /**
     * The precedence table as the Markdown the operator documentation
     * carries, generated for the reason {@see ModeBehaviour}
     * gives: one statement with two readers rather than two that drift.
     */
    public static function precedenceMarkdown(): string
    {
        $lines = [
            '| Preset | `single_pass` | What happens to the repository\'s own configuration |',
            '|---|---|---|',
        ];

        foreach (self::precedence() as $preset => $rule) {
            $supported = str_starts_with($rule, 'Not supported') ? 'refused' : '**supported**';
            $lines[] = '| `'.$preset.'` | '.$supported.' | '.str_replace('|', '\\|', $rule).' |';
        }

        return implode("\n", $lines)."\n";
    }
}
