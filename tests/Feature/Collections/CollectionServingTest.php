<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Collections;

use App\Access\ReaderPolicies;
use App\Addons\BannerKind;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Collections\CollectionIndex;
use App\Collections\CollectionRefused;
use App\Collections\CollectionRejection;
use App\Collections\Collections;
use App\Collections\MountExposure;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Http\Controllers\Serving\DocumentController;
use App\Models\Build;
use App\Models\Collection;
use App\Models\CollectionProject;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Versions\SlugReservations;
use App\Versions\TranslationGroup;
use App\Versions\VersionOperations;
use App\Versions\VersionRefused;
use App\Versions\VersionRejection;
use App\Versions\VersionSlug;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 Phase 16's four exit criteria, through the real route table.
 *
 * > "A parent project plus two collection members plus a `/ja/` translation
 * > serve under one domain with one flyout and correct `hreflang`. A
 * > collection alias colliding with a version slug, a language code or `/_/`
 * > is rejected. 🛑 A missing page under `/ja/` returns 404 **plus a
 * > notification banner**, never a silent fallback to `/en/`. A private
 * > member of a public collection is absent from the collection index,
 * > indistinguishably from not existing."
 *
 * Real requests rather than service calls, because the claim is about what a
 * reader receives: a collection is §8.2.5's *presentation* construct, so the
 * only honest proof that it works is that four URLs on one hostname answer.
 */
final class CollectionServingTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Collections $collections;

    private Components $components;

    private Mounts $mounts;

    private Project $parent;

    private ProjectVersion $english;

    private ProjectVersion $japanese;

    private Collection $collection;

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-p16-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Collected Co',
            'slug' => 'collected-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->collections = new Collections;
        $this->components = new Components;
        $this->mounts = new Mounts;

        $slug = 'platform-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->parent = $this->project($slug, AccessLevel::Public);
        $this->giveADefaultSubdomain($this->parent, $this->host);

        // 🛑 Two versions of ONE project sharing a slug across languages, as
        // §10.4's `UNIQUE (project_id, language, slug)` is designed to allow
        // and §8.6.12 requires: a translation is a version, not a sibling
        // project.
        $this->english = $this->version($this->parent, 'v1', 'en');
        $this->japanese = $this->version($this->parent, 'v1', 'ja');

        (new TranslationGroup)->group([$this->english, $this->japanese]);

        $this->parent->forceFill(['default_version_id' => $this->english->id])->save();

        $this->collection = $this->collections->create(
            organisationId: $this->organisation->id,
            slug: 'platform-docs',
            name: 'Platform documentation',
            parent: $this->parent,
        );
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------- exit criterion 1

    /**
     * 🛑 "A parent project plus two collection members plus a `/ja/`
     * translation serve under one domain with one flyout and correct
     * `hreflang`."
     */
    public function test_a_parent_two_members_and_a_translation_serve_under_one_domain(): void
    {
        [$api, $sdk] = $this->twoMembers();

        $this->publishEverything();

        /*
         * One domain, four documents, and four different files. Documents
         * are handed to the edge with an empty body, so the file each URL
         * names is the X-Accel-Redirect it carries; a 200 alone passed with
         * every URL serving the same file (RM-766, B55-4).
         */
        $files = [];

        foreach (['/en/v1/', '/ja/v1/', '/projects/api/en/v1/', '/projects/sdk/en/v1/'] as $path) {
            $response = $this->getExactly("http://{$this->host}{$path}");
            $response->assertOk();
            $files[$path] = (string) $response->headers->get('X-Accel-Redirect');
            $this->assertNotSame('', $files[$path], $path.' handed nothing to the edge');
        }

        $this->assertCount(4, array_unique($files), 'two URLs served the same file: '.json_encode($files));

        /*
         * 🛑 §8.21.2's URL shape, literally. A Read the Docs subproject lives
         * at `/projects/<alias>/` and the importer's promise is that those
         * URLs keep resolving — which is a claim about these two paths and
         * nothing else.
         */
        $this->assertSame(
            'projects/api',
            DomainMount::query()->where('project_id', $api->id)->value('path_prefix'),
        );
        $this->assertSame(
            'projects/sdk',
            DomainMount::query()->where('project_id', $sdk->id)->value('path_prefix'),
        );
    }

    /**
     * 🛑 "one flyout": the same collection from every URL in it, through the
     * real `/_/addons` payload (RM-495).
     *
     * This is the difference from Read the Docs that §8.2.5 is for. There, a
     * subproject is a project and its flyout is its own, so a reader three
     * clicks into it has no way back. Here the member's flyout names the
     * collection, the parent and the sibling. The test called a flyout class
     * the payload never used, so the criterion passed while readers saw no
     * collection at all.
     */
    public function test_every_url_in_the_collection_yields_the_same_flyout(): void
    {
        $this->twoMembers();
        $this->publishEverything();

        $current = [];

        foreach (['/en/v1/' => '', '/projects/api/en/v1/' => 'api', '/ja/v1/' => ''] as $path => $here) {
            $collection = $this->addons($path)['flyout']['collection'] ?? null;

            $this->assertIsArray($collection, $path.' carries no collection');
            $this->assertSame('platform-docs', $collection['slug']);
            $this->assertSame('Platform documentation', $collection['name']);
            $this->assertSame(
                ['', 'api', 'sdk'],
                array_column($collection['members'], 'alias'),
                'the parent and both members, in presentation order',
            );
            $this->assertSame([true, false, false], array_column($collection['members'], 'parent'));
            $this->assertSame(
                ['https://'.$this->host.'/', 'https://'.$this->host.'/projects/api/', 'https://'.$this->host.'/projects/sdk/'],
                array_column($collection['members'], 'href'),
            );

            $current[$path] = array_values(array_filter(
                $collection['members'],
                static fn (array $member): bool => $member['current'] === true,
            ));
            $this->assertCount(1, $current[$path], $path.' marks one member as the one being read');
            $this->assertSame($here, $current[$path][0]['alias'], $path);
        }
    }

    /**
     * 🛑 A member whose reader policy refuses an anonymous reader is absent,
     * although its project and mount are public. The stored columns alone
     * listed it (RM-495), and §8.2.7 requires the absence to look like
     * non-existence, so nothing about it is in the payload.
     *
     * The refusing state is written as rows. Through ReaderPolicies it is
     * refused, because it would put a second privacy level on the shared
     * hostname (§8.10.20); the read side has to hold for rows stored before
     * that refusal, as the index tests below say.
     */
    public function test_a_member_whose_policy_refuses_anonymous_readers_is_absent_from_the_flyout(): void
    {
        [, $sdk] = $this->twoMembers();
        $this->publishEverything();

        /*
         * A policy with no rules: default deny, so no anonymous reader is let
         * in. ReaderPolicies::createFor() refuses it on this hostname.
         */
        try {
            app(ReaderPolicies::class)->createFor($sdk);
            $this->fail('🛑 §8.10.20: a refusing policy put a second privacy level on the shared hostname');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::SharedOriginExposureMismatch, $refused->rejection);
        }

        DB::table('reader_policies')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $sdk->organisation_id,
            'project_id' => $sdk->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Invalidation::bumpAuthz(projectId: (string) $sdk->id, cause: 'test', organisationId: (string) $sdk->organisation_id);
        Cache::flush();

        $members = $this->addons('/en/v1/')['flyout']['collection']['members'] ?? null;

        $this->assertIsArray($members);
        $this->assertSame(['', 'api'], array_column($members, 'alias'));
        $this->assertStringNotContainsString($sdk->name, (string) json_encode($members));
    }

    /**
     * 🛑 The link opens the member's default version, so that version is
     * what is decided. A public project whose default version is private
     * would send every reader to a refusal.
     */
    public function test_a_member_whose_default_version_is_private_is_absent_from_the_flyout(): void
    {
        [$api] = $this->twoMembers();
        $this->publishEverything();

        ProjectVersion::query()->whereKey($api->default_version_id)->update(['visibility' => AccessLevel::Members->value]);
        Cache::flush();

        $members = $this->addons('/en/v1/')['flyout']['collection']['members'] ?? null;

        $this->assertIsArray($members);
        $this->assertSame(['', 'sdk'], array_column($members, 'alias'));
    }

    /** A project in no collection carries none: the key is there, and empty. */
    public function test_a_project_in_no_collection_carries_no_collection(): void
    {
        $this->publishEverything();
        Collection::query()->whereKey($this->collection->id)->update(['parent_project_id' => null]);
        Cache::flush();

        $payload = $this->addons('/en/v1/');

        $this->assertArrayHasKey('collection', $payload['flyout']);
        $this->assertNull($payload['flyout']['collection']);
    }

    /**
     * 🛑 "correct `hreflang`" — §8.11.6, across versions, mounts and domains.
     */
    public function test_hreflang_annotates_the_translation_on_the_canonical_mount(): void
    {
        $this->publishEverything();

        $link = $this->getExactly("http://{$this->host}/ja/v1/")->headers->get('Link');

        $this->assertIsString($link);

        // Self-referential, both directions, absolute, on the canonical host.
        $this->assertStringContainsString(
            '<https://'.$this->host.'/en/v1/>; rel="alternate"; hreflang="en"',
            $link,
        );
        $this->assertStringContainsString(
            '<https://'.$this->host.'/ja/v1/>; rel="alternate"; hreflang="ja"',
            $link,
        );

        // `x-default` follows §8.6.14's stored default-version pointer.
        $this->assertStringContainsString(
            '<https://'.$this->host.'/en/v1/>; rel="alternate"; hreflang="x-default"',
            $link,
        );
    }

    /**
     * 🛑 And a page that exists in only one language is **not** annotated as
     * if it existed in the other.
     *
     * An `hreflang` pointing at a missing page is §8.6.13's silent fallback
     * in the one place the reader cannot see it: it reaches a crawler, which
     * indexes the annotation and sends somebody to a 404.
     */
    public function test_an_untranslated_page_is_not_annotated(): void
    {
        $this->publishEverything();

        $link = (string) $this->getExactly("http://{$this->host}/en/v1/only-english.html")
            ->headers->get('Link');

        // No alternates. The canonical link is still there — §8.11.9 puts it
        // in the same header — and asserting the header is empty would be
        // asserting that the canonical link is missing.
        $this->assertStringNotContainsString('hreflang', $link, 'a page with no translation has no alternates');
        $this->assertStringContainsString('rel="canonical"', $link);
    }

    /**
     * 🛑 "across versions, mounts **and** domains" — the domain axis.
     *
     * A second verified domain serving the same project gets alternates
     * pointing at the **canonical** host, not at itself. §8.11.9 already
     * points `rel=canonical` there "for N domains serving identical
     * content", and self-anchored alternates on an alias would annotate
     * pages the very same response tells a crawler to ignore.
     */
    public function test_a_serving_alias_annotates_the_canonical_domain(): void
    {
        $this->publishEverything();

        $alias = 'mirror-'.bin2hex(random_bytes(3)).'.'.$this->docsApex();
        $this->giveASecondSubdomain($this->parent, $alias);

        Cache::flush();

        $response = $this->getExactly("http://{$alias}/ja/v1/");
        $response->assertOk();

        $link = (string) $response->headers->get('Link');

        $this->assertStringContainsString('<https://'.$this->host.'/en/v1/>', $link);
        $this->assertStringNotContainsString($alias, $link, 'an alias must not annotate itself');

        // And the alias is `noindex`, which is what makes the two consistent:
        // §8.10.2 derives `is_indexable` from `mode = canonical`.
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }

    /** A project with one language pays nothing: no group, no header. */
    public function test_an_untranslated_project_emits_no_link_header(): void
    {
        $loner = $this->project('loner-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $host = $loner->slug.'.'.$this->docsApex();
        $this->giveADefaultSubdomain($loner, $host);

        $only = $this->version($loner, 'v1', 'en');
        $loner->forceFill(['default_version_id' => $only->id])->save();
        $this->publish($only, ['html/index.html']);

        Cache::flush();

        /*
         * 🛑 No `hreflang`, rather than no `Link` at all. §8.11.9's
         * `rel=canonical` is in the same header, so asserting the header is
         * absent would be asserting that the canonical link is
         * missing — which is a different claim, and a wrong one.
         */
        $link = (string) $this->getExactly("http://{$host}/en/v1/")->headers->get('Link');

        $this->assertStringNotContainsString('hreflang', $link);
        $this->assertStringContainsString('rel="canonical"', $link);
    }

    // ------------------------------------------------------- exit criterion 2

    /**
     * 🛑 "A collection alias colliding with a version slug … is rejected."
     *
     * The language-code and `/_/` halves are `CollectionAliasTest`'s, because
     * they need no database. This one does: it is a collision with a slug
     * that exists.
     */
    public function test_an_alias_colliding_with_a_version_slug_is_refused(): void
    {
        $member = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        $this->expectException(CollectionRefused::class);

        try {
            $this->collections->attach($this->collection, $member, 'v1');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::AliasCollidesWithVersion, $refused->rejection);

            throw $refused;
        }
    }

    /**
     * 🛑 And the other way round: a version made after a member was attached
     * cannot take its alias, nor the `projects` segment. A pushed branch or a
     * rename took it, and the member then answered every one of the
     * version's pages, with no error (RM-794, B03-11). A hand-typed slug is
     * refused by name; a discovered branch is given its usual suffix.
     */
    public function test_a_version_made_later_cannot_take_a_members_alias(): void
    {
        $member = $this->project('handbook-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $this->collections->attach($this->collection, $member, 'handbook');

        foreach (['handbook', 'projects'] as $slug) {
            try {
                app(VersionOperations::class)->create($this->parent, $slug);
                $this->fail('a version took the collection segment '.$slug);
            } catch (VersionRefused $refused) {
                $this->assertSame(VersionRejection::SlugTaken, $refused->rejection, $slug);
            }
        }

        $taken = app(SlugReservations::class)->taken($this->parent->id, 'en');
        $this->assertContains('handbook', $taken);
        $this->assertNotSame('handbook', VersionSlug::fromRef('handbook', $taken), 'a discovered branch took the alias');
    }

    /**
     * 🛑 And the prefix's own first segment, which is a different collision.
     *
     * A parent with a version slugged `projects` serves `/projects/` as a
     * version root; the default convention would mount a member at
     * `projects/<alias>`, which the resolver matches longest-first and which
     * therefore swallows a subtree of that version with no error anywhere.
     */
    public function test_a_prefix_shadowing_a_version_is_refused(): void
    {
        $this->version($this->parent, 'projects', 'en');

        $member = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        try {
            $this->collections->attach($this->collection, $member, 'guides');
            $this->fail('a prefix shadowing a version slug was accepted');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::PrefixShadowsVersion, $refused->rejection);
        }
    }

    /**
     * 🛑 Switching §8.2.6's convention re-validates every alias, because the
     * switch is where a safe alias becomes an ambiguous one.
     *
     * `api` is unambiguous at `/projects/api/` and indistinguishable from a
     * language code at `/api/`. The switch is refused rather than performed
     * and left to fail at serve time, and the refusal leaves the collection
     * on the convention it had.
     */
    public function test_switching_to_the_alias_convention_revalidates_every_alias(): void
    {
        $this->twoMembers();

        try {
            $this->collections->changeConvention($this->collection, 'alias');
            $this->fail('a language-shaped alias survived the switch');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::AliasReserved, $refused->rejection);
        }

        $this->assertSame('projects', $this->collection->refresh()->prefix_convention);
    }

    /** And a collection whose aliases are all safe switches, moving its mounts. */
    public function test_a_safe_collection_switches_convention_and_moves_its_mounts(): void
    {
        $member = $this->project('guides-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $this->collections->attach($this->collection, $member, 'guides');

        $this->collections->changeConvention($this->collection, 'alias');

        $this->assertSame('alias', $this->collection->refresh()->prefix_convention);
        $this->assertSame(
            'guides',
            DomainMount::query()->where('project_id', $member->id)->value('path_prefix'),
            'the mount followed the convention',
        );
    }

    /** 🛑 §4.2: the parent cannot be its own member. */
    public function test_the_parent_cannot_be_a_member_of_its_own_collection(): void
    {
        try {
            $this->collections->attach($this->collection, $this->parent, 'self');
            $this->fail('the parent was attached to its own collection');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::ParentCannotBeMember, $refused->rejection);
        }
    }

    /** §10.1's two unique indexes, reported as refusals rather than 500s. */
    public function test_an_alias_cannot_be_used_twice_in_one_collection(): void
    {
        $first = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $second = $this->project('sdk-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        $this->collections->attach($this->collection, $first, 'guides');

        try {
            $this->collections->attach($this->collection, $second, 'guides');
            $this->fail('one alias was used twice');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::AliasTaken, $refused->rejection);
        }
    }

    /**
     * And the other unique index, which reports a different refusal.
     *
     * The two are told apart by the index name in MySQL's message, so this
     * asserts the discrimination rather than merely that *something* was
     * refused — a branch that always answered `alias_taken` would tell an
     * operator to rename an alias that is not the problem.
     */
    public function test_a_project_cannot_join_one_collection_twice(): void
    {
        $member = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        $this->collections->attach($this->collection, $member, 'guides');

        try {
            $this->collections->attach($this->collection, $member, 'handbook');
            $this->fail('one project joined one collection twice');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::AlreadyMember, $refused->rejection);
        }
    }

    // ------------------------------------------------------- exit criterion 3

    /**
     * 🛑 "A missing page under `/ja/` returns 404 **plus a notification
     * banner**, never a silent fallback to `/en/`."
     *
     * The 404 is the requirement. The banner is what stops it being a blank
     * page, and the assertion on the English URL *not* being served is the
     * one that would fail if somebody ever added a "helpful" fallback.
     */
    public function test_a_missing_japanese_page_is_a_404_with_a_banner_and_no_fallback(): void
    {
        $this->publishEverything();

        $response = $this->getExactly("http://{$this->host}/ja/v1/only-english.html");

        // 🛑 404, not 200 with the English bytes.
        $response->assertNotFound();

        $notice = $response->headers->get(DocumentController::NOTICE_HEADER);
        $this->assertIsString($notice);
        $this->assertStringContainsString('translation.page_untranslated', $notice);
        $this->assertStringContainsString('requested=ja', $notice);
        $this->assertStringContainsString('available=en', $notice);

        // The banner names where the page does live, so the reader is not
        // simply told "no".
        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringContainsString('https://'.$this->host.'/en/v1/only-english.html', $body);

        /*
         * 🛑 And the English content is not in the response. The two
         * assertions above would both pass for a 404 page that had helpfully
         * inlined the English page's text, which is the same disclosure in a
         * different wrapper.
         */
        $this->assertStringNotContainsString('ENGLISH-ONLY-MARKER', $body);
    }

    /**
     * 🛑 RM-242: a public page never names a private translation.
     *
     * The alternates were built from every servable sibling and never read
     * visibility, so with `ja/v1` members-only every public English page told
     * every reader, and every cache, where the Japanese edition was. A
     * publicly cacheable response names only what an anonymous reader may
     * open — here nothing but itself, which is no alternates at all.
     */
    public function test_hreflang_never_names_a_private_translation(): void
    {
        $this->publishEverything();

        $this->japanese->forceFill(['visibility' => AccessLevel::Members])->save();
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/en/v1/");

        $response->assertOk();
        $this->assertStringContainsString(
            'public',
            (string) $response->headers->get('Cache-Control'),
            'the case under test is the shared response, which reaches everybody',
        );

        $link = (string) $response->headers->get('Link');

        $this->assertStringNotContainsString(
            AbuseCorpus::expect('authz-026'),
            $link,
            '🛑 a public page named a members-only translation',
        );
        $this->assertStringNotContainsString('hreflang', $link, 'one readable language is no alternates');
        $this->assertStringContainsString('rel="canonical"', $link);
    }

    /**
     * 🛑 RM-242: the untranslated banner offers only a translation its reader
     * may open, and so does the payload's notice.
     *
     * With `en/v1` members-only, a reader of the public Japanese edition who
     * asked for a page only English has was offered the English copy by URL
     * — the private edition, and the page, named to anybody. With nothing
     * readable to offer, the 404 is the plain one. The payload is asked too,
     * because its notice and the document's are one event.
     */
    public function test_the_untranslated_banner_never_offers_a_private_translation(): void
    {
        $this->publishEverything();

        $this->english->forceFill(['visibility' => AccessLevel::Members])->save();
        Cache::flush();

        $private = AbuseCorpus::expect('authz-027');

        $response = $this->getExactly("http://{$this->host}/ja/v1/only-english.html");

        $response->assertNotFound();
        $this->assertStringNotContainsString($private, (string) $response->getContent(), '🛑 the banner offered a members-only page');
        $this->assertStringNotContainsString(
            'translation.page_untranslated',
            (string) $response->headers->get(DocumentController::NOTICE_HEADER),
        );

        $payload = $this->getExactly("http://{$this->host}/_/addons?path=".rawurlencode('/ja/v1/only-english.html'));

        $payload->assertOk();

        // Re-encoded unescaped: the response escapes `/`, and a search for a
        // path in it would pass whatever it held.
        $flat = (string) json_encode($payload->json(), JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString($private, $flat, '🛑 the payload offered a members-only page');

        /*
         * The banner is looked for among the notifications, by kind. Every
         * payload carries the chrome's sentence templates (RM-20, D1-06), keyed `banner_page_untranslated` among others, so a search
         * of the whole payload for the word finds the dictionary, not a banner.
         */
        $notifications = $payload->json('notifications');

        $this->assertIsArray($notifications);
        $this->assertNotContains(BannerKind::PageUntranslated->value, array_column($notifications, 'kind'));
    }

    /**
     * 🛑 A language the project publishes nothing in is an unknown slug, and
     * answers exactly as one (S2-08).
     *
     * It used to carry a `translation.language_absent` banner listing the
     * project's language roots — and the list was every servable version's,
     * private ones included, given before any reader was authorised. A
     * guessed `/de/` on a private project returned its name, its languages
     * and its versions' URLs; on a public one, whether the banner appeared at
     * all said whether a language existed only privately. §8.6.13's banner
     * is for a page missing from a language that exists, which the test above
     * holds; this case gets the concealed 404 an unknown version gets.
     */
    public function test_a_language_the_project_does_not_publish_answers_as_an_unknown_version(): void
    {
        $this->publishEverything();

        $language = $this->getExactly("http://{$this->host}/de/v1/");
        $version = $this->getExactly("http://{$this->host}/en/no-such-version/");

        $language->assertNotFound();
        $language->assertHeaderMissing(DocumentController::NOTICE_HEADER);

        $this->assertSame($version->getStatusCode(), $language->getStatusCode());
        $this->assertSame($version->baseResponse->getContent(), $language->baseResponse->getContent());

        foreach (['Cache-Control', 'CDN-Cache-Control', 'Vary', 'X-DocUp-Resolver'] as $header) {
            $this->assertSame($version->headers->get($header), $language->headers->get($header), $header);
        }
    }

    /**
     * 🛑 §8.6.13: "Locale negotiation MUST be URL-only; `Vary:
     * Accept-Language` on documentation would destroy edge cacheability."
     *
     * Asserted in both directions: the header is never emitted, and sending
     * `Accept-Language: en` does not make the Japanese URL serve English.
     */
    public function test_the_reader_s_accept_language_changes_nothing(): void
    {
        $this->publishEverything();

        $request = Request::create("http://{$this->host}/ja/v1/", 'GET');
        $request->headers->set('Accept-Language', 'en-GB,en;q=0.9');

        /** @var TestResponse<Response> $response */
        $response = TestResponse::fromBaseResponse($this->app->handle($request));

        $response->assertOk();

        /*
         * 🛑 `Accept-Language` specifically, not `Vary` at all. §8.9.13's
         * pre-compressed sidecars make `Vary: Accept-Encoding` correct and
         * required; it is the language dimension that "would destroy edge
         * cacheability" because every documentation URL would fan out into
         * one cache entry per reader locale.
         */
        $this->assertStringNotContainsStringIgnoringCase(
            'accept-language',
            (string) $response->headers->get('Vary'),
        );

        /*
         * The file handed to the edge, since the body is empty either way:
         * the Japanese file with the header and without it, and not the
         * English one (RM-766, B55-4).
         */
        $japanese = (string) $this->getExactly("http://{$this->host}/ja/v1/")->headers->get('X-Accel-Redirect');
        $english = (string) $this->getExactly("http://{$this->host}/en/v1/")->headers->get('X-Accel-Redirect');

        $this->assertNotSame('', $japanese);
        $this->assertNotSame($english, $japanese, 'the premise: the two languages are different files');
        $this->assertSame($japanese, (string) $response->headers->get('X-Accel-Redirect'), 'the header changed which file is served');
    }

    // ------------------------------------------------------- exit criterion 4

    /**
     * 🛑 "A private member of a public collection is absent from the
     * collection index, indistinguishably from not existing."
     *
     * 🛑 Reached by making a member private after it joined, which is the
     * only way left to reach it. §8.10.20 refuses to attach a
     * private project to a public collection at all, because the member would
     * share the parent's browser origin (L-09). Narrowing a project's
     * visibility is never refused on that account, since refusing it would
     * keep public a project its operator is trying to close, so the state
     * this criterion describes still arises and the index must still hide it.
     */
    public function test_a_private_member_is_absent_from_the_index(): void
    {
        [$api] = $this->twoMembers();
        $this->publishEverything();

        $private = $this->project('internal-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $this->collections->attach($this->collection, $private, 'internal');

        /*
         * Written to the row, not through Projects::setVisibility(): since
         * RM-229 that refuses to split the collection's shared hostname. The
         * index still has to hide a member in this state, which rows stored
         * before RM-229 can be in, and which docup:doctor reports.
         */
        DB::table('projects')->where('id', $private->id)->update(['visibility' => AccessLevel::Members->value]);
        Invalidation::bumpAuthz(projectId: (string) $private->id, cause: 'test', organisationId: (string) $private->organisation_id);

        $members = app(CollectionIndex::class)->publicMembersOf($this->collection);
        $aliases = array_column($members, 'alias');

        $this->assertContains('api', $aliases);
        $this->assertNotContains('internal', $aliases);

        /*
         * 🛑 "Indistinguishably from not existing" — nothing in the index
         * carries its slug, its name or a placeholder for it. Asserted on the
         * serialised index rather than on the fields, because the leak that
         * matters is whatever a template renders.
         */
        $encoded = (string) json_encode($members);
        $this->assertStringNotContainsString($private->slug, $encoded);
        $this->assertStringNotContainsString('internal', $encoded);

        // And the public one is genuinely there, so the assertion above is
        // not passing because the index is empty.
        $this->assertSame($api->slug, $members[1]->projectSlug);
    }

    /**
     * 🛑 §8.12.8's intersection, on the read side: a public project reached
     * through a narrowing mount is not a public page.
     *
     * The narrowing mount is written as a row, as one stored before that
     * refusal existed would be. Attaching it is refused now: on the public parent's hostname
     * it would be a second privacy level (§8.10.20, L-09), which is asserted
     * first. The read side has to hold for the rows already stored.
     */
    public function test_a_public_project_behind_a_narrowing_mount_is_absent_too(): void
    {
        $member = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        try {
            $this->collections->attach($this->collection, $member, 'api', mountExposure: 'members');
            $this->fail('🛑 §8.10.20: a narrowing mount put a second privacy level on a public hostname');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::SharedOriginExposureMismatch, $refused->rejection);
        }

        $this->collections->attach($this->collection, $member, 'api');
        $this->publishEverything();

        // A published default version, so the mount is the only reason it is absent.
        $version = $this->version($member, 'v1', 'en');
        $member->forceFill(['default_version_id' => $version->id])->save();
        $this->publish($version, ['html/index.html']);

        DomainMount::query()->where('project_id', $member->id)->update(['mount_exposure' => 'members']);

        $this->assertSame(
            [''],
            array_column(app(CollectionIndex::class)->publicMembersOf($this->collection), 'alias'),
            'only the parent is public',
        );

        $this->assertSame(
            AccessLevel::Members,
            MountExposure::effective(AccessLevel::Public, 'members'),
        );
    }

    /**
     * 🛑 §8.12.8: "Composition MUST NEVER widen access, **without
     * exception**", refused at write time.
     */
    public function test_a_widening_mount_exposure_is_refused_at_write_time(): void
    {
        $private = $this->project('internal-'.bin2hex(random_bytes(3)), AccessLevel::Members);

        try {
            $this->collections->attach($this->collection, $private, 'internal', mountExposure: 'public');
            $this->fail('a widening mount exposure was accepted');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::ExposureWidens, $refused->rejection);
        }

        $this->assertSame(
            0,
            DomainMount::query()->where('project_id', $private->id)->count(),
            'the refusal left no mount behind',
        );
    }

    /**
     * C-03: a value outside §10.5's vocabulary is refused by name before
     * anything is written. Read as `inherit`, it passed the narrowing check
     * and reached the column's ENUM as a 500.
     */
    public function test_an_unknown_mount_exposure_is_refused_at_write_time(): void
    {
        $member = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        try {
            $this->collections->attach($this->collection, $member, 'api', mountExposure: 'private');
            $this->fail('an exposure outside the vocabulary was accepted');
        } catch (CollectionRefused $refused) {
            $this->assertSame(CollectionRejection::ExposureUnknown, $refused->rejection);
        }

        $this->assertSame(0, DomainMount::query()->where('project_id', $member->id)->count());
    }

    // ----------------------------------------------- §8.10.20 on a collection

    /**
     * 🛑 L-09: a member at another privacy level is refused, and nothing it
     * would have written survives.
     *
     * A member is a mount on its parent's hostname (§8.10.1). Attaching one
     * once checked nothing about the origin it joined, so a members-only
     * project could share one with this public portal (L-09).
     */
    public function test_a_member_at_another_privacy_level_is_refused_and_leaves_nothing_behind(): void
    {
        $private = $this->project('internal-'.bin2hex(random_bytes(3)), AccessLevel::Members);

        try {
            $this->collections->attach($this->collection, $private, 'internal');
            $this->fail('🛑 §8.10.20: a members-only project now shares the public portal\'s origin');
        } catch (CollectionRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-004'), $refused->identifier());
        }

        $this->assertSame(0, DomainMount::query()->where('project_id', $private->id)->count());
        $this->assertSame(0, CollectionProject::query()->where('project_id', $private->id)->count());
        $this->assertFalse($this->portalDomain()->shared_origin);
    }

    /**
     * 🛑 RM-493: a member whose canonical mount was its collection mount keeps
     * a canonical address when it leaves, as Domains::unmount() leaves one.
     * An imported Read the Docs subproject is exactly this.
     */
    public function test_leaving_a_collection_promotes_the_next_address_to_canonical(): void
    {
        $member = $this->project('sub-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $membership = $this->collections->attach($this->collection, $member, 'sub');
        $this->assertSame('canonical', DomainMount::query()->where('project_id', $member->id)->sole()->mode, 'the control');

        $this->giveASecondSubdomain($member, $member->slug.'.own.'.$this->docsApex());
        $this->collections->detach($membership);

        $left = DomainMount::query()->where('project_id', $member->id)->sole();
        $this->assertSame('canonical', $left->mode);
        $this->assertTrue((bool) $left->refresh()->getAttribute('is_indexable'));
    }

    /**
     * §8.10.20's flag follows a member on and off the parent's hostname.
     *
     * If a member's mount did not touch it, a portal carrying members would
     * report itself as an origin nobody shared.
     */
    public function test_the_shared_origin_flag_follows_a_member_on_and_off_the_parents_hostname(): void
    {
        $this->assertFalse($this->portalDomain()->shared_origin);

        $member = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $membership = $this->collections->attach($this->collection, $member, 'api');

        $this->assertTrue($this->portalDomain()->shared_origin);

        $this->collections->detach($membership);

        $this->assertFalse($this->portalDomain()->shared_origin);
    }

    /**
     * 🛑 §8.9.10: attaching, re-hanging and detaching a member each move the
     * routing epoch of every project on the parent's hostname, so nothing
     * keyed on it (canonical locations, redirect sets) keeps the old URL
     * (RM-235).
     */
    public function test_every_membership_change_moves_the_routing_epoch_of_the_hostname(): void
    {
        $parentId = $this->collection->parent_project_id;
        $this->assertIsString($parentId);
        $member = $this->project('guides-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        $epochs = static fn (): array => [
            (int) Project::query()->whereKey($parentId)->value('routing_epoch'),
            (int) Project::query()->whereKey($member->id)->value('routing_epoch'),
        ];
        $moved = function (array $before, string $what) use ($epochs): array {
            $after = $epochs();
            $this->assertGreaterThan($before[0], $after[0], $what.': the parent\'s epoch');
            $this->assertGreaterThan($before[1], $after[1], $what.': the member\'s epoch');

            return $after;
        };

        $before = $epochs();
        // `guides`, because `api` is reserved under the `alias` convention.
        $membership = $this->collections->attach($this->collection, $member, 'guides');
        $before = $moved($before, 'attach');

        $this->collections->changeConvention($this->collection, 'alias');
        $before = $moved($before, 'a convention change');

        $this->collections->detach($membership);
        $moved($before, 'detach');
    }

    // ---------------------------------------------------------------- helpers

    /** The parent's hostname, read fresh. */
    private function portalDomain(): Domain
    {
        return Domain::query()->where('host', $this->host)->firstOrFail();
    }

    /**
     * Two public members, attached at `/projects/api/` and `/projects/sdk/`.
     *
     * @return array{0: Project, 1: Project}
     */
    private function twoMembers(): array
    {
        $api = $this->project('api-'.bin2hex(random_bytes(3)), AccessLevel::Public);
        $sdk = $this->project('sdk-'.bin2hex(random_bytes(3)), AccessLevel::Public);

        $this->collections->attach($this->collection, $api, 'api', position: 0);
        $this->collections->attach($this->collection, $sdk, 'sdk', position: 1);

        foreach ([$api, $sdk] as $member) {
            $version = $this->version($member, 'v1', 'en');
            $member->forceFill(['default_version_id' => $version->id])->save();
            $this->publish($version, ['html/index.html']);
        }

        return [$api, $sdk];
    }

    /**
     * The parent's two languages, published.
     *
     * English carries a page Japanese does not, which is the whole of
     * §8.6.13's case.
     */
    private function publishEverything(): void
    {
        $this->publish($this->english, [
            'html/index.html',
            'html/shared.html',
            'html/only-english.html',
        ], marker: 'ENGLISH-ONLY-MARKER');

        $this->publish($this->japanese, ['html/index.html', 'html/shared.html']);

        Cache::flush();
    }

    private function project(string $slug, AccessLevel $visibility): Project
    {
        return Project::query()->create([
            'slug' => $slug,
            'name' => ucfirst($slug),
            'visibility' => $visibility->value,
        ]);
    }

    private function version(Project $project, string $slug, string $language): ProjectVersion
    {
        $version = new ProjectVersion;

        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => $language,
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => $project->visibility->value,
        ])->save();

        return $version;
    }

    /**
     * A real ingested build on this version, mounted at its root.
     *
     * @param  list<string>  $paths
     */
    private function publish(ProjectVersion $version, array $paths, string $marker = 'x'): Build
    {
        $component = $this->components->register(
            organisationId: $this->organisation->id,
            key: 'c-'.bin2hex(random_bytes(5)),
            name: 'Component',
            minAccess: AccessLevel::Public,
        );

        $this->mounts->attach($version, $component, '', isPrimary: true);

        $writer = new ArchiveWriter;

        foreach ($paths as $path) {
            $writer->add($path, "<!doctype html><html><head></head><body>{$marker}</body></html>\n");
        }

        $build = app(Publisher::class)->publishUpload(
            $version,
            $writer->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz'),
        )->build;

        $this->assertInstanceOf(Build::class, $build);

        return $build;
    }

    private function giveADefaultSubdomain(Project $project, string $host): string
    {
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

        return $domainId;
    }

    /**
     * A second verified host for the same project, serving rather than
     * canonical (§8.10.2's default for every domain after the first).
     */
    private function giveASecondSubdomain(Project $project, string $host): void
    {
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
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    /**
     * The `/_/addons` payload for a path on the collection's host.
     *
     * @return array<string, mixed>
     */
    private function addons(string $path): array
    {
        $response = $this->getExactly('http://'.$this->host.'/_/addons?path='.urlencode($path));

        $response->assertOk();

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->getContent(), true, 64, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /** @return TestResponse<Response> */
    private function getExactly(string $url): TestResponse
    {
        /** @var TestResponse<Response> */
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }
}
