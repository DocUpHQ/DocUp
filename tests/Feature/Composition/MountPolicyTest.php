<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Composition\ComponentGrants;
use App\Composition\Components;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Composition\MountPolicy;
use App\Composition\Mounts;
use App\Models\Component;
use App\Models\ComponentGrant;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 §8.7.7's ceiling and §8.7.8's grant — Phase 13's security exit
 * criterion.
 *
 * > "🛑 Mounting a `min_access='members'` component onto a public project
 * > is **refused, not warned**."
 *
 * §8.7.7 says why in its own words: without it "any project admin in the
 * organisation can mount any component onto a public project — a
 * declassification primitive in a product whose headline feature is
 * per-project authentication."
 */
final class MountPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Components $components;

    private Mounts $mounts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Ceiling Co',
            'slug' => 'ceiling-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->components = new Components;
        $this->mounts = new Mounts;
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The exit criterion, verbatim: a `members` component onto a public
     * project is refused.
     */
    public function test_a_members_component_cannot_be_mounted_on_a_public_project(): void
    {
        $component = $this->makeComponent(AccessLevel::Members);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        try {
            $this->mounts->attach($version, $component);
            $this->fail('🛑 §8.7.7: this must be refused, not warned');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::CeilingExceeded, $refused->rejection);
            $this->assertSame('composition.min_access_ceiling_exceeded', $refused->identifier());
        }

        // 🛑 "Refused, not warned" means no row exists afterwards. A warning
        // that still wrote the mount would pass an assertion on the message
        // and declassify the component anyway.
        $this->assertSame(
            0,
            ComponentMount::query()->where('project_version_id', $version->id)->count(),
            'a refused mount must leave no row',
        );
    }

    /**
     * Every combination of ceiling and effective visibility, so the rule is
     * tested rather than one example of it.
     *
     * §8.7.7's comparison is `stricter(component.min_access, effective
     * visibility)` — a component may demand LESS than its target offers
     * (public content on a members-only project is fine; the project's own
     * authentication still applies) and never more.
     */
    #[DataProvider('ceilingCases')]
    public function test_the_ceiling_permits_exactly_what_it_should(
        AccessLevel $ceiling,
        AccessLevel $projectVisibility,
        AccessLevel $versionVisibility,
        bool $permitted,
    ): void {
        $component = $this->makeComponent($ceiling);
        $version = $this->version($projectVisibility, $versionVisibility);

        if ($permitted) {
            $mount = $this->mounts->attach($version, $component);

            $this->assertSame($ceiling, $mount->min_access_snapshot);

            return;
        }

        $this->expectException(CompositionRefused::class);

        $this->mounts->attach($version, $component);
    }

    /** @return array<string, array{0: AccessLevel, 1: AccessLevel, 2: AccessLevel, 3: bool}> */
    public static function ceilingCases(): array
    {
        return [
            'public onto public' => [AccessLevel::Public, AccessLevel::Public, AccessLevel::Public, true],
            'members onto public' => [AccessLevel::Members, AccessLevel::Public, AccessLevel::Public, false],
            'members onto members' => [AccessLevel::Members, AccessLevel::Members, AccessLevel::Members, true],
            'public onto members' => [AccessLevel::Public, AccessLevel::Members, AccessLevel::Members, true],
            'restricted onto members' => [AccessLevel::Restricted, AccessLevel::Members, AccessLevel::Members, false],
            'restricted onto restricted' => [AccessLevel::Restricted, AccessLevel::Restricted, AccessLevel::Restricted, true],
            'authenticated onto public' => [AccessLevel::Authenticated, AccessLevel::Public, AccessLevel::Public, false],

            /*
             * 🛑 The case that proves effective visibility is the MAXIMUM
             * of the two, per §12.3. A members-only project with a public
             * version is members-only, so a members component fits — and
             * an implementation reading the version alone would refuse it.
             */
            'members onto a public version of a members project' => [
                AccessLevel::Members, AccessLevel::Members, AccessLevel::Public, true,
            ],

            /*
             * And the mirror: a public project with a members version is
             * members-only, so a members component fits. An implementation
             * reading the PROJECT alone would refuse this one.
             */
            'members onto a members version of a public project' => [
                AccessLevel::Members, AccessLevel::Public, AccessLevel::Members, true,
            ],
        ];
    }

    /**
     * 🛑 §8.7.7's change of ceiling is a separate audited action, and
     * tightening past a live mount is refused.
     *
     * Tightening breaks the mount rather than the version, so it is refused
     * rather than silently unpublishing somebody's documentation. Loosening
     * is the direction that can declassify (B-01) — see
     * {@see self::test_declassification_is_measured_against_the_versions_effective_visibility()}
     * and {@see CeilingLooseningTest}, which hold it to unpublishing.
     */
    public function test_tightening_a_ceiling_past_a_live_mount_is_refused(): void
    {
        $component = $this->makeComponent(AccessLevel::Public);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $this->mounts->attach($version, $component);

        try {
            $this->components->setMinAccess($component, AccessLevel::Members);
            $this->fail('tightening past a public mount must be refused');
        } catch (CompositionRefused $refused) {
            $this->assertSame(
                CompositionRejection::CeilingTighteningWouldOrphanMounts,
                $refused->rejection,
            );
        }

        $this->assertSame(AccessLevel::Public, $component->refresh()->min_access);
    }

    /**
     * Loosening is permitted and re-snapshots every mount (§8.7.7).
     *
     * The version here already demands what the old ceiling did, so the
     * loosening declassifies nothing and withdraws nothing.
     */
    public function test_loosening_a_ceiling_updates_every_mount_snapshot(): void
    {
        $component = $this->makeComponent(AccessLevel::Members);
        $version = $this->version(AccessLevel::Members, AccessLevel::Members);

        $mount = $this->mounts->attach($version, $component);

        $this->assertSame(AccessLevel::Members, $mount->min_access_snapshot);

        $this->components->setMinAccess($component, AccessLevel::Public);

        $this->assertSame(
            AccessLevel::Public,
            $mount->refresh()->min_access_snapshot,
            '🛑 §8.7.7 denormalises the ceiling into the manifest; a stale snapshot is a stale re-check',
        );
        $this->assertSame(AccessLevel::Public, $component->min_access, 'the caller\'s model follows the row');
    }

    /**
     * 🛑 §8.7.7's "unpublishes any version it would declassify", as a rule
     * rather than one example of it.
     *
     * A loosening declassifies a mount exactly where the OLD ceiling was
     * stricter than the version's effective visibility (the stricter of
     * project and version, §12.3) and the new one is less strict than the
     * old: that is where the ceiling was the only thing keeping readers out.
     * Everywhere else the version's own visibility already asked at least as
     * much, and withdrawing it would punish a version that loses nothing.
     */
    #[DataProvider('declassificationCases')]
    public function test_declassification_is_measured_against_the_versions_effective_visibility(
        AccessLevel $from,
        AccessLevel $to,
        AccessLevel $projectVisibility,
        AccessLevel $versionVisibility,
        bool $declassifies,
    ): void {
        $version = $this->version($projectVisibility, $versionVisibility);

        $this->assertSame($declassifies, (new MountPolicy)->declassifies($from, $to, $version));
    }

    /** @return array<string, array{0: AccessLevel, 1: AccessLevel, 2: AccessLevel, 3: AccessLevel, 4: bool}> */
    public static function declassificationCases(): array
    {
        return [
            // B-01 itself: a version made public around a restricted mount.
            'restricted to public in a public version' => [
                AccessLevel::Restricted, AccessLevel::Public, AccessLevel::Public, AccessLevel::Public, true,
            ],
            // Partly: members gain what only restricted readers had.
            'restricted to members in a public version' => [
                AccessLevel::Restricted, AccessLevel::Members, AccessLevel::Public, AccessLevel::Public, true,
            ],
            'restricted to members in a members version' => [
                AccessLevel::Restricted, AccessLevel::Members, AccessLevel::Members, AccessLevel::Members, true,
            ],
            'members to authenticated in a public version' => [
                AccessLevel::Members, AccessLevel::Authenticated, AccessLevel::Public, AccessLevel::Public, true,
            ],
            // The version already asks for everything the old ceiling did.
            'restricted to public in a restricted version' => [
                AccessLevel::Restricted, AccessLevel::Public, AccessLevel::Restricted, AccessLevel::Restricted, false,
            ],
            'members to public in a members version' => [
                AccessLevel::Members, AccessLevel::Public, AccessLevel::Members, AccessLevel::Members, false,
            ],
            'authenticated to public in an authenticated version' => [
                AccessLevel::Authenticated, AccessLevel::Public, AccessLevel::Public, AccessLevel::Authenticated, false,
            ],

            /*
             * 🛑 The project is a ceiling too. A public version of a members
             * project is members-only, so loosening a members component
             * inside it widens nothing — and an implementation reading the
             * version alone would withdraw it.
             */
            'members to public in a public version of a members project' => [
                AccessLevel::Members, AccessLevel::Public, AccessLevel::Members, AccessLevel::Public, false,
            ],

            // Not a loosening at all.
            'public to public' => [
                AccessLevel::Public, AccessLevel::Public, AccessLevel::Public, AccessLevel::Public, false,
            ],
            'members to restricted in a public version' => [
                AccessLevel::Members, AccessLevel::Restricted, AccessLevel::Public, AccessLevel::Public, false,
            ],
        ];
    }

    /**
     * 🛑 §8.7.8: "Mounting a component a team does not own MUST require an
     * explicit `component_grants` row."
     */
    public function test_mounting_another_teams_component_needs_a_grant(): void
    {
        $owner = $this->team('Platform');
        $other = $this->team('Marketing');
        $actor = $this->userIn($other);

        $component = $this->makeComponent(AccessLevel::Public, ownerTeamId: $owner->id);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        try {
            $this->mounts->attach($version, $component, actorId: $actor->id);
            $this->fail('🛑 §8.7.8: mounting is not implicitly organisation-wide');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::GrantMissing, $refused->rejection);
        }

        // And with the grant, it works.
        $grant = new ComponentGrant;
        $grant->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $component->id,
            'team_id' => $other->id,
            'capability' => 'mount',
        ])->save();

        $mount = $this->mounts->attach($version, $component, actorId: $actor->id);

        $this->assertTrue($mount->exists, 'the mount was not persisted');
    }

    /** A member of the owning team needs no grant: owning is the permission. */
    public function test_the_owning_team_needs_no_grant(): void
    {
        $owner = $this->team('Platform');
        $actor = $this->userIn($owner);

        $component = $this->makeComponent(AccessLevel::Public, ownerTeamId: $owner->id);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $this->assertTrue(
            $this->mounts->attach($version, $component, actorId: $actor->id)->exists,
            'the mount was not persisted',
        );
    }

    /**
     * 🛑 §8.7.8: "Mounting is not implicitly organisation-wide" — and a
     * component no team owns is no exception (B-03).
     *
     * This test used to pin the opposite: a null `owner_team_id` read as
     * "every project admin may mount it", which is exactly the implicit
     * organisation-wide permission the clause rules out. Now a team-less
     * component needs a grant like any other, the refusal leaves no row,
     * and the grant that permits the mount is one
     * {@see ComponentGrants::grant()} accepts rather than refusing as
     * pointless.
     */
    public function test_an_organisation_owned_component_needs_a_grant(): void
    {
        $team = $this->team('Marketing');
        $actor = $this->userIn($team);

        $component = $this->makeComponent(AccessLevel::Public);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $this->assertNull($component->owner_team_id, 'the fixture must be organisation-owned');

        try {
            $this->mounts->attach($version, $component, actorId: $actor->id);
            $this->fail('🛑 §8.7.8: an organisation-owned component was mounted without a grant');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::GrantMissing, $refused->rejection);
        }

        $this->assertSame(
            0,
            ComponentMount::query()->where('project_version_id', $version->id)->count(),
            'a refused mount must leave no row',
        );

        (new ComponentGrants)->grant($component, Uuid::toText($team->id));

        $this->assertTrue(
            $this->mounts->attach($version, $component, actorId: $actor->id)->exists,
            'a grant to the actor\'s team must permit the mount',
        );
    }

    /**
     * The system is still permitted: `docup:dogfood` mounts with no actor,
     * and an operator's command on the host is not a project admin reaching
     * for somebody else's component.
     */
    /**
     * 🛑 A mount locks its version before it reads the version's other
     * mounts. Only the component was locked, so two mounts attached at once
     * each saw no other, and one hid part of the other with no override asked
     * for (RM-794, B12-23).
     */
    public function test_a_mount_locks_its_version_before_it_reads_the_other_mounts(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);
        $component = $this->makeComponent(AccessLevel::Public);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->mounts->attach($version, $component);

        $lock = collect($queries)->search(static fn (string $sql): bool => str_contains($sql, 'from `project_versions`') && str_contains($sql, 'for update'));
        $read = collect($queries)->search(static fn (string $sql): bool => str_contains($sql, 'from `component_mounts`'));

        $this->assertIsInt($lock, 'the version row was not locked');
        $this->assertIsInt($read, 'the other mounts were not read');
        $this->assertLessThan($read, $lock, 'the other mounts were read before the version was locked');
    }

    public function test_the_system_may_mount_an_organisation_owned_component(): void
    {
        $component = $this->makeComponent(AccessLevel::Public);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $this->assertTrue($this->mounts->attach($version, $component)->exists, 'the mount was not persisted');
    }

    /**
     * 🛑 A mount never crosses organisations, even for a caller that spans
     * every organisation, where the tenancy scope hides nothing (§8.2.1,
     * RM-233).
     *
     * Without this check the scope is the only control: a console command or
     * a job could mount another organisation's component into this one's
     * version, and its documentation would publish under this
     * organisation's name.
     */
    public function test_another_organisations_component_cannot_be_mounted_even_unscoped(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $elsewhere = Organisation::query()->create([
            'name' => 'Elsewhere Co',
            'slug' => 'elsewhere-'.bin2hex(random_bytes(4)),
        ]);
        $foreign = $this->components->register(
            organisationId: $elsewhere->id,
            key: 'c-'.bin2hex(random_bytes(4)),
            name: 'Theirs',
            minAccess: AccessLevel::Public,
        );

        $this->context->spanAllOrganisations();

        try {
            $this->mounts->attach($version, $foreign);
            $this->fail('another organisation\'s component was mounted');
        } catch (ModelNotFoundException) {
            // Not found, as the scope answers: nothing about the other organisation is revealed.
        }

        $this->assertSame(0, ComponentMount::query()->where('component_id', $foreign->id)->count());

        // The control: the same unscoped caller still mounts its own organisation's component.
        $this->assertTrue($this->mounts->attach($version, $this->makeComponent(AccessLevel::Public))->exists);
    }

    /**
     * 🛑 The grant and the ceiling are decided on the component row as it is
     * at the write, not as the caller loaded it (B-03).
     *
     * Each half simulates a write that landed between the caller's read and
     * the mount: an ownership change that took the actor's permission away,
     * and a tightening that took the version's fit away. Decided from the
     * model the caller was handed, both mounts would go through — the
     * check-then-act race that putting the checks inside the write's
     * transaction, under a lock on the component row, closes.
     */
    public function test_a_mount_is_decided_on_the_component_row_as_it_is_now(): void
    {
        $owners = $this->team('Platform');
        $actor = $this->userIn($owners);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $owned = $this->makeComponent(AccessLevel::Public, ownerTeamId: $owners->id);
        Component::query()->whereKey($owned->id)->update(['owner_team_id' => null]);

        try {
            $this->mounts->attach($version, $owned, actorId: $actor->id);
            $this->fail('🛑 §8.7.8: the mount was permitted by an owner the row no longer names');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::GrantMissing, $refused->rejection);
        }

        $loose = $this->makeComponent(AccessLevel::Public);
        Component::query()->whereKey($loose->id)->update(['min_access' => AccessLevel::Restricted->value]);

        try {
            $this->mounts->attach($version, $loose);
            $this->fail('🛑 §8.7.7: the mount was measured against a ceiling the row no longer holds');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::CeilingExceeded, $refused->rejection);
        }

        $this->assertSame(
            0,
            ComponentMount::query()->where('project_version_id', $version->id)->count(),
            'a refused mount must leave no row',
        );
    }

    /** §8.7.3's three indexes, refused by name rather than by exception type. */
    public function test_the_three_unique_constraints_refuse_with_their_own_identifiers(): void
    {
        $first = $this->makeComponent(AccessLevel::Public);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $this->mounts->attach($version, $first);

        try {
            $this->mounts->attach($version, $first);
            $this->fail('the same component twice on one version must be refused');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::ComponentAlreadyMounted, $refused->rejection);
        }
    }

    /**
     * 🛑 A second mount at a **disjoint** prefix is ordinary. What makes it
     * safe is §8.7.6's nav splicing, §8.7.14's collision policy and §8.7.15's
     * shadowing refusal together, and the refusal that remains is §8.7.15's
     * narrow one, which is the next test.
     *
     * Keeping both assertions in one place is deliberate: "a second mount is
     * allowed" and "a shadowing second mount is not" are one rule, and a
     * reader who finds only the first would reasonably assume there is no
     * second.
     */
    public function test_a_second_component_at_a_disjoint_prefix_is_accepted(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public));
        $this->mounts->attach(
            $version,
            $this->makeComponent(AccessLevel::Public),
            'guides',
            isPrimary: false,
        );

        $this->assertSame(2, $version->mounts()->count());
    }

    /**
     * 🛑 §8.7.15: "A new mount path that is a prefix of, or prefixed
     * by, an existing mount path in the same project version MUST be
     * **refused by default**."
     *
     * "By default" is the operative phrase: the override exists, it is
     * audited, and it moves the question to publish time where the file
     * manifests can say which paths actually disappeared.
     */
    public function test_a_second_component_that_shadows_an_existing_mount_is_refused(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public));
        $this->mounts->attach(
            $version,
            $this->makeComponent(AccessLevel::Public),
            'guides',
            isPrimary: false,
        );

        try {
            $this->mounts->attach(
                $version,
                $this->makeComponent(AccessLevel::Public),
                'guides/advanced',
                isPrimary: false,
            );

            $this->fail('§8.7.15 refuses a mount path prefixed by an existing one');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::MountPathShadows, $refused->rejection);
        }

        // And the override is what lets an operator mean it.
        $this->mounts->attach(
            $version,
            $this->makeComponent(AccessLevel::Public),
            'guides/advanced',
            isPrimary: false,
            shadowingOverride: true,
        );

        $this->assertSame(3, $version->mounts()->count());
    }

    /**
     * 🛑 §8.7.3's half an index cannot enforce, checked at publish.
     *
     * > "the two halves the index cannot enforce — that **at least one**
     * > exists, and that it sits at `mount_path=''` — MUST be enforced at
     * > publish time, which fails closed when either does not hold."
     */
    public function test_a_version_with_no_primary_mount_cannot_be_published(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);

        try {
            $this->mounts->assertPublishable($version);
            $this->fail('a version with no mounts must not publish');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::PrimaryMountMissing, $refused->rejection);
        }

        $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public));

        // With one primary mount at the root, it passes.
        $this->mounts->assertPublishable($version);

        $this->addToAssertionCount(1);
    }

    /** A mount path that is not canonical is refused before it is stored. */
    public function test_a_non_canonical_mount_path_is_refused(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);
        $component = $this->makeComponent(AccessLevel::Public);

        foreach (['/guides', 'guides/', 'guides//api', '../escape', 'Guides'] as $path) {
            try {
                $this->mounts->attach($version, $component, $path, isPrimary: false);
                $this->fail('"'.$path.'" must be refused');
            } catch (CompositionRefused $refused) {
                $this->assertSame(
                    CompositionRejection::MountPathNotCanonical,
                    $refused->rejection,
                    'for "'.$path.'"',
                );
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Each refusal names exactly what it refused. The detail is what an
     * operator reads to know what to change, and what an API client shows.
     */
    public function test_each_refusal_names_exactly_what_it_refused(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);
        $members = $this->makeComponent(AccessLevel::Members);
        $granted = $this->makeComponent(AccessLevel::Public, ownerTeamId: $this->team('Platform')->id);
        $stranger = $this->userIn($this->team('Marketing'));
        $guide = $this->makeComponent(AccessLevel::Public);
        $third = $this->makeComponent(AccessLevel::Public);

        $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public));
        $this->mounts->attach($version, $guide, 'guide', isPrimary: false);

        $refusals = [
            'ceiling' => [
                fn () => $this->mounts->attach($version, $members, 'members', isPrimary: false),
                $members->key.' requires members and this version is effectively public',
            ],
            'grant' => [
                fn () => $this->mounts->attach($version, $granted, 'granted', isPrimary: false, actorId: $stranger->id),
                'no component_grants row lets this actor mount '.$granted->key,
            ],
            'twice' => [
                fn () => $this->mounts->attach($version, $guide, 'again', isPrimary: false),
                $guide->key.' is already mounted at "guide"',
            ],
            'taken' => [
                fn () => $this->mounts->attach($version, $third, 'guide', isPrimary: false),
                '"guide" is taken',
            ],
            'shadows' => [
                fn () => $this->mounts->attach($version, $third, 'guide/api', isPrimary: false),
                '"guide/api" and "guide" shadow one another',
            ],
            'not canonical' => [
                fn () => $this->mounts->attach($version, $third, 'Guide', isPrimary: false),
                '"Guide" is not a canonical mount path',
            ],
        ];

        foreach ($refusals as $case => [$attempt, $detail]) {
            try {
                $attempt();
                $this->fail($case.' was not refused');
            } catch (CompositionRefused $refused) {
                $this->assertSame($detail, $refused->detail, $case);
            }
        }
    }

    /**
     * §8.7.3 and §8.7.7 again at publication. The primary must be at the
     * root, and every mount still within the version's ceiling as the
     * component rows are now. A mount whose component row is gone is passed
     * over: it serves nothing, so it exposes nothing.
     */
    public function test_publication_names_the_primary_out_of_place_and_a_ceiling_tightened_since(): void
    {
        $elsewhere = $this->version(AccessLevel::Public, AccessLevel::Public);
        $this->mounts->attach($elsewhere, $this->makeComponent(AccessLevel::Public), 'docs');

        try {
            $this->mounts->assertPublishable($elsewhere);
            $this->fail('§8.7.3: a primary away from the root was published');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::PrimaryMountNotAtRoot, $refused->rejection);
            $this->assertSame('the primary mount is at "docs"', $refused->detail);
        }

        $version = $this->version(AccessLevel::Public, AccessLevel::Public);
        $root = $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public));
        $gone = $this->makeComponent(AccessLevel::Public);
        $this->mounts->attach($version, $gone, 'gone', isPrimary: false);
        $tightened = $this->makeComponent(AccessLevel::Public);
        $this->mounts->attach($version, $tightened, 'later', isPrimary: false);

        $this->assertSame([true, true], [$root->is_primary, $root->is_required], 'a mount is the required primary unless it says otherwise');
        $this->mounts->assertPublishable($version);

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            DB::table('components')->where('id', $gone->id)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        Component::query()->whereKey($tightened->id)->update(['min_access' => AccessLevel::Members->value]);

        try {
            $this->mounts->assertPublishable($version);
            $this->fail('🛑 §8.7.7: a mount past its ceiling was published');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::CeilingExceeded, $refused->rejection);
            $this->assertSame($tightened->key.' requires members and this version is effectively public', $refused->detail);
        }
    }

    /**
     * §8.22.4: a mount and a detach are audited with who acted and what the
     * mount was, and the row holds every choice the caller made.
     */
    public function test_a_mount_and_a_detach_are_recorded_as_they_were_made(): void
    {
        $owners = $this->team('Platform');
        $actor = $this->userIn($owners);
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);
        $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public));
        $component = $this->makeComponent(AccessLevel::Public, ownerTeamId: $owners->id);

        $mount = $this->mounts->attach(
            $version,
            $component,
            'api',
            isPrimary: false,
            isRequired: false,
            baseUrlMode: 'injected',
            actorId: $actor->id,
            shadowingOverride: true,
        );

        $row = DB::table('component_mounts')->where('id', $mount->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(
            ['injected', 0, 0, 1, 'public'],
            [$row->base_url_mode, (int) $row->is_required, (int) $row->is_primary, (int) $row->shadowing_override, $row->min_access_snapshot],
        );

        $this->assertSame(
            [['user', [
                'component' => $component->key,
                'min_access' => 'public',
                'mount_path' => 'api',
                'project_version' => Uuid::toText($version->id),
                'selector_kind' => 'latest_success',
                'shadowing_override' => true,
            ]]],
            $this->auditOf('component.mounted', $mount->id),
        );

        $this->mounts->detach($mount, $actor->id);

        $this->assertSame(
            [['user', ['component' => Uuid::toText($component->id)]]],
            $this->auditOf('component.unmounted', $mount->id),
        );

        // Nobody acting is the system acting.
        $system = $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public), 'sys', isPrimary: false);
        $this->mounts->detach($system);
        $this->assertSame('system', $this->auditOf('component.mounted', $system->id)[0][0] ?? null);
        $this->assertSame('system', $this->auditOf('component.unmounted', $system->id)[0][0] ?? null);
    }

    /** A mount whose version row is gone has no path rules to re-scope, and still detaches. */
    public function test_a_mount_whose_version_is_gone_still_detaches(): void
    {
        $version = $this->version(AccessLevel::Public, AccessLevel::Public);
        $mount = $this->mounts->attach($version, $this->makeComponent(AccessLevel::Public));

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            DB::table('project_versions')->where('id', $version->id)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        $this->mounts->detach(ComponentMount::query()->whereKey($mount->id)->firstOrFail());

        $this->assertSame(0, ComponentMount::query()->whereKey($mount->id)->count());
    }

    /**
     * §8.7.3's three indexes, when the checks before them were raced: each
     * refusal is named by the index that fired. The race is staged by
     * writing the rival row as the insert begins.
     */
    public function test_a_raced_mount_is_refused_by_the_index_that_fired(): void
    {
        $cases = [
            'the same component' => [true, 'rival-path', false, CompositionRejection::ComponentAlreadyMounted],
            'a second primary' => [false, 'rival-path', true, CompositionRejection::PrimaryMountExists],
            'the same path' => [false, '', false, CompositionRejection::MountPathTaken],
        ];

        foreach ($cases as $case => [$sameComponent, $rivalPath, $rivalPrimary, $rejection]) {
            $version = $this->version(AccessLevel::Public, AccessLevel::Public);
            $component = $this->makeComponent(AccessLevel::Public);
            $rival = $sameComponent ? $component : $this->makeComponent(AccessLevel::Public);

            // A fresh flag per case: the last case's listener holds the old one
            // by reference, and must stay spent.
            unset($raced);
            $raced = false;

            Event::listen('eloquent.creating: '.ComponentMount::class, function () use (&$raced, $version, $rival, $rivalPath, $rivalPrimary): void {
                if ($raced) {
                    return;
                }

                $raced = true;

                (new ComponentMount)->forceFill([
                    'id' => Uuid::v7(),
                    'organisation_id' => $version->organisation_id,
                    'project_version_id' => $version->id,
                    'component_id' => $rival->id,
                    'mount_path' => $rivalPath,
                    'selector_kind' => 'latest_success',
                    'is_required' => true,
                    'is_primary' => $rivalPrimary,
                    'shadowing_override' => false,
                    'min_access_snapshot' => 'public',
                ])->save();
            });

            try {
                $this->mounts->attach($version, $component);
                $this->fail($case.' was not refused');
            } catch (CompositionRefused $refused) {
                $this->assertTrue($raced, $case);
                $this->assertSame($rejection, $refused->rejection, $case);
                $this->assertSame('refused by the database index', $refused->detail, $case);
            }
        }
    }

    /**
     * Each audit entry for one action on one subject, as its actor type and
     * its payload with the keys in order.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private function auditOf(string $action, string $subjectId): array
    {
        $entries = [];

        foreach (DB::table('audit_events')->where('action', $action)->where('subject_id', $subjectId)->get() as $row) {
            $payload = json_decode((string) $row->payload, true);
            $payload = is_array($payload) ? $payload : [];
            ksort($payload);
            $entries[] = [(string) $row->actor_type, $payload];
        }

        return $entries;
    }

    private function makeComponent(AccessLevel $minAccess, ?string $ownerTeamId = null): Component
    {
        return $this->components->register(
            organisationId: $this->organisation->id,
            key: 'c-'.bin2hex(random_bytes(4)),
            name: 'Component',
            minAccess: $minAccess,
            ownerTeamId: $ownerTeamId,
        );
    }

    private function version(AccessLevel $projectVisibility, AccessLevel $versionVisibility): ProjectVersion
    {
        $project = Project::query()->create([
            'slug' => 'p-'.bin2hex(random_bytes(4)),
            'name' => 'Project',
            'visibility' => $projectVisibility->value,
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => $versionVisibility->value,
        ])->save();

        return $version;
    }

    private function team(string $name): Team
    {
        $team = new Team;
        $team->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'name' => $name,
            'slug' => strtolower($name).'-'.bin2hex(random_bytes(3)),
        ])->save();

        return $team;
    }

    private function userIn(Team $team): User
    {
        $user = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);

        $member = new TeamMember;
        $member->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'team_id' => $team->id,
            'user_id' => $user->id,
        ])->save();

        return $user;
    }
}
