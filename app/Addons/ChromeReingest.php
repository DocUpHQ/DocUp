<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Addons;

use App\Artifacts\ArtifactIngestor;
use App\Artifacts\ArtifactStore;
use App\Artifacts\ChromeInjector;
use App\Artifacts\Publisher;
use App\Artifacts\StoredTree;
use App\Artifacts\TarArchiveWriter;
use App\Auth\OrganisationContext;
use App\Models\Build;
use App\Models\ProjectVersion;
use App\Support\Uuid;

/**
 * 🛑 §8.15.4's re-ingest job: "`builds.injector_version` MUST be stamped and a
 * re-ingest job MUST ship."
 *
 * ## Why one has to exist at all
 *
 * §8.15.1 puts two tags in every built HTML document **at ingest**, and §8.8.1
 * makes an artifact write-once. So when the tags change — a new loader path, a
 * third tag, a corrected escape — every artifact already in the store carries
 * the old generation and there is no way to edit it. §8.15.4's answer is the
 * stamp plus this: a deliberate re-ingest of a known set.
 *
 * ## 🛑 It re-publishes; it does not rewrite
 *
 * The stored tree is read back, tarred, and handed to the one
 * {@see Publisher::publishUpload()} — which runs the one
 * {@see ArtifactIngestor}, applies the current
 * {@see ChromeInjector}, writes a **new** build under a **new** id and flips the
 * version pointer through the same compare-and-swap an ordinary publish uses.
 *
 * Nothing is mutated in place, and that is the requirement rather than caution:
 * §8.8.1's write-once is what makes provenance mean anything (§8.5.24), and an
 * artifact whose bytes changed after publication would make every recorded
 * digest a lie. The old build stays exactly as it was and stops being pointed
 * at.
 *
 * 🛑 **And it needs no repository.** That is the point of re-ingesting rather
 * than rebuilding: §8.19.6's direct uploads have no source to rebuild from, a
 * repository may have moved or been deleted, and a rebuild would pick up
 * upstream changes nobody asked for — so "re-apply the current injector to the
 * bytes we have" is both cheaper and the only thing that is correct for every
 * build in the table.
 *
 * ## What is copied and what is not
 *
 * Only the format directories a build's own output contract produces. The
 * build's `manifest/` and `provenance/` are **excluded**, for the reason
 * {@see StoredTree} gives, which a cached fragment's re-archive shares:
 * they are facts about that build and the ingest re-emits them for the new one.
 * Copying them would attribute the new build's output to the old build's plan.
 */
final readonly class ChromeReingest
{
    /**
     * @param  ArtifactStore  $store  where artifact trees are kept
     * @param  Publisher  $publisher  publication, rollback and pinning (§8.8.4–§8.8.8)
     * @param  OrganisationContext  $context  reads across organisations, and then within the one in
     *                                        question
     * @param  PublishedBuild  $published  which build a version actually publishes
     */
    public function __construct(
        private ArtifactStore $store,
        private Publisher $publisher,
        private OrganisationContext $context,
        private PublishedBuild $published,
    ) {}

    /**
     * Every published build stamped with an injector older than the current one.
     *
     * 🛑 **Published only.** A superseded build is not re-ingested: no reader
     * can reach it, §20.3's reaper will collect it, and re-publishing it would
     * flip a pointer backwards. The query is therefore over the versions, not
     * over `builds`.
     *
     * 🛑 And `published`, not only a manifest pointer (RM-225). A withdrawn
     * version keeps its `published_manifest_id` (§8.7.7 withdraws by the
     * flag and pins it), so selecting on the pointer alone re-ingested every
     * withdrawn version on every run, each into a build no reader can reach.
     *
     * @return list<ProjectVersion>
     */
    public function stale(): array
    {
        return $this->context->acrossAllOrganisations(function (): array {
            /** @var list<ProjectVersion> $versions */
            $versions = ProjectVersion::withoutGlobalScopes()
                ->where('published', true)
                ->whereNotNull('published_manifest_id')
                ->orderBy('created_at')
                ->get()
                ->all();

            return array_values(array_filter(
                $versions,
                fn (ProjectVersion $version): bool => $this->isStale($version),
            ));
        });
    }

    /**
     * Re-ingest one version's published build.
     *
     * @param  string  $workDirectory  where the intermediate archive is written
     * @return string|null the new build's id as text, or null when there was
     *                     nothing to copy
     *
     * @throws ReingestRefused when the version would not, or did not, move onto the new build
     */
    public function reingest(ProjectVersion $version, string $workDirectory): ?string
    {
        $build = $this->published->forVersion($version);

        if (! $build instanceof Build) {
            return null;
        }

        // RM-657: before a copy is stored, so a version that cannot move costs no quota on every run.
        $this->assertCanMove($version);

        $buildIdText = Uuid::toText($build->id);
        $prefix = $this->store->prefixFor($buildIdText);

        // §8.23.3: a root page DocUp wrote from the references is written
        // again from them; copied, it would be read as the artifact's own.
        $keys = StoredTree::keys($this->store, $prefix, $build->openapi_index_generated === true);

        if ($keys === []) {
            /*
             * The prefix is empty. §20.3's reaper has already collected it, or
             * the store was emptied out of band — either way there are no bytes
             * to re-inject and inventing an empty publish would withdraw the
             * version's content.
             */
            return null;
        }

        $archive = rtrim($workDirectory, '/\\').'/reingest-'.$buildIdText.'.tar';

        // One file at a time (RM-551), never the whole tree in memory.
        TarArchiveWriter::write($archive, StoredTree::contents($this->store, $keys));

        try {
            return $this->context->withinOrganisation(
                (string) $version->organisation_id,
                function () use ($version, $archive, $build): string {
                    // RM-834: the copy takes the old build's commit, refs and pins, so any selector finds it.
                    $outcome = $this->publisher->publishUpload($version, $archive, replacing: $build);
                    $built = $outcome->build === null ? '' : Uuid::toText($outcome->build->id);
                    $served = $this->published->forVersion($version->refresh());

                    // 🛑 RM-657: done means readers get the new build, not that a publish ran.
                    if ($built === '' || ! $served instanceof Build || Uuid::toText($served->id) !== $built) {
                        $reason = $outcome->refusal() ?? 'not_selected';

                        throw new ReingestRefused($reason, self::REMEDIES[$reason]);
                    }

                    return $built;
                },
            );
        } finally {
            // The intermediate is never kept: the bytes are in the store twice
            // already and a stale tar in a work directory is a disclosure
            // waiting for somebody to serve the directory.
            @unlink($archive);
        }
    }

    /**
     * What a person has to do, by refusal (RM-657).
     *
     * @var array<'pinned'|'not_selected'|'not_primary'|'awaiting_approval'|'awaiting_component'|'lost_race', string>
     */
    private const array REMEDIES = [
        'not_primary' => 'a component mounted beside the main one carries the old chrome, and only its own build can replace it: rebuild the version',
        'pinned' => 'pinned by a rollback: unpin it, or publish its build again deliberately',
        'not_selected' => 'a mount did not select the new build; rebuild the version',
        'awaiting_approval' => 'its publishing is manual: approve the new build',
        'awaiting_component' => 'a component it needs has no build yet',
        'lost_race' => 'another publish won; run again',
    ];

    /**
     * Refuse a version a re-ingested build could not reach.
     *
     * 🛑 A rollback pin (§8.8.5) refuses every automatic publish, and this is
     * one, so the pin is respected rather than overridden. A mount's selector
     * is not refused here (RM-834): the copy inherits what selected the old
     * build.
     *
     * @throws ReingestRefused
     */
    private function assertCanMove(ProjectVersion $version): void
    {
        if ($version->pinned) {
            throw new ReingestRefused('pinned', self::REMEDIES['pinned']);
        }

        /*
         * RM-834: no selector is refused before the copy any more. The copy
         * carries the old build's commit, refs and pinned mounts, so a mount
         * selecting by ref, commit, tag or pinned build selects it as it did
         * the old one. The check after publishing still says `not_selected`
         * if a mount, against that, did not move.
         */

        /*
         * 🛑 RM-658: a re-ingest republishes the primary build only. A stale
         * build under another mount would stay stale, and the version would
         * be found again on every run, so it is refused before anything is
         * stored.
         */
        $primary = $this->published->forVersion($version);

        foreach ($this->published->allFor($version) as $build) {
            if ($build->id !== $primary?->id && self::stamped($build)) {
                throw new ReingestRefused('not_primary', self::REMEDIES['not_primary']);
            }
        }
    }

    /** Whether this version's published build predates the current injector. */
    private function isStale(ProjectVersion $version): bool
    {
        // RM-658: any mounted build, not the primary's alone.
        foreach ($this->published->allFor($version) as $build) {
            if (self::stamped($build)) {
                return true;
            }
        }

        return false;
    }

    /** Whether one build was injected by an older injector. */
    private static function stamped(Build $build): bool
    {
        /*
         * Null means the build produced no HTML at all, which is never stale:
         * there is nothing in it carrying §8.15.1's tags. Ingest writes the
         * null for exactly this reason — "so the re-ingest job's query does not
         * return artifacts with nothing to do".
         */
        return $build->injector_version !== null
            && $build->injector_version < ChromeInjector::VERSION;
    }
}
