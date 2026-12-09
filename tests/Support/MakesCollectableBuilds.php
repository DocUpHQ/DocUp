<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Artifacts\ArtifactStore;
use App\Auth\OrganisationContext;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Support\Uuid;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * One organisation with one version, one component and builds on real bytes.
 *
 * Shared by §8.8.9's collector tests and its abuse-corpus cases, which assert
 * different things about the same world. Extracted rather than copied because
 * the fixture encodes two rules that are easy to get subtly wrong and would
 * then be wrong in two files: `builds.inflight` and `components.mount_path_hash`
 * are generated columns that must not be written, and `builds.id_text` is also
 * generated — so it is NULL on a model in memory and {@see self::text()} is the
 * only safe way to name a build in operator-facing configuration.
 */
trait MakesCollectableBuilds
{
    protected OrganisationContext $context;

    protected Organisation $organisation;

    protected ProjectVersion $version;

    protected Component $component;

    protected ArtifactStore $store;

    protected Carbon $now;

    /**
     * The world, on a faked artifacts disk.
     *
     * Call from `setUp()` after `parent::setUp()`.
     */
    protected function bootCollectableBuilds(string $slug): void
    {
        Storage::fake('artifacts');

        $this->store = app(ArtifactStore::class);
        $this->now = Carbon::parse('2026-07-01 03:00:00', 'UTC');

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Collector Co',
            'slug' => $slug.'-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $project = Project::query()->create(['slug' => 'docs', 'name' => 'Docs']);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        $this->component = $this->aComponent('guide', 'Guide');
    }

    protected function aComponent(string $key, string $name): Component
    {
        $component = new Component;
        $component->forceFill([
            'organisation_id' => $this->organisation->id,
            'key' => $key,
            'name' => $name,
        ])->save();

        return $component;
    }

    /**
     * A terminal build with two real objects under its §8.8.1 prefix.
     *
     * Bytes rather than rows alone, because every phase of the collector is
     * about where the bytes are and a row-only fixture would let a sweep that
     * moved nothing pass.
     */
    protected function aBuild(string $state, Carbon $finishedAt, ?Component $component = null): Build
    {
        $build = new Build;
        $build->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => ($component ?? $this->component)->id,
            'content_key' => hash('sha256', $state.$finishedAt->toIso8601String().bin2hex(random_bytes(8))),
            'state' => $state,
            'kind' => 'full',
            'file_count' => 2,
            'total_bytes' => 64,
            'started_at' => $finishedAt->copy()->subMinute(),
            'queued_at' => $finishedAt->copy()->subMinutes(2),
            'finished_at' => $finishedAt,
        ])->save();

        $prefix = $this->store->prefixFor($this->raw($build));
        $this->store->put($prefix.'/html/index.html', '<!doctype html><title>x</title>');
        $this->store->put($prefix.'/manifest/manifest.json', '{"files":{}}');

        return $build;
    }

    /**
     * Three newer published builds, so an older one falls outside §20.3's
     * retained window and becomes collectable at all.
     *
     * 🛑 Needed by most tests here, and the reason is worth stating: the newest
     * N copies per (version, component) are live *by retention alone*, pointers
     * or no pointers. Without this, a test that creates one build and asserts
     * it survives proves nothing about the rule it names.
     */
    protected function retainedCopiesNewerThan(Carbon $candidateFinishedAt, ?Component $component = null): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->aBuild('published', $candidateFinishedAt->copy()->addDays($i), $component);
        }
    }

    /** A manifest revision naming one build, pointed at by nothing yet. */
    protected function manifestNaming(Build $build): ProjectVersionManifest
    {
        $manifest = new ProjectVersionManifest;
        $manifest->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'revision' => ProjectVersionManifest::query()->count() + 1,
            'mounts_json' => ['mounts' => []],
        ])->save();

        DB::table('manifest_builds')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->getRawOriginal('id'),
            'manifest_id' => $manifest->getRawOriginal('id'),
            'component_id' => $build->getRawOriginal('component_id'),
            'build_id' => $build->getRawOriginal('id'),
            'created_at' => $this->now,
        ]);

        return $manifest;
    }

    /** §8.8.4's compare-and-swap, as far as the collector can see it. */
    protected function publishManifestNaming(Build $build): void
    {
        $manifest = $this->manifestNaming($build);

        $this->version->forceFill(['published_manifest_id' => $manifest->getRawOriginal('id')])->save();
    }

    /**
     * §8.8.7's `pinned_build` mount, with the selector written the way an
     * operator's YAML writes it: UUID text.
     */
    protected function pinMountTo(Build $build): void
    {
        DB::table('component_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->getRawOriginal('id'),
            'project_version_id' => $this->version->getRawOriginal('id'),
            'component_id' => $build->getRawOriginal('component_id'),
            'mount_path' => '/',
            'base_url_mode' => 'relative',
            'selector_kind' => 'pinned_build',
            'selector_value' => $this->text($build),
            'is_required' => true,
            'is_primary' => true,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);
    }

    /** The raw BINARY(16) key, which is what every liveness set is keyed by. */
    protected function raw(Build $build): string
    {
        return (string) $build->getRawOriginal('id');
    }

    /**
     * The canonical UUID text of a build.
     *
     * 🛑 Not `$build->id_text`: that column is generated by MySQL, so it is
     * NULL on the instance that just inserted the row. A fixture reading it
     * writes a NULL selector and the test passes for the wrong reason.
     */
    protected function text(Build $build): string
    {
        return Uuid::toText($this->raw($build));
    }
}
