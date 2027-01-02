<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Artifacts\ArtifactReaper;
use App\Artifacts\ArtifactStore;
use App\Auth\OrganisationContext;
use App\Builds\BuildIdentity;
use App\Builds\BuildPlan;
use App\Builds\ComponentVariables;
use App\Builds\ServedAddress;
use App\Builds\Toolchain\ToolchainPresets;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 §8.7.9 and §8.7.11: which builds are the same build, and the address one
 * is made for.
 *
 * The pipeline's use of both is {@see PipelineThroughAFakeRunnerTest}'s. This
 * is the shapes of address and the collisions that one build cannot show.
 */
final class BuildIdentityTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private Component $component;

    private ComponentMount $mount;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Identity Co', 'slug' => 'identity-'.bin2hex(random_bytes(4))]);
        $context->for($this->organisation->id);

        $this->project = Project::query()->create(['slug' => 'handbook-'.bin2hex(random_bytes(3)), 'name' => 'Handbook', 'visibility' => 'public']);
        $this->component = Component::query()->create(['key' => 'handbook-'.bin2hex(random_bytes(3)), 'name' => 'Handbook', 'min_access' => 'public']);
        [$this->version, $this->mount] = $this->versionOf($this->project, 'v2');
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /**
     * 🛑 §8.7.12: one build of several components is not a build of the first
     * of them. Stored under that component's own key it was published by
     * another project that mounts the component alone, which then served every
     * other component's pages too.
     */
    public function test_a_composed_build_is_never_reused_as_one_components(): void
    {
        $composed = $this->identity(composed: true);
        $build = $this->finished($composed->opening(Uuid::v7()));

        $elsewhere = Project::query()->create(['slug' => 'other-'.bin2hex(random_bytes(3)), 'name' => 'Other', 'visibility' => 'public']);
        [$version] = $this->versionOf($elsewhere, 'v2');

        $this->assertNull($this->identity($version)->reusable(), 'a composed site was offered as one component of it');
        $this->assertSame($build->id, $this->identity($version, composed: true)->reusable()?->id, 'the same composition is the same build');
    }

    /** §8.7.12: a composed build's key holds no address, so it is never told one. */
    public function test_a_composed_build_is_told_no_address(): void
    {
        $this->mount->forceFill(['base_url_mode' => 'injected'])->save();

        $this->assertNull($this->identity(composed: true)->opening(Uuid::v7())['base_path']);
        $this->assertSame('/en/v2/', $this->identity()->opening(Uuid::v7())['base_path']);
    }

    /**
     * 🛑 The mount decides, then the component: §8.7.11 lets a mount override
     * its component's default, in both directions.
     */
    public function test_a_mounts_mode_overrides_its_components(): void
    {
        $this->component->forceFill(['default_base_url_mode' => 'injected'])->save();
        $this->assertSame('/en/v2/', $this->identity()->servedPath(false));

        $this->mount->forceFill(['base_url_mode' => 'relative'])->save();
        $this->assertNull($this->identity()->servedPath(false));
        $this->assertSame('/en/v2/', $this->identity()->servedPath(true), 'the generator writes it whatever was declared');
    }

    /**
     * §8.7.9: two builds that settle on one key at the same moment both build,
     * and the one that lost the key is shared with nobody.
     */
    public function test_a_build_that_loses_its_key_is_built_and_not_shared(): void
    {
        $docusaurus = ToolchainPresets::get('docusaurus');
        [$otherVersion] = $this->versionOf(Project::query()->create(['slug' => 'twin-'.bin2hex(random_bytes(3)), 'name' => 'Twin', 'visibility' => 'public']), 'v2');

        // Neither knew the generator when it was opened, so each has a key of its own here.
        $first = $this->finished(['content_key' => hash('sha256', 'first'), 'base_path' => null]);
        $second = $this->finished(['content_key' => hash('sha256', 'second'), 'base_path' => null]);

        $this->identity()->settle($first, $docusaurus);
        $this->identity($otherVersion)->settle($second, $docusaurus);

        $this->assertSame('/en/v2/', $first->refresh()->base_path);
        $this->assertSame('/en/v2/', $second->refresh()->base_path, 'the build that lost the key was not told its address');
        $this->assertNotSame($first->content_key, $second->content_key);
        $this->assertSame($first->id, $this->identity($otherVersion)->reusable()?->id);
    }

    /**
     * 🛑 RM-825 (§8.7.9): a public variable's value is in the key, so a changed
     * one rebuilds at the same commit, and a no-op save does not; a secret is
     * in it by its ciphertext, so setting one rebuilds and its value is never
     * hashed; and a fork build, which gets no variables, keys as if there
     * were none.
     */
    public function test_a_changed_variable_changes_the_key(): void
    {
        $key = fn (bool $fork = false): string => $this->identity(fromFork: $fork)->opening(Uuid::v7())['content_key'];
        $variables = app(ComponentVariables::class);

        $none = $key();
        $forkWithNone = $key(fork: true);
        $variables->set($this->component, 'DOCS_TITLE', 'One', isPublic: true);
        $one = $key();

        $this->assertNotSame($none, $one, 'a public variable did not reach the key, so a build after setting it answered unchanged');

        $variables->set($this->component, 'DOCS_TITLE', 'One', isPublic: true);
        $this->assertSame($one, $key(), 'saving the same value changed the key');

        $variables->set($this->component, 'DOCS_TITLE', 'Two', isPublic: true);
        $two = $key();
        $this->assertNotSame($one, $two, 'a changed public value kept the key');

        $variables->set($this->component, 'API_TOKEN', 'secret-value', isPublic: false);
        $secret = $key();
        $this->assertNotSame($two, $secret, 'a new secret did not rebuild');

        $variables->set($this->component, 'API_TOKEN', 'another-secret', isPublic: false);
        $this->assertNotSame($secret, $key(), 'a changed secret kept the key');

        $this->assertSame($forkWithNone, $key(fork: true), 'a fork build, which gets no variables, keyed on them');
    }

    /** A wrong guess is put right in both directions (§8.7.11). */
    public function test_a_component_that_changed_generator_stops_being_given_an_address(): void
    {
        $this->finished(['content_key' => hash('sha256', 'before'), 'base_path' => '/en/v2/']);
        $this->assertTrue(ServedAddress::wasWrittenInto($this->component));

        $build = $this->finished($this->identity()->opening($id = Uuid::v7()), $id);
        $this->assertSame('/en/v2/', $build->base_path, 'the guess is what the last build needed');

        $this->identity()->settle($build, ToolchainPresets::get('mkdocs'));
        $this->assertNull($build->refresh()->base_path);
        $this->assertSame($build->id, $this->identity()->reusable()?->id);
        $this->assertFalse(ServedAddress::wasWrittenInto($this->component));
    }

    /**
     * 🛑 A build gives its key back once it can satisfy nobody: when it failed,
     * and when its files have gone. One still running keeps it, which is what
     * refuses a duplicate.
     */
    public function test_only_a_build_that_can_satisfy_nobody_gives_its_key_back(): void
    {
        $key = $this->identity()->opening(Uuid::v7())['content_key'];
        $build = $this->finished(['content_key' => $key, 'base_path' => null]);
        $held = fn (): bool => $build->refresh()->content_key === $key;

        $this->identity()->release();
        $this->assertTrue($held(), 'a build that can be reused lost its key');

        $build->forceFill(['state' => 'running'])->save();
        app(ArtifactReaper::class)->discard($build);
        $this->identity()->release();
        $this->assertTrue($held(), 'a running build lost its key');
        $this->assertTrue($this->identity()->isInFlight());

        $build->forceFill(['state' => 'published'])->save();
        $this->assertNull($this->identity()->reusable(), 'a build with no files was offered');
        $this->identity()->release();
        $this->assertFalse($held());

        $build->forceFill(['state' => 'failed', 'content_key' => $key])->save();
        $this->identity()->release();
        $this->assertFalse($held());
    }

    /** A plan that pinned no commit identifies nothing, so nothing is reused for it. */
    public function test_a_plan_with_no_commit_matches_no_build(): void
    {
        $identity = $this->identity(commit: '');

        $this->assertNull($identity->reusable());
        $this->assertFalse($identity->isInFlight());
        $this->assertNotSame($identity->opening(Uuid::v7())['content_key'], $identity->opening(Uuid::v7())['content_key']);
    }

    /**
     * §8.7.11: the whole path from the host's root, for every shape of address
     * §10.5 can give a version.
     *
     * @param  array<string, string>  $project
     * @param  array<string, string|int|null>|null  $domain  null for a project on no host yet
     */
    #[DataProvider('addresses')]
    public function test_the_address_is_the_one_the_version_is_served_at(array $project, ?array $domain, string $mountedAt, string $expected): void
    {
        $this->project->forceFill($project)->save();
        $this->mount->forceFill(['mount_path' => $mountedAt])->save();

        if ($domain !== null) {
            $this->host($domain);
        }

        $this->assertSame($expected, ServedAddress::of($this->version->refresh(), $this->mount));
    }

    /** @return iterable<string, array{array<string, string>, array<string, string|int|null>|null, string, string}> */
    public static function addresses(): iterable
    {
        yield 'a project on no host yet' => [[], null, '', '/en/v2/'];
        yield 'its own host' => [[], [], '', '/en/v2/'];
        yield 'a component mounted under the version' => [[], [], 'api/rest', '/en/v2/api/rest/'];
        yield 'a prefix on a shared host' => [[], ['path_prefix' => '/docs'], '', '/docs/en/v2/'];
        yield 'the project\'s own prefix as well' => [['url_prefix' => '/handbook'], ['path_prefix' => '/docs'], 'api', '/docs/handbook/en/v2/api/'];
        yield 'versions with no language' => [['versioning_scheme' => 'multi_version'], [], '', '/v2/'];
        yield 'one version, at the root' => [['versioning_scheme' => 'single_version'], [], '', '/'];
        yield 'the host\'s own scheme' => [[], ['versioning_scheme_override' => 'single_version'], 'api', '/api/'];
        yield 'a host that only redirects' => [[], ['path_prefix' => '/old', 'mode' => 'redirect'], '', '/en/v2/'];
    }

    /** §8.10.2: the canonical host's address wins over an older alias's. */
    public function test_the_canonical_address_is_the_one_that_counts(): void
    {
        $this->host(['path_prefix' => '/alias', 'mode' => 'serve']);
        $this->host(['path_prefix' => '/docs']);

        $this->assertSame('/docs/en/v2/', ServedAddress::of($this->version, $this->mount));
    }

    /**
     * §8.20.1: a preview is served at the root of its own host, whatever prefix
     * the project's documentation has, and a preview's host says nothing about
     * any other version.
     */
    public function test_a_preview_has_the_address_of_its_own_host(): void
    {
        $this->host(['path_prefix' => '/docs']);
        $this->host(['mode' => 'serve', 'version_scope' => json_encode(['pr-41'], JSON_THROW_ON_ERROR)], kind: 'preview');
        [$preview, $mount] = $this->versionOf($this->project, 'pr-41', 'preview');

        $this->assertSame('/en/pr-41/', ServedAddress::of($preview, $mount));
        $this->assertSame('/docs/en/v2/', ServedAddress::of($this->version, $this->mount));
    }

    private function identity(?ProjectVersion $version = null, bool $composed = false, string $commit = 'a1b2c3d4', bool $fromFork = false): BuildIdentity
    {
        $version ??= $this->version;
        $request = new BuildRequest;
        $request->forceFill(['project_version_id' => $version->id, 'trigger' => 'manual', 'from_fork' => $fromFork]);

        return BuildIdentity::of($request, $version, $this->component, new BuildPlan(
            versionId: $version->id,
            sources: [['source_id' => 'source', 'repository_id' => 'repository', 'ref' => 'main', 'commit_sha' => $commit, 'source_path' => '']],
            configDigest: '',
            envDigest: 'env',
        ), $composed);
    }

    /** @param  array{content_key: string, base_path: string|null}  $opening */
    private function finished(array $opening, ?string $id = null): Build
    {
        $build = new Build;
        $build->forceFill([
            'id' => $id ?? Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $this->component->id,
            'state' => 'success_unpublished',
            'kind' => 'full',
            'log_capped' => false,
            'finished_at' => now(),
            ...$opening,
        ])->save();

        // Only a build whose files are still there is reused.
        $store = app(ArtifactStore::class);
        $store->put($store->keyFor($build->id, 'html/index.html'), '<!doctype html>');

        return $build;
    }

    /** @return array{ProjectVersion, ComponentMount} */
    private function versionOf(Project $project, string $slug, string $kind = 'channel'): array
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => $kind,
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $this->component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();

        return [$version, $mount];
    }

    /** @param  array<string, string|int|null>  $mount */
    private function host(array $mount, string $kind = 'custom'): void
    {
        $domain = new Domain;
        $domain->forceFill([
            'organisation_id' => $this->organisation->id,
            'host' => 'h'.bin2hex(random_bytes(6)).'.example.net',
            'kind' => $kind,
        ])->save();

        (new DomainMount)->forceFill([
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domain->id,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            ...$mount,
        ])->save();
    }
}
