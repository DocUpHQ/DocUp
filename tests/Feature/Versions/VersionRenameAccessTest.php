<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Versions;

use App\Access\ComponentCeiling;
use App\Access\PublicReadability;
use App\Access\ReaderPolicies;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\Projects;
use App\Support\Uuid;
use App\Versions\ExplicitVersionOrder;
use App\Versions\VersionOperations;
use App\Versions\VersionRefused;
use App\Versions\VersionRejection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §12.3 (RM-432): renaming a version changes its address, and never who may
 * read it.
 *
 * Access rules, share links and reader tokens name versions by slug. A rename
 * needs `project.update`, which a maintainer holds. Changing who can read needs
 * `project.visibility.update`, which a maintainer does not.
 */
final class VersionRenameAccessTest extends TestCase
{
    use DatabaseTransactions;

    private Project $project;

    private ReaderPolicies $policies;

    private VersionOperations $versions;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $organisation = Organisation::query()->create(['name' => 'Rename', 'slug' => 'rename-'.bin2hex(random_bytes(4))]);
        $context->for($organisation->id);

        $this->project = (new Projects)->create($organisation->id, 'rename-'.bin2hex(random_bytes(4)), 'Rename', visibility: AccessLevel::Public);
        $this->policies = app(ReaderPolicies::class);
        $this->policies->createFor($this->project);
        $this->versions = app(VersionOperations::class);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** @return array<string, array{0: bool, 1: array<string, string>}> */
    public static function guards(): array
    {
        return [
            'a rule that asks for a sign-in' => [true, ['leaf' => 'binding']],
            'a rule that refuses everybody' => [false, ['leaf' => 'public']],
        ];
    }

    /**
     * 🛑 Abuse corpus `authz-038`: the guarded version is still guarded under
     * its new name, and "everything else is open" does not reach it.
     *
     * @param  array<string, string>  $requirement
     */
    #[DataProvider('guards')]
    public function test_a_guarded_version_stays_guarded_after_a_rename(bool $allow, array $requirement): void
    {
        $partners = $this->version('partners');
        $guard = $this->rule(['partners'], $allow, $requirement);
        $this->rule([], true, ['leaf' => 'public']);
        $this->assertFalse($this->anonymousMayRead($partners), 'the rule protects it before the rename, or this test proves nothing');

        $epoch = (int) $this->project->refresh()->authz_epoch;
        $this->versions->rename($partners, 'partners-2026');

        $this->assertSame(AbuseCorpus::expect('authz-038'), $this->refusal($partners->refresh()), '🛑 the rename lifted the rule');
        $this->assertSame(['partners-2026'], $this->slugsOf($guard));
        $this->assertGreaterThan($epoch, (int) $this->project->refresh()->authz_epoch, 'grants and cached decisions are refused');
        $this->assertSame(1, DB::table('audit_events')->where('action', 'reader_policy_rule.version_renamed')->where('subject_id', $this->project->id)->count());
    }

    /** One rule covers `en/v2` and `fr/v2`, and goes on covering both when one is renamed. */
    public function test_a_rule_shared_by_two_languages_keeps_both(): void
    {
        $english = $this->version('v2');
        $french = $this->version('v2', 'fr');
        $guard = $this->rule(['v2'], true, ['leaf' => 'binding']);
        $germanOnly = $this->rule(['v2'], true, ['leaf' => 'binding'], ['de']);
        $this->rule([], true, ['leaf' => 'public']);

        $this->versions->rename($english, 'v2-old');

        $this->assertSame(['v2', 'v2-old'], $this->slugsOf($guard));
        $this->assertSame(['v2'], $this->slugsOf($germanOnly), 'a rule for another language is not about this version');
        $this->assertFalse($this->anonymousMayRead($english->refresh()));
        $this->assertFalse($this->anonymousMayRead($french->refresh()));

        /* And the second one joins the first under the slug the rule names already. */
        $this->versions->rename($french, 'v2-old');
        $this->assertSame(['v2-old'], $this->slugsOf($guard));
    }

    /**
     * 🛑 A slug a rule names is that rule's access, so taking it is refused
     * unless the actor may change who can read.
     */
    public function test_a_rename_may_not_take_a_slug_another_rule_names(): void
    {
        $partners = $this->version('partners');
        $this->rule(['demo'], true, ['leaf' => 'public']);
        $this->rule([], true, ['leaf' => 'binding']);

        try {
            $this->versions->rename($partners, 'demo');
            $this->fail('🛑 a maintainer opened a version by naming it after an open one');
        } catch (VersionRefused $refused) {
            $this->assertSame(VersionRejection::SlugNamedByRule->identifier(), $refused->identifier());
        }

        $this->assertSame('partners', $partners->refresh()->slug);

        $this->versions->rename($partners, 'demo', mayChangeAccess: true);
        $this->assertTrue($this->anonymousMayRead($partners->refresh()), 'somebody who may open a version may also do it this way');
    }

    /** The same, the other way round: the guard must not land on another language's version. */
    public function test_a_rename_may_not_carry_a_rule_onto_another_languages_version(): void
    {
        $english = $this->version('v2');
        $this->version('v3', 'fr');
        $this->rule(['v2'], true, ['leaf' => 'public']);
        $this->rule([], true, ['leaf' => 'binding']);

        $this->expectException(VersionRefused::class);
        $this->versions->rename($english, 'v3');
    }

    /** 🛑 A share link follows the version it was issued for, and does not open the next one to take its slug. */
    public function test_a_share_link_follows_its_version(): void
    {
        $version = $this->version('v2');
        $id = Uuid::v7();
        DB::table('auth_provider_bindings')->insert([
            'id' => $binding = Uuid::v7(), 'organisation_id' => $this->project->organisation_id, 'scope_type' => 'project', 'scope_id' => $this->project->id,
            'type' => 'shared_link', 'name' => 'links', 'config' => '{}', 'state' => 'active', 'shareable' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('reader_credentials')->insert([
            'id' => $id, 'organisation_id' => $this->project->organisation_id, 'project_id' => $this->project->id, 'binding_id' => $binding,
            'kind' => 'shared_link', 'label' => 'a link', 'secret_hash' => bin2hex(random_bytes(32)), 'secret_hash_prefix' => bin2hex(random_bytes(4)),
            'version_selector' => json_encode(['v2', 'v1']), 'path_patterns' => '[]', 'expires_at' => now()->addDay(), 'uses' => 0, 'audiences' => 'docs', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->versions->rename($version, 'v2-old');

        $this->assertSame('["v1", "v2-old"]', DB::table('reader_credentials')->where('id', $id)->value('version_selector'));
    }

    /** §8.6.9: the version keeps its place in an order written by hand. */
    public function test_the_projects_own_order_follows_the_rename(): void
    {
        $this->project->forceFill(['version_order' => ['v3', 'v2', 'v1']])->save();

        $this->versions->rename($this->version('v2'), 'v2-lts');

        $this->assertSame(['v3', 'v2-lts', 'v1'], ExplicitVersionOrder::slugsOf($this->project->refresh()->version_order));
    }

    private function version(string $slug, string $language = 'en'): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->project->organisation_id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => $language,
            'visibility' => AccessLevel::Public->value,
        ])->save();

        return $version;
    }

    /**
     * @param  list<string>  $slugs
     * @param  array<string, string>  $requirement
     * @param  list<string>  $languages
     */
    private function rule(array $slugs, bool $allow, array $requirement, array $languages = []): string
    {
        return $this->policies->addRule($this->project, label: 'a rule', allow: $allow, requirement: $requirement, versionSlugs: $slugs, languages: $languages);
    }

    /** @return list<string> */
    private function slugsOf(string $ruleId): array
    {
        /** @var array{slugs: list<string>} $selector */
        $selector = json_decode((string) DB::table('reader_policy_rules')->where('id', $ruleId)->value('version_selector'), true);

        return $selector['slugs'];
    }

    private function anonymousMayRead(ProjectVersion $version): bool
    {
        return (new PublicReadability)->anonymousMayRead($this->project->refresh(), $version, ComponentCeiling::none());
    }

    private function refusal(ProjectVersion $version): string
    {
        $decision = (new PublicReadability)->decide($this->project->refresh(), $version, ComponentCeiling::none());

        return match ($decision->reason->value) {
            'rule_denied' => 'requirement_unsatisfied',
            default => $decision->reason->value,
        };
    }
}
