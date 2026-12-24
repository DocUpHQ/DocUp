<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Access\ReaderGate;
use App\Analytics\AnalyticsContract;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\AiCrawlerSettings;
use App\Seo\GeneratedArtifacts;
use App\Seo\GeneratedStore;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 S2-08 and Phase 40's exit criterion: "An anonymous request cannot tell
 * an absent private project or version slug from a denied one by status,
 * headers or cache class — one abuse-corpus case per oracle."
 *
 * Each test sends the two requests an enumerator would send — one for a name
 * that does not exist, one for a name that exists and is private — and
 * asserts that the two responses are **the same response**: status, every
 * header and its value, cache class and body.
 *
 * 🛑 **Compared with each other, never with a literal.** A test asserting
 * "no `X-DocUp-Decision`" passes the day somebody adds `X-DocUp-Something`
 * to one side; a test asserting the two header sets are equal does not.
 * Two values are normalised to presence, because they differ between any two
 * responses by construction rather than by what exists: `Date`, and the
 * per-response `X-Request-Id` (§15.1) that every private response carries.
 *
 * The fixture is degenerate on purpose — versions are "published" by a
 * manifest row with no mounts, as `VersionRoutingTest` does — because every
 * oracle here is decided before a file is looked up. What a member is still
 * given is asserted where a member exists to ask: `PolicySimulatorTest`.
 */
final class ExistenceOracleTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    /** A public project with private versions inside it. */
    private string $publicHost;

    /** A project whose own visibility is `members`. */
    private string $privateHost;

    /** A host under the documentation apex that nothing is mounted on. */
    private string $unknownHost;

    /** The members-only project's key, raw 16 bytes, for the `deny_status` case. */
    private string $privateProjectId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        // The routing snapshot is memoised per epoch; a stale one from another
        // test would answer for the wrong fixture.
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Oracle Co',
            'slug' => 'oracle-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $suffix = bin2hex(random_bytes(3));

        $public = $this->project('open-'.$suffix, AccessLevel::Public);
        $latest = $this->version($public, 'latest', 'en', AccessLevel::Public);
        $public->forceFill(['default_version_id' => $latest->id])->save();

        // A private version that has been published, and so is servable.
        $hidden = $this->version($public, 'v3-old', 'en', AccessLevel::Members);

        // §8.6.6: a rename leaves the old slug behind as a redirect.
        app(VersionOperations::class)->rename($hidden, 'v3-hidden');

        // A private version that has never been published.
        $this->version($public, 'v4-draft', 'en', AccessLevel::Members, published: false);

        // A language the project serves only through a private version.
        $this->version($public, 'v1', 'fr', AccessLevel::Members);

        $private = $this->project('closed-'.$suffix, AccessLevel::Members);
        $privateLatest = $this->version($private, 'latest', 'en', AccessLevel::Members);
        $private->forceFill(['default_version_id' => $privateLatest->id])->save();

        $this->publicHost = $this->mount($public);
        $this->privateHost = $this->mount($private);
        $this->privateProjectId = $private->id;
        $this->unknownHost = 'nobody-'.$suffix.'.'.$this->docsApex();

        $this->context->forget();

        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------ the host oracle

    /**
     * 🛑 An unknown host and a private project's host answer alike, on every
     * path shape the resolver treats differently.
     *
     * Answered by their reasons, the unknown host would say
     * `host.no_mounts:host.not_found` with `public, max-age=15`, the private
     * host `access.project_visibility`, `deny:project_visibility` and
     * `private, no-store`, and a reserved path `path.reserved` on a host that
     * exists. Customer names and codenames are hostnames.
     */
    public function test_an_unknown_host_and_a_private_projects_host_answer_alike(): void
    {
        foreach (['/en/latest/', '/en/latest/guide.html', '/_/nothing-routes-here', '/xx/'] as $path) {
            $this->assertIndistinguishable(
                $this->read($this->unknownHost, $path),
                $this->read($this->privateHost, $path),
                AbuseCorpus::expect('authz-012'),
                "the host oracle at [{$path}]",
            );
        }
    }

    /**
     * 🛑 RM-402: every 404 offers a way to sign in, and the offer is no
     * oracle. A reader with access who followed a link to a private project
     * used to see "not found" and nothing else; the page now links to
     * `/_/auth/start`, on an unknown host too, with no path in the link, so
     * the answers stay the same bytes, for two different missing paths as
     * much as for one.
     */
    public function test_the_sign_in_link_on_a_404_is_the_same_for_an_unknown_host_and_a_private_one(): void
    {
        $absent = $this->read($this->unknownHost, '/en/latest/guide.html');
        $denied = $this->read($this->privateHost, '/en/v2/other.html');

        $this->assertIndistinguishable($absent, $denied, AbuseCorpus::expect('authz-033'), 'the 404 sign-in link');
        $this->assertStringContainsString('<a href="/_/auth/start" rel="nofollow">Sign in</a>', (string) $absent->getContent());
    }

    /**
     * 🛑 The empty path does not name a private project's default version.
     *
     * §8.9.7's redirect was emitted straight from the route, before §12.3 was
     * asked: `GET /` on a private host answered `302 Location: /en/latest/`,
     * which is the project's existence and its default version's slug at once.
     */
    public function test_the_empty_path_of_a_private_project_answers_as_an_unknown_host(): void
    {
        $this->assertIndistinguishable(
            $this->read($this->unknownHost, '/'),
            $this->read($this->privateHost, '/'),
            AbuseCorpus::expect('authz-013'),
            'the default-version redirect',
        );
    }

    /**
     * 🛑 §8.6.10's version-agnostic link is a redirect too, and it is
     * authorised before it is emitted for the same reason.
     */
    public function test_a_page_link_on_a_private_project_answers_as_an_unknown_host(): void
    {
        $this->assertIndistinguishable(
            $this->read($this->unknownHost, '/page/guide.html'),
            $this->read($this->privateHost, '/page/guide.html'),
            AbuseCorpus::expect('authz-019'),
            'the version-agnostic page redirect',
        );
    }

    // --------------------------------------------------- the version oracles

    /**
     * 🛑 Inside a public project, an unknown version slug and a private one
     * answer alike.
     *
     * The route is resolved before the gate, and the unknown slug's 404 passed
     * no mount to the refusal, so it took the public absence class while the
     * private slug was refused with `deny:version_visibility`. The finding's
     * own example is an unreleased `/en/v3-acquisition/`.
     */
    public function test_an_unknown_version_and_a_private_one_answer_alike_in_a_public_project(): void
    {
        foreach (['/en/v99/' => '/en/v3-hidden/', '/en/v99/guide.html' => '/en/v3-hidden/guide.html'] as $absent => $denied) {
            $this->assertIndistinguishable(
                $this->read($this->publicHost, $absent),
                $this->read($this->publicHost, $denied),
                AbuseCorpus::expect('authz-014'),
                "the version oracle at [{$denied}]",
            );
        }
    }

    /** 🛑 And inside a private project, where every real slug is refused. */
    public function test_an_unknown_version_and_a_real_one_answer_alike_in_a_private_project(): void
    {
        $this->assertIndistinguishable(
            $this->read($this->privateHost, '/en/v99/'),
            $this->read($this->privateHost, '/en/latest/'),
            AbuseCorpus::expect('authz-015'),
            'the version oracle inside a private project',
        );
    }

    /**
     * 🛑 The slash form does not confirm a private slug.
     *
     * `/en/v3-hidden` without its slash was answered `302 /en/v3-hidden/` by
     * §8.9.7 before anyone was authorised; `/en/v99` was a 404.
     */
    public function test_the_slash_form_of_a_private_version_answers_as_an_unknown_one(): void
    {
        $this->assertIndistinguishable(
            $this->read($this->publicHost, '/en/v99'),
            $this->read($this->publicHost, '/en/v3-hidden'),
            AbuseCorpus::expect('authz-016'),
            'the slash-form redirect',
        );
    }

    /**
     * 🛑 A private version's former slug does not name its current one.
     *
     * §8.6.6's redirect carried the new slug in `Location`, so a guessed old
     * name disclosed the new one.
     */
    public function test_a_private_versions_former_slug_answers_as_an_unknown_one(): void
    {
        $this->assertIndistinguishable(
            $this->read($this->publicHost, '/en/v99/'),
            $this->read($this->publicHost, '/en/v3-old/'),
            AbuseCorpus::expect('authz-017'),
            'the renamed-slug redirect',
        );
    }

    /**
     * 🛑 A language served only by a private version answers as a language
     * the project does not have.
     *
     * The unknown language used to get §8.6.13's banner — with the project's
     * language roots in it, private ones included — and the private one a
     * refusal. The banner is gone from this case; the one §8.6.13 asks for, a
     * page missing from a language that exists, is given after the gate.
     */
    public function test_a_language_served_only_by_a_private_version_answers_as_an_unknown_one(): void
    {
        /*
         * 🛑 The control is `fr-ca`, a language the project does not publish
         * that names the same page catalogue as `fr`. The concealed 404 is
         * in the language the PATH names (§9.5.3,
         * ReaderPages::languageOfPath): a pure function of the request, so
         * it can say nothing about what exists. `/de/` against `/fr/` would
         * therefore differ by design — English against French — and prove
         * nothing either way; comparing like with like is what keeps this a
         * test of existence.
         */
        $this->assertIndistinguishable(
            $this->read($this->publicHost, '/fr-ca/v1/'),
            $this->read($this->publicHost, '/fr/v1/'),
            AbuseCorpus::expect('authz-018'),
            'the language oracle',
        );

        // And an unknown language with no catalogue of its own is the English page.
        $unknown = $this->read($this->publicHost, '/de/v1/');
        $unknown->assertStatus(404);
        $this->assertStringContainsString('<html lang="en">', (string) $unknown->baseResponse->getContent());
    }

    /**
     * 🛑 An unpublished private version answers as an unknown one.
     *
     * Both are 404, and a resolver header would tell them apart:
     * `version.not_servable:version.not_published` against
     * `version.no_match:version.not_found`.
     */
    public function test_an_unpublished_version_answers_as_an_unknown_one(): void
    {
        $this->assertIndistinguishable(
            $this->read($this->publicHost, '/en/v99/'),
            $this->read($this->publicHost, '/en/v4-draft/'),
            AbuseCorpus::expect('authz-020'),
            'the unpublished-version oracle',
        );
    }

    // ---------------------------------------------------------- the controls

    /**
     * The fix conceals; it does not refuse what is public. A public project's
     * default version is still reached by redirect, still uncached because
     * the pointer moves, and an anonymous reader is never shown a decision
     * header on a redirect it was not refused.
     */
    public function test_a_public_version_is_still_redirected_to(): void
    {
        $root = $this->read($this->publicHost, '/');

        $root->assertStatus(302);
        $root->assertHeader('Location', '/en/latest/');
        $root->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'version.default_redirect');

        $slash = $this->read($this->publicHost, '/en/latest');

        $slash->assertStatus(302);
        $slash->assertHeader('Location', '/en/latest/');
    }

    /**
     * 🛑 The reason is not lost: the server log has it, under the request id
     * the concealed response carries.
     *
     * The brief for S2-08 was "keep the reasons in the server log … instead of
     * response headers", and this is the assertion that they are kept. The
     * access reason is matched by prefix only: which conjunct refuses a
     * project with no policy is §8.12.6's decision (C-18), not this test's.
     */
    public function test_the_concealed_reason_reaches_the_server_log(): void
    {
        $log = Log::spy();

        $this->read($this->publicHost, '/en/v99/');
        $this->read($this->publicHost, '/en/v3-hidden/');

        $log->shouldHaveReceived('debug')->with('docup.serving.concealed', [
            'host' => $this->publicHost,
            'path' => '/en/v99/',
            'reason' => 'version.no_match:version.not_found',
        ])->once();

        $log->shouldHaveReceived('debug')->withArgs(
            static fn (string $message, array $context = []): bool => $message === 'docup.serving.concealed'
                && ($context['path'] ?? null) === '/en/v3-hidden/'
                && is_string($context['reason'] ?? null)
                && str_starts_with($context['reason'], 'access.'),
        )->once();
    }

    // ------------------------------------------- the addons endpoint (RM-240)

    /**
     * 🛑 RM-240: `/_/addons` names the same hosts, and answers alike too.
     *
     * The payload endpoint refused a private project's host `addons.denied`
     * and an unknown one `addons.not_found`, so its notice header alone
     * enumerated private projects. It is held to
     * {@see self::assertIndistinguishable()}, the document path's comparison.
     */
    public function test_the_addons_endpoint_answers_an_unknown_host_and_a_private_one_alike(): void
    {
        foreach (['/', '/en/latest/', '/en/latest/guide.html', '/en/v99/'] as $path) {
            $this->assertIndistinguishable(
                $this->addons($this->unknownHost, $path),
                $this->addons($this->privateHost, $path),
                AbuseCorpus::expect('authz-021'),
                "the addons host oracle at [{$path}]",
            );
        }
    }

    /**
     * 🛑 And a private version's slug gets the payload an unknown slug gets.
     *
     * An unknown slug resolved to nothing, so a reader who may see the
     * project was given its payload; a private slug resolved, was refused and
     * answered 404 `addons.denied`. 404 against 200 listed a public project's
     * unreleased versions. An unpublished one never resolved, and is asked so
     * that it cannot start answering differently.
     */
    public function test_the_addons_endpoint_gives_a_private_version_the_unknown_slugs_payload(): void
    {
        foreach ([
            '/en/v99/' => '/en/v3-hidden/',
            '/en/v99/guide.html' => '/en/v3-hidden/guide.html',
            '/en/v98/' => '/en/v4-draft/',
        ] as $absent => $denied) {
            $this->assertIndistinguishable(
                $this->addons($this->publicHost, $absent),
                $this->addons($this->publicHost, $denied),
                AbuseCorpus::expect('authz-022'),
                "the addons version oracle at [{$denied}]",
            );
        }
    }

    /**
     * 🛑 A language only a private version serves is a language the project
     * does not have, and the payload announces neither.
     *
     * The payload answered an unpublished language with
     * `translation.language_absent`, listing every servable version's
     * language — `fr` included, which only members may read — while the
     * private language itself was refused. S2-08 took that banner off the
     * document path; RM-240 takes it off the payload.
     */
    public function test_the_addons_endpoint_gives_a_private_language_the_unknown_languages_payload(): void
    {
        $absent = $this->addons($this->publicHost, '/de/v1/');

        $this->assertIndistinguishable(
            $absent,
            $this->addons($this->publicHost, '/fr/v1/'),
            AbuseCorpus::expect('authz-025'),
            'the addons language oracle',
        );

        // Re-encoded unescaped: the response escapes `/`, and a search for a
        // path in it would pass whatever it held.
        $body = (string) json_encode($absent->json(), JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString('language_absent', $body, 'the payload announced a missing language');
        $this->assertStringNotContainsString('/fr/', $body, '🛑 the payload named the members-only language');
    }

    /**
     * 🛑 `deny_status = 403` is for a reader who has signed in (§8.12.23).
     *
     * Both addons refusals read `deny_status` off the project whoever asked,
     * so a project set to 403 answered an anonymous caller 403 — the name
     * exists. The document path is held to the same answer here, because its
     * 404 comes from the decision and nothing else asserted that it does.
     */
    public function test_a_project_set_to_403_answers_an_anonymous_caller_as_an_unknown_host(): void
    {
        DB::table('projects')->where('id', $this->privateProjectId)->update(['deny_status' => '403']);
        Cache::flush();

        foreach (['/', '/en/latest/'] as $path) {
            $this->assertIndistinguishable(
                $this->addons($this->unknownHost, $path),
                $this->addons($this->privateHost, $path),
                AbuseCorpus::expect('authz-023'),
                "the addons deny-status oracle at [{$path}]",
            );

            $this->assertIndistinguishable(
                $this->read($this->unknownHost, $path),
                $this->read($this->privateHost, $path),
                '404',
                "the document deny-status oracle at [{$path}]",
            );
        }
    }

    /**
     * 🛑 A private project with nothing published is a name too.
     *
     * With no default version there was nothing to decide against, and the
     * payload was served to anybody: a 200 where an unknown host gets a 404,
     * whatever the body said. The document path conceals the same host
     * (`version.no_default`), and is held to it here.
     */
    public function test_a_private_project_with_nothing_published_answers_as_an_unknown_host(): void
    {
        $this->context->for($this->organisation->id);
        $host = $this->mount($this->project('empty-'.bin2hex(random_bytes(3)), AccessLevel::Members));
        $this->context->forget();
        Cache::flush();

        foreach (['/', '/en/latest/'] as $path) {
            $this->assertIndistinguishable(
                $this->addons($this->unknownHost, $path),
                $this->addons($host, $path),
                AbuseCorpus::expect('authz-024'),
                "the addons empty-project oracle at [{$path}]",
            );

            $this->assertIndistinguishable(
                $this->read($this->unknownHost, $path),
                $this->read($host, $path),
                '404',
                "the document empty-project oracle at [{$path}]",
            );
        }
    }

    /**
     * 🛑 `/_/composition` is a third door onto the same names (RM-260).
     *
     * RM-254 gave the endpoint the default version's own refusal, decided by
     * the reader gate, but answered it as a refusal whatever the version's
     * existence: an empty 404 naming `access.version_visibility`, where an
     * unknown host gets the endpoint's JSON `not_found`. That difference named
     * every private project slug under the documentation apex. A project set
     * to 403 is held to it too, because an anonymous caller is given 404
     * there by the gate, and the concealment must not depend on which.
     */
    public function test_the_composition_endpoint_answers_an_unknown_host_and_a_private_one_alike(): void
    {
        $this->assertIndistinguishable(
            $this->read($this->unknownHost, '/_/composition'),
            $this->read($this->privateHost, '/_/composition'),
            AbuseCorpus::expect('authz-028'),
            'the composition oracle',
        );

        DB::table('projects')->where('id', $this->privateProjectId)->update(['deny_status' => '403']);
        Cache::flush();

        $this->assertIndistinguishable(
            $this->read($this->unknownHost, '/_/composition'),
            $this->read($this->privateHost, '/_/composition'),
            AbuseCorpus::expect('authz-028'),
            'the composition deny-status oracle',
        );
    }

    /**
     * The fix conceals; it does not refuse what is public. A public version
     * still gets its payload with the decision it was given, and a public
     * project with nothing published still gets the branded-404 payload.
     */
    public function test_a_public_version_still_gets_its_addons_payload(): void
    {
        $payload = $this->addons($this->publicHost, '/en/latest/');

        $payload->assertOk();
        $this->assertNotNull($payload->headers->get(ReaderGate::DECISION_HEADER), 'an allowed payload names its decision');

        $this->context->for($this->organisation->id);
        $host = $this->mount($this->project('bare-'.bin2hex(random_bytes(3)), AccessLevel::Public));
        $this->context->forget();
        Cache::flush();

        $this->addons($host, '/')->assertOk();
    }

    /**
     * 🛑 The generated files at a host's root (RM-390).
     *
     * `/llms.txt` answered a private project with a 200 headed by its name,
     * and the other three with a 200 that said a project was there.
     */
    public function test_the_generated_files_answer_an_unknown_host_and_a_private_one_alike(): void
    {
        $this->context->spanAllOrganisations();
        app(GeneratedArtifacts::class)->regenerate(Project::query()->findOrFail($this->privateProjectId));
        Cache::flush();

        foreach (GeneratedStore::FILES as $file) {
            $this->assertIndistinguishable(
                $this->read($this->unknownHost, '/'.$file),
                $this->read($this->privateHost, '/'.$file),
                AbuseCorpus::expect('reader-023'),
                "the /{$file} oracle",
            );
        }
    }

    /**
     * 🛑 The TDMRep file (§8.24.17, RM-401). A private project that refuses AI
     * training answered 200 with its mount's address in it.
     */
    public function test_the_text_mining_file_answers_an_unknown_host_and_a_private_one_alike(): void
    {
        $this->context->spanAllOrganisations();
        app(AiCrawlerSettings::class)->set(Project::query()->findOrFail($this->privateProjectId), ['training' => 'refuse'], null);
        Cache::flush();

        $this->assertIndistinguishable(
            $this->read($this->unknownHost, '/.well-known/tdmrep.json'),
            $this->read($this->privateHost, '/.well-known/tdmrep.json'),
            AbuseCorpus::expect('authz-035'),
            'the TDMRep oracle',
        );
    }

    /**
     * 🛑 And the other surfaces under `/_/`, which gave a private project's
     * host a reason and an unknown host none (RM-390). A version that exists
     * and one that does not are both asked for, because the first must not be
     * told from the second either.
     */
    #[DataProvider('surfacesUnderTheReservedNamespace')]
    public function test_the_reserved_namespace_answers_an_unknown_host_and_a_private_one_alike(string $path): void
    {
        $this->assertIndistinguishable(
            $this->read($this->unknownHost, $path),
            $this->read($this->privateHost, $path),
            AbuseCorpus::expect('authz-031'),
            "the [{$path}] oracle",
        );
    }

    /** @return iterable<string, array{string}> */
    public static function surfacesUnderTheReservedNamespace(): iterable
    {
        yield 'a cross-reference' => ['/_/x/guide'];
        yield 'the cross-reference map' => ['/_/x/guide/_xref.json'];
        yield 'an inventory' => ['/_/x/guide/objects.inv'];
        yield 'a provenance document' => ['/_/provenance/01a29b35-3e69-7e0c-a58c-fc2f5c030d41'];
        yield 'a download of a version that exists' => ['/_/downloads/en/latest/pdf'];
        yield 'a download of a version that does not' => ['/_/downloads/en/v99/pdf'];
        yield 'a download in a format there is no such thing as' => ['/_/downloads/en/latest/mobi'];
    }

    /**
     * 🛑 Search answers everybody with a list (§8.16.10), so an address that
     * serves nothing has to as well (RM-390). It answered 404, and a private
     * project's empty 200 beside it was the disclosure.
     */
    public function test_search_answers_an_unknown_host_and_a_private_one_alike(): void
    {
        foreach (['/_/search?q=falcon', '/_/search?q=falcon&path=%2Fen%2Flatest%2F', '/_/search'] as $path) {
            $this->assertIndistinguishable(
                $this->read($this->unknownHost, $path),
                $this->read($this->privateHost, $path),
                AbuseCorpus::expect('authz-032'),
                "the [{$path}] oracle",
            );
        }

        $this->assertSame(
            400,
            $this->read($this->unknownHost, '/_/search?path=..%2Fen')->getStatusCode(),
            'a path that is not one is refused before the host is looked at',
        );
    }

    /**
     * 🛑 A path that is not one is refused before the host is looked at, on
     * the addons and analytics endpoints as on search. Judged after, the
     * unknown host answered 404 or 204 and a private project's host 400
     * (RM-807, B21-0).
     */
    public function test_a_malformed_path_answers_an_unknown_host_and_a_private_one_alike(): void
    {
        foreach (['//x', str_repeat('a', 2049)] as $path) {
            $absent = $this->addons($this->unknownHost, $path);
            $denied = $this->addons($this->privateHost, $path);

            $this->assertSame(400, $absent->getStatusCode(), 'the addons [malformed] control');
            $this->assertSame($absent->getStatusCode(), $denied->getStatusCode(), 'the addons [malformed] oracle');
            $this->assertSame($absent->headers->get('X-DocUp-Notice'), $denied->headers->get('X-DocUp-Notice'));
        }

        foreach ([null, '//x', '/'.str_repeat('a', 2049)] as $path) {
            $absent = $this->beacon($this->unknownHost, $path);
            $denied = $this->beacon($this->privateHost, $path);

            $this->assertSame(400, $absent->getStatusCode(), 'the beacon [malformed] control');
            $this->assertSame($absent->getStatusCode(), $denied->getStatusCode(), 'the beacon [malformed] oracle');
        }
    }

    // --------------------------------------------------------------- helpers

    /**
     * An anonymous page-view beacon from the document's own origin (§8.17.1).
     *
     * @return TestResponse<Response>
     */
    private function beacon(string $host, ?string $path): TestResponse
    {
        $this->context->forget();
        $body = [AnalyticsContract::EVENT => AnalyticsContract::EVENT_VIEW, ...($path === null ? [] : [AnalyticsContract::PATH_PARAMETER => $path])];
        $request = Request::create('http://'.$host.AnalyticsContract::PATH, 'POST', $body);
        $request->headers->set(AnalyticsContract::FETCH_SITE, AnalyticsContract::FETCH_SITE_OWN_ORIGIN);

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * The whole comparison, in one place so no test can do half of it.
     *
     * @param  TestResponse<Response>  $absent  the response for a name that does not exist
     * @param  TestResponse<Response>  $denied  the response for a name that exists and is private
     * @param  string  $expected  the abuse-corpus case's expected status
     */
    private function assertIndistinguishable(
        TestResponse $absent,
        TestResponse $denied,
        string $expected,
        string $oracle,
    ): void {
        /*
         * Neither half may pass vacuously: two identical 200s, or two
         * identical redirects, would satisfy the comparison and prove nothing.
         */
        foreach (['absent' => $absent, 'denied' => $denied] as $which => $response) {
            $this->assertSame((int) $expected, $response->getStatusCode(), "{$oracle}: the {$which} request");
            $this->assertNull($response->headers->get('Location'), "{$oracle}: the {$which} request named a target");
            $this->assertStringContainsString(
                'no-store',
                (string) $response->headers->get('Cache-Control'),
                "🛑 {$oracle}: the {$which} request was not private (§9.3.2)",
            );
        }

        $this->assertSame(
            self::headerSet($absent),
            self::headerSet($denied),
            "🛑 {$oracle}: the header sets differ, and the difference is the disclosure",
        );

        /*
         * Spelled out as well as compared in the set, so that a failure names
         * the axis an edge keys on rather than a wall of headers.
         */
        foreach (['Cache-Control', 'CDN-Cache-Control', 'Vary', 'Cache-Tag'] as $axis) {
            $this->assertSame(
                $absent->headers->get($axis),
                $denied->headers->get($axis),
                "🛑 {$oracle}: the cache class differs on {$axis}",
            );
        }

        $this->assertSame(
            $absent->baseResponse->getContent(),
            $denied->baseResponse->getContent(),
            "🛑 {$oracle}: the bodies differ",
        );

        $this->assertNull(
            $denied->headers->get(ReaderGate::DECISION_HEADER),
            "{$oracle}: a refusal named its reason",
        );
    }

    /**
     * Every header, lower-cased and sorted, with the two per-response values
     * reduced to their presence.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, list<string|null>>
     */
    private static function headerSet(TestResponse $response): array
    {
        $headers = $response->baseResponse->headers->all();

        foreach (['date', strtolower(AssignRequestId::HEADER)] as $volatile) {
            if (array_key_exists($volatile, $headers)) {
                $headers[$volatile] = ['(present)'];
            }
        }

        ksort($headers);

        return $headers;
    }

    /**
     * An anonymous GET, built so the path arrives exactly as written.
     *
     * `$this->get()` trims trailing slashes, and `/en/v99` and `/en/v99/` are
     * different requests here (§8.9.7). The organisation context is cleared
     * first because the serving path declares none.
     *
     * @return TestResponse<Response>
     */
    private function read(string $host, string $path): TestResponse
    {
        $this->context->forget();

        return TestResponse::fromBaseResponse(
            $this->app->handle(Request::create('http://'.$host.$path, 'GET')),
        );
    }

    /**
     * An anonymous request for the payload of a document path (§8.15.2).
     *
     * @return TestResponse<Response>
     */
    private function addons(string $host, string $path): TestResponse
    {
        return $this->read($host, '/_/addons?path='.rawurlencode($path));
    }

    private function project(string $slug, AccessLevel $visibility): Project
    {
        return Project::query()->create([
            'slug' => $slug,
            'name' => ucfirst($slug),
            'visibility' => $visibility->value,
        ]);
    }

    /**
     * A version, published by a manifest row with no mounts when asked.
     *
     * A pointer is all `SnapshotVersion::isServable()` reads, and nothing
     * here gets as far as a file.
     */
    private function version(
        Project $project,
        string $slug,
        string $language,
        AccessLevel $visibility,
        bool $published = true,
    ): ProjectVersion {
        $version = new ProjectVersion;

        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'language' => $language,
            'kind' => 'release',
            'active' => true,
            'listed' => true,
            'published' => $published,
            'visibility' => $visibility->value,
        ])->save();

        if (! $published) {
            return $version;
        }

        $manifestId = Uuid::v7();

        DB::table('project_version_manifests')->insert([
            'id' => $manifestId,
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'revision' => 1,
            'mounts_json' => '[]',
            'created_at' => now(),
        ]);

        $version->forceFill(['published_manifest_id' => $manifestId])->save();

        return $version;
    }

    /**
     * The project's default subdomain, mounted at the root (§8.10.2).
     *
     * Raw inserts, as `DocumentServingTest` explains: the rows are the
     * fixture, and the domain-management surface is not what is under test.
     */
    private function mount(Project $project): string
    {
        $host = $project->slug.'.'.$this->docsApex();
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $host;
    }

    /** The configured documentation apex — see `DocumentServingTest::docsApex()` for why it is read. */
    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
