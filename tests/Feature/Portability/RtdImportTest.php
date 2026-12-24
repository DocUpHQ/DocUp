<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Portability;

use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Domains\Domains;
use App\Models\Collection;
use App\Models\CollectionProject;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\RedirectRule;
use App\Models\User;
use App\Portability\ImportOptions;
use App\Portability\ImportReport;
use App\Portability\RtdArchiveSource;
use App\Portability\RtdImporter;
use App\Portability\RtdProject;
use App\Portability\RtdSource;
use App\Redirects\RedirectEngine;
use App\Redirects\RedirectKind;
use App\Redirects\Redirects;
use App\Support\Origins;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * §17 Phase 34's exit criterion for the importer, against a real capture.
 *
 * > "Importing a real Read the Docs project reproduces its version list, its
 * > `stable`/`latest` pointers, its redirects and its subproject URLs, with
 * > every imported URL still resolving. Domains arrive as unverified claims
 * > requiring fresh proof."
 *
 * The capture in `tests/Fixtures/rtd` is hand-written to the API v3 shapes
 * verified on 2026-12-07 rather than pulled from an account, and its README
 * says which parts of it are deliberately awkward.
 */
final class RtdImportTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private RtdImporter $importer;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Migrating Co',
            'slug' => 'migr-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->importer = app(RtdImporter::class);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    // ------------------------------------------------- the exit criterion

    public function test_the_version_list_crosses_with_its_pointers(): void
    {
        $this->import();

        $project = $this->project('acme-sdk');

        $slugs = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('language', 'en')
            ->orderBy('slug')
            ->pluck('slug')
            ->all();

        $this->assertSame(['1.9.4', '2.3.0', '2.4.1', 'latest', 'stable'], $slugs);

        /*
         * 🛑 The pull-request build is absent, and not because it was
         * filtered late. §8.20 models a Read the Docs `type=external`
         * version as a preview, and `VersionOperations::create()` refuses it
         * with `version.kind_not_creatable` — so importing it would be an
         * error per open pull request on a project that has hundreds.
         */
        $this->assertNotContains('1142', $slugs);
    }

    public function test_the_default_version_pointer_is_the_one_read_the_docs_named(): void
    {
        $this->import();

        $project = $this->project('acme-sdk');

        $pointed = ProjectVersion::query()->whereKey($project->default_version_id)->first();

        $this->assertInstanceOf(ProjectVersion::class, $pointed);
        $this->assertSame('stable', $pointed->slug, 'the project said default_version: stable');
    }

    public function test_a_hidden_version_arrives_unlisted_and_still_exists(): void
    {
        $this->import();

        $hidden = $this->version('acme-sdk', '1.9.4');

        $this->assertFalse($hidden->listed, 'hidden: true is §8.6.7 listed: false');
        $this->assertTrue($hidden->active, 'and it is still served — hidden is not deactivated');
    }

    /**
     * 🛑 Every documented Read the Docs redirect type, and the names invert.
     *
     * `html_to_clean_url` turns `/page.html` into `/page/`, which is what
     * §8.11.2 calls `clean_url`; `clean_url_to_html` is §8.11.2's
     * `html_extension`. An importer that matched the words rather than the
     * behaviour would silently install the opposite rule, and the symptom
     * would be a redirect loop on somebody else's site.
     */
    public function test_each_redirect_crosses_as_the_type_that_behaves_the_same(): void
    {
        $this->import();

        $project = $this->project('acme-sdk');

        $rules = RedirectRule::query()
            ->where('project_id', $project->id)
            ->orderBy('position')
            ->get()
            ->all();

        $shapes = array_map(
            static fn (RedirectRule $rule): string => $rule->kind->value.' '.$rule->from_pattern.' → '.$rule->to_target,
            $rules,
        );

        $this->assertContains('version_agnostic /install.html → /getting-started/install.html', $shapes);
        $this->assertContains('version_agnostic /guides/:splat → /how-to/:splat', $shapes);
        $this->assertContains('exact /en/1.0/legacy.html → /en/stable/history.html', $shapes);
        $this->assertContains('clean_url / → /', $shapes);

        /*
         * 🛑 And `clean_url_to_html` crosses as `html_extension`. It is in
         * the subproject's fixture, because the two inverse rules in one
         * project would loop; with neither fixture holding one, the arm that
         * maps it could invert with the suite green (RM-772, B72-3).
         */
        $inverse = RedirectRule::query()->where('project_id', $this->project('acme-cli')->id)->sole();
        $this->assertSame(RedirectKind::HtmlExtension, $inverse->kind);
    }

    /**
     * 🛑 RM-674 (§8.21.1): a redirect switched off on Read the Docs arrives
     * switched off, and the report says so. Every rule arrived switched on,
     * sending readers away from a page the team had brought back.
     */
    public function test_a_redirect_switched_off_there_arrives_switched_off(): void
    {
        $report = $this->import();

        $faq = RedirectRule::query()
            ->where('project_id', $this->project('acme-sdk')->id)
            ->where('from_pattern', '/faq.html')
            ->sole();

        $this->assertFalse($faq->enabled, '🛑 a redirect switched off on Read the Docs was imported switched on');
        $this->assertNotSame([], $this->findingsFor($report, 'redirect #7305'));
    }

    /**
     * 🛑 Read the Docs matches a wildcard-free redirect with and without the
     * trailing slash; §8.11.2's `exact` is matched byte for byte. So one
     * Read the Docs rule has to become two here, or half its traffic 404s.
     */
    public function test_a_wildcard_free_page_redirect_gets_its_trailing_slash_twin(): void
    {
        $this->import();

        $project = $this->project('acme-sdk');

        $patterns = RedirectRule::query()
            ->where('project_id', $project->id)
            ->where('kind', RedirectKind::VersionAgnostic->value)
            ->pluck('from_pattern')
            ->all();

        $this->assertContains('/faq.html', $patterns);
        $this->assertNotContains('/faq.html/', $patterns, 'a .html leaf has no slash form to match');
        $this->assertContains('/install.html', $patterns);

        /*
         * 🛑 And the twin itself, both ways round: every rule above ends in
         * .html, which has no twin, so the twin was never made and the test
         * passed without it (RM-771, B61-3).
         */
        $this->assertContains('/quickstart', $patterns);
        $this->assertContains('/quickstart/', $patterns, 'an extensionless page gets its slash twin');
        $this->assertContains('/changelog/', $patterns);
        $this->assertContains('/changelog', $patterns, 'a page written with its slash gets the bare twin');
    }

    public function test_an_undocumented_redirect_type_is_reported_and_never_guessed(): void
    {
        $report = $this->import();

        $findings = $this->findingsFor($report, 'redirect #7306');

        $this->assertNotSame([], $findings, 'the sphinx_html type must be surfaced');
        $this->assertStringContainsString('sphinx_html', implode(' ', $findings));
    }

    /**
     * 🛑 §8.2.5/§8.2.6: the subproject keeps `/projects/<alias>/`.
     *
     * That URL is the whole reason collections take a prefix convention. The
     * other convention would serve the member at `/<alias>/`, which is a URL
     * nobody migrating from Read the Docs has.
     */
    public function test_a_subproject_keeps_its_projects_alias_url(): void
    {
        $this->import();

        $parent = $this->project('acme-sdk');
        $child = $this->project('acme-cli');

        $collection = Collection::query()->where('parent_project_id', $parent->id)->first();

        $this->assertInstanceOf(Collection::class, $collection);
        $this->assertSame('projects', $collection->prefix_convention);

        $membership = CollectionProject::query()
            ->where('collection_id', $collection->id)
            ->where('project_id', $child->id)
            ->first();

        $this->assertInstanceOf(CollectionProject::class, $membership);
        $this->assertSame('cli', $membership->alias, 'the alias is Read the Docs\' own');

        $mount = DomainMount::query()->whereKey($membership->domain_mount_id)->first();

        $this->assertInstanceOf(DomainMount::class, $mount);
        $this->assertSame('projects/cli', $mount->path_prefix);
    }

    /**
     * 🛑 §8.21.2: the subproject's canonical URL is the one Read the Docs
     * served, under its superproject's host. So it is created with no
     * default subdomain, and its member mount is its canonical one (RM-253).
     * A default subdomain written first would have taken the canonical mode,
     * and every page's `rel=canonical` would point away from the URL its
     * readers know.
     */
    public function test_a_subproject_is_canonical_under_its_superproject(): void
    {
        $this->import();

        $mounts = DomainMount::query()->where('project_id', $this->project('acme-cli')->id)->get();

        $this->assertSame(
            [['projects/cli', 'canonical']],
            $mounts->map(static fn (DomainMount $mount): array => [$mount->path_prefix, $mount->mode])->all(),
            'its member mount, and no default subdomain',
        );
    }

    /**
     * A host the superproject may not have is reported, and the project is
     * not imported, rather than the walk stopping: §8.10.9 keeps a released
     * host from every other organisation for 90 days, and an import whose
     * URLs resolve nowhere is not a migration.
     */
    public function test_a_superproject_whose_host_is_refused_is_reported_and_not_imported(): void
    {
        $previous = Organisation::query()->create(['name' => 'Previous', 'slug' => 'prev-'.bin2hex(random_bytes(4))]);
        $host = 'acme-sdk.'.Origins::normalise((string) config('docup.origins.docs'));

        app(OrganisationContext::class)->for($previous->id);
        $domains = app(Domains::class);
        $domains->release($domains->add($previous->id, $host, 'default_subdomain'));
        app(OrganisationContext::class)->for($this->organisation->id);

        $report = $this->import();

        $this->assertContains('not imported: domain.tombstoned', $this->findingsFor($report, 'acme-sdk'));
        $this->assertNull(Project::query()->where('slug', 'acme-sdk')->first());
    }

    /**
     * 🛑 §8.21.2: "generating redirects for `/projects/<alias>/` subproject
     * paths **where they are not expressible as a domain-mount prefix**".
     *
     * `page` is one of §8.2.6's reserved segments and Read the Docs allows it
     * as a subproject alias, so the capture holds one. The subproject exists
     * either way; what is at stake is whether the inbound links to
     * `/projects/page/` still land. They do, by a generated 301.
     */
    public function test_an_alias_that_cannot_be_mounted_keeps_its_url_by_redirect(): void
    {
        $report = $this->import();

        $parent = $this->project('acme-sdk');
        $child = $this->project('acme-page');

        $collection = Collection::query()->where('parent_project_id', $parent->id)->first();

        $this->assertInstanceOf(Collection::class, $collection);

        $membership = CollectionProject::query()
            ->where('collection_id', $collection->id)
            ->where('project_id', $child->id)
            ->first();

        $this->assertInstanceOf(CollectionProject::class, $membership);
        $this->assertSame('page-docs', $membership->alias, '"page" is reserved, so a derived alias is used');

        $rule = RedirectRule::query()
            ->where('project_id', $parent->id)
            ->where('from_pattern', '/projects/page/:splat')
            ->first();

        $this->assertInstanceOf(RedirectRule::class, $rule);
        $this->assertSame('/projects/page-docs/:splat', $rule->to_target);
        $this->assertSame(301, $rule->status);
        $this->assertSame(RedirectKind::Prefix, $rule->kind);

        $findings = implode(' ', $this->findingsFor($report, 'acme-sdk/projects/page'));

        $this->assertStringContainsString('page-docs', $findings);
        $this->assertStringContainsString('still resolves', $findings);
    }

    /**
     * 🛑 The generated rule has to actually fire, which is the only thing
     * §8.21.2 is asking for. Asserted through `RedirectEngine` against the
     * stored set, so the test fails if the pattern is stored cleanly and
     * matches nothing — the exact failure §8.11.2's trailing-splat rule exists
     * to prevent.
     */
    public function test_the_generated_redirect_matches_the_old_subproject_path(): void
    {
        $this->import();

        $parent = $this->project('acme-sdk');

        $set = (new Redirects)->setFor(
            (string) $parent->id,
            (int) (DB::table('projects')->where('id', $parent->id)->value('routing_epoch') ?? 0),
        );

        $engine = new RedirectEngine;

        $match = $engine->follow($set, '/projects/page/en/latest/guide/', 'en', 'latest');

        $this->assertNotNull($match, 'the rule must match the URL it was generated for');
        $this->assertSame('/projects/page-docs/en/latest/guide/', $match->to);
        $this->assertSame(301, $match->status);

        /*
         * 🛑 And the same path ending `.html` lands on the clean-URL form,
         * because this capture also carries Read the Docs'
         * `html_to_clean_url` redirect — so §8.11.3's chain runs the generated
         * prefix rule and then the imported `clean_url` one. Asserted rather
         * than avoided: the two rules interacting is what a real migration
         * produces, and it is the case a test that only ever creates one rule
         * would never see.
         */
        $chained = $engine->follow($set, '/projects/page/en/latest/index.html', 'en', 'latest');

        $this->assertNotNull($chained);
        $this->assertSame('/projects/page-docs/en/latest/', $chained->to);
        $this->assertSame(2, $chained->hops, 'the prefix rule, then clean_url');
    }

    /** §8.6.12: a translation is a version of the same project, in a group. */
    public function test_a_translation_becomes_a_grouped_version_not_a_sibling_project(): void
    {
        $this->import();

        $this->assertNull(
            Project::query()->where('slug', 'acme-sdk-fr')->first(),
            'a translation must not become a second project (§8.6.12)',
        );

        $french = $this->version('acme-sdk', 'stable', 'fr');
        $english = $this->version('acme-sdk', 'stable', 'en');

        $this->assertNotNull($french->translation_group_id);
        $this->assertSame($english->translation_group_id, $french->translation_group_id);
    }

    /**
     * 🛑 §8.10.4: "proof of domain control MUST precede ... any byte served
     * for a custom hostname". A migration is exactly when that matters: the
     * host is still pointed at Read the Docs while the operator tests here.
     */
    public function test_the_custom_domain_arrives_unverified_and_mounted_nowhere(): void
    {
        $this->import();

        $domain = Domain::query()->where('host', 'docs.acme.example')->first();

        $this->assertInstanceOf(Domain::class, $domain);
        $this->assertSame('pending', $domain->state);
        $this->assertNull($domain->verified_at, 'an imported domain is a claim, not a proof');
        $this->assertNotNull($domain->verification_token, 'and it needs fresh proof');

        $this->assertSame(
            0,
            DomainMount::query()->where('domain_id', $domain->id)->count(),
            'an unproven host serves nothing',
        );
    }

    /**
     * 🛑 The subproject's documentation URL carries the superproject's host,
     * because Read the Docs forbids a custom domain on a subproject. Claiming
     * it twice would leave the operator with two tokens for one hostname.
     */
    public function test_the_shared_host_is_claimed_once_not_once_per_project(): void
    {
        $this->import();

        $this->assertSame(
            1,
            Domain::query()
                ->where('organisation_id', $this->organisation->id)
                ->where('host', 'docs.acme.example')
                ->count(),
        );
    }

    /**
     * 🛑 Read the Docs API v3 publishes no email address for any user, so
     * "maintainers → invitations" cannot be satisfied from the source. The
     * gap is reported per username: an invitation to a guessed address is an
     * access grant sent to a stranger.
     */
    public function test_a_maintainer_without_an_address_is_reported_never_invited(): void
    {
        $report = $this->import();

        $findings = implode(' ', $this->findingsFor($report, 'acme-sdk'));

        $this->assertStringContainsString('rbrennan', $findings);
        $this->assertStringContainsString('--maintainer', $findings, 'and it says how to fix it');
        // RM-273: in the syntax the option parses; `rbrennan=…` is ignored.
        $this->assertStringContainsString('--maintainer=rbrennan:someone@example.com', $findings);
        $this->assertSame(0, Invitation::query()->count());
    }

    /**
     * 🛑 RM-61: an addressed maintainer is invited, and the link reaches the
     * operator. Only the code's hash is stored (§9.1.4), so the import report
     * is the one place the link can be. The importer used to drop it, which
     * issued invitations nobody could ever accept.
     */
    public function test_an_addressed_maintainer_is_invited_and_the_link_is_reported(): void
    {
        $report = $this->importer->import(
            $this->organisation,
            'acme-sdk',
            new RtdArchiveSource(__DIR__.'/../../Fixtures/rtd'),
            new ImportOptions(dryRun: false, maintainerEmails: ['rbrennan' => 'r.brennan@example.test'], invitedBy: $this->administrator()),
        );

        $invited = $report->invitations();

        $this->assertCount(1, $invited);
        $this->assertSame(['acme-sdk', 'rbrennan', 'r.brennan@example.test'], [$invited[0]['project'], $invited[0]['username'], $invited[0]['email']]);
        $this->assertIsString($invited[0]['url'], 'the link is the deliverable');
        $this->assertSame($invited, $report->toArray()['invitations'], 'and --json carries it');

        $code = basename((string) parse_url($invited[0]['url'], PHP_URL_PATH));
        $invitation = app(Invitations::class)->peek($code);

        $this->assertInstanceOf(Invitation::class, $invitation, 'the reported link redeems the invitation that was issued');
        $this->assertSame('r.brennan@example.test', $invitation->email);
        $this->assertSame(Role::ProjectMaintainer, $invitation->role);
        $this->assertSame($this->project('acme-sdk')->id, $invitation->scope_id);
        $this->get($invited[0]['url'])->assertOk();

        // The unaddressed one is still a finding, not a guess.
        $this->assertStringContainsString('acme-docs', implode(' ', $this->findingsFor($report, 'acme-sdk')));
    }

    /**
     * A dry run rolls its invitation back, so it must not print a link that
     * would lead nowhere. It still says who would be invited.
     */
    public function test_a_dry_run_names_the_invitation_and_prints_no_link(): void
    {
        // 🛑 RM-804 (B33-15): and mails nobody about an invitation it rolls back.
        Notification::fake();

        $report = $this->importer->import(
            $this->organisation,
            'acme-sdk',
            new RtdArchiveSource(__DIR__.'/../../Fixtures/rtd'),
            new ImportOptions(dryRun: true, maintainerEmails: ['rbrennan' => 'r.brennan@example.test'], invitedBy: $this->administrator()),
        );

        $this->assertCount(1, $report->invitations());
        $this->assertNull($report->invitations()[0]['url']);
        $this->assertSame(0, Invitation::query()->count());
        Notification::assertNothingSent();
    }

    /** The command prints the link, once, as `docup:users:invite` does. */
    public function test_the_command_prints_the_link(): void
    {
        $administrator = $this->administrator();

        /** @var PendingCommand $command */
        $command = $this->artisan('docup:import:rtd', [
            'slug' => 'acme-sdk',
            '--organisation' => $this->organisation->slug,
            '--capture' => __DIR__.'/../../Fixtures/rtd',
            '--maintainer' => ['rbrennan:r.brennan@example.test'],
            '--invited-by' => $administrator->email,
            '--commit' => true,
        ]);

        $command->expectsOutputToContain('invited rbrennan <r.brennan@example.test> to acme-sdk; send them this link (shown once): ')->run();

        $this->assertSame(1, Invitation::query()->count());

        // The migration guide tells the operator where the link is.
        $guide = (string) file_get_contents(base_path('docs/operator/docs/migrating.md'));

        $this->assertMatchesRegularExpression('/prints each\s+maintainer\S*\s+acceptance link \*\*once\*\*/', $guide);
        $this->assertMatchesRegularExpression('/`--json` carries it under\s+`invitations`/', $guide);
    }

    /** The imported project is reachable, which is what "its URLs resolve" means. */
    public function test_the_imported_project_is_served_somewhere(): void
    {
        $this->import();

        $project = $this->project('acme-sdk');

        $mount = DomainMount::query()
            ->where('project_id', $project->id)
            ->where('mode', 'canonical')
            ->first();

        $this->assertInstanceOf(DomainMount::class, $mount);

        $domain = Domain::query()->whereKey($mount->domain_id)->first();

        $this->assertInstanceOf(Domain::class, $domain);
        $this->assertSame('default_subdomain', $domain->kind);
        /*
         * 🛑 Read from the config, not written as a literal. phpunit.xml
         * declares `docup-docs.test` and the application container exports
         * `docup-docs.localhost`, which wins — the fifth variable in Phase
         * 33's failed-assumption list, found here. A literal would pass
         * locally and fail in CI, or the reverse.
         */
        $apex = Origins::normalise((string) config('docup.origins.docs'));

        $this->assertNotSame('', $apex, 'the installation needs a documentation apex');
        $this->assertSame('acme-sdk.'.$apex, $domain->host);
    }

    // ------------------------------------------------------- the dry run

    /**
     * 🛑 A dry run is a real run that is rolled back, so it meets every
     * refusal the committed run would meet. A dry run that skipped the
     * writes would have to predict §8.6.6, §8.11.2 and §8.12.8 — a second
     * implementation, and the one that disagrees.
     */
    public function test_a_dry_run_reports_everything_and_keeps_nothing(): void
    {
        $report = $this->importer->import(
            $this->organisation,
            'acme-sdk',
            new RtdArchiveSource(__DIR__.'/../../Fixtures/rtd'),
            new ImportOptions(dryRun: true),
        );

        $this->assertTrue($report->dryRun);
        $this->assertNotSame([], $report->projects(), 'it still reports what it would do');
        $this->assertTrue($report->hasFindings(), 'including the decisions the operator owes');

        $this->assertNull(Project::query()->where('slug', 'acme-sdk')->first());
        $this->assertNull(Domain::query()->where('host', 'docs.acme.example')->first());
    }

    public function test_the_default_is_a_dry_run(): void
    {
        $this->assertTrue(
            (new ImportOptions)->dryRun,
            '🛑 forgetting the flag must produce the safe outcome, not the silent one',
        );
    }

    // ------------------------------------------------------------ helpers

    /** An organisation administrator, who may grant a project role (RM-189). */
    private function administrator(): User
    {
        $user = User::query()->create([
            'name' => 'Importer',
            'email' => 'importer-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    /**
     * 🛑 RM-673 (§8.22.1, §8.22.4): nothing is read from Read the Docs inside
     * the import's transaction. Read as it wrote, an import held the
     * organisation's audit chain locked for the minutes its paced requests
     * took, and every other audited change there timed out waiting.
     */
    public function test_every_read_happens_before_the_import_transaction_opens(): void
    {
        $levels = [];
        $archive = new RtdArchiveSource(__DIR__.'/../../Fixtures/rtd');
        $watched = new class($archive, $levels) implements RtdSource
        {
            /** @param  list<int>  $levels */
            public function __construct(private readonly RtdSource $inner, private array &$levels) {}

            public function project(string $slug): RtdProject
            {
                return $this->seen($this->inner->project($slug));
            }

            public function versions(string $slug): array
            {
                return $this->seen($this->inner->versions($slug));
            }

            public function redirects(string $slug): ?array
            {
                return $this->seen($this->inner->redirects($slug));
            }

            public function subprojects(string $slug): array
            {
                return $this->seen($this->inner->subprojects($slug));
            }

            public function translations(string $slug): array
            {
                return $this->seen($this->inner->translations($slug));
            }

            public function describe(): string
            {
                return $this->inner->describe();
            }

            /**
             * @template T
             *
             * @param  T  $answer
             * @return T
             */
            private function seen(mixed $answer): mixed
            {
                $this->levels[] = DB::transactionLevel();

                return $answer;
            }
        };

        $before = DB::transactionLevel();
        $this->importer->import($this->organisation, 'acme-sdk', $watched, new ImportOptions(dryRun: false));

        $this->assertNotSame([], $levels, 'the source was never read, so this proves nothing');
        $this->assertSame([$before], array_values(array_unique($levels)), '🛑 the import read Read the Docs inside its own transaction');
        $this->assertNotNull(Project::query()->where('slug', 'acme-sdk')->first(), 'and the import still happened');
    }

    private function import(): ImportReport
    {
        return $this->importer->import(
            $this->organisation,
            'acme-sdk',
            new RtdArchiveSource(__DIR__.'/../../Fixtures/rtd'),
            new ImportOptions(dryRun: false),
        );
    }

    private function project(string $slug): Project
    {
        $project = Project::query()->where('slug', $slug)->first();

        $this->assertInstanceOf(Project::class, $project, $slug.' was not imported');

        return $project;
    }

    private function version(string $projectSlug, string $slug, string $language = 'en'): ProjectVersion
    {
        $version = ProjectVersion::query()
            ->where('project_id', $this->project($projectSlug)->id)
            ->where('language', $language)
            ->where('slug', $slug)
            ->first();

        $this->assertInstanceOf(ProjectVersion::class, $version, $projectSlug.'@'.$language.'/'.$slug);

        return $version;
    }

    /** @return list<string> */
    private function findingsFor(ImportReport $report, string $subject): array
    {
        $matches = [];

        foreach ($report->findings() as $finding) {
            if (str_contains($finding['subject'], $subject)) {
                $matches[] = $finding['detail'];
            }
        }

        return $matches;
    }
}
