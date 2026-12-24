<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Domains\Domains;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The project's Access screen (RM-2 C-01, RM-22 O-01): the
 * dashboard's way to configure bindings, the reader policy and share links,
 * onto the same services as the API and the CLI.
 *
 * What these prove is that the screen refuses what the services refuse and
 * says why — the reason code reaches the operator — and that the two §8.12.19
 * promises the page itself makes hold: the zero-rule banner is shown whenever
 * the policy has no rules, and a share-link secret is shown exactly once.
 * The browser walk against Keycloak is CI's (deploy/verify-oidc.sh).
 */
final class AccessScreenTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Access Screen Co',
            'slug' => 'screen-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create([
            'slug' => 'screen-'.bin2hex(random_bytes(3)),
            'name' => 'Screen Demo',
            'visibility' => 'members',
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_the_screen_shows_the_projects_access_and_never_a_secret(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);
        $canary = 'canary-'.bin2hex(random_bytes(8));

        $this->as($admin)->post($this->url('/bindings'), [
            'type' => 'oidc',
            'name' => 'staff',
            'issuer' => 'https://idp.example.test/realms/staff',
            'client_id' => 'docup',
            'client_secret' => $canary,
            'provisioning' => 'create_reader',
        ])->assertSessionHasNoErrors();

        $page = $this->as($admin)->get($this->url())->assertOk();
        $this->assertStringNotContainsString($canary, (string) $page->getContent(), '🛑 a binding secret never reaches the page');

        $page->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->component('Projects/Access')
            ->where('bindings.0.name', 'staff')
            ->where('bindings.0.state', 'draft')
            ->where('bindings.0.has_secrets', true)
            ->where('policy', null));
    }

    /** 🛑 404, not 403, for someone who may not configure access — as every project page. */
    public function test_a_person_without_the_visibility_capability_gets_not_found(): void
    {
        $this->as($this->userWithRole(Role::OrgMember))->get($this->url())->assertNotFound();
        $this->as($this->userWithRole(Role::OrgMember))->post($this->url('/policy'))->assertNotFound();
        $this->assertSame(0, DB::table('reader_policies')->where('project_id', $this->project->id)->count());
    }

    /** 🛑 §8.12.19: no `active` without the human test login, and the reason reaches the operator. */
    public function test_activation_without_a_test_login_is_refused_with_its_reason(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);
        $binding = $this->bindingFor($admin, 'shared_link', 'auditors');

        $this->as($admin)->patch($this->url('/bindings/'.$binding), ['state' => 'verifying'])->assertSessionHasNoErrors();
        $this->as($admin)->patch($this->url('/bindings/'.$binding), ['state' => 'active'])
            ->assertSessionHasErrors('binding');
        $this->assertStringStartsWith('binding.transition_not_permitted', (string) session('errors')?->first('binding'));
        $this->assertSame('verifying', DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('state'));
    }

    /**
     * 🛑 §8.12.19's red banner, and §8.12.7's satisfiability errors at the
     * form: a new policy has no rules and the page is told so; an
     * unsatisfiable rule is refused with its code and stored nowhere.
     */
    public function test_the_policy_screen_shows_the_banner_and_the_satisfiability_errors(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);

        $this->as($admin)->post($this->url('/policy'))->assertSessionHasNoErrors();
        $this->as($admin)->get($this->url())->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where('policy.rules', []));

        $this->as($admin)->post($this->url('/policy/rules'), [
            'label' => 'nobody',
            'effect' => 'allow',
            'requirement' => '{"leaf":"no-such-leaf"}',
        ])->assertSessionHasErrors('rule');
        $this->assertStringStartsWith('requirement.malformed', (string) session('errors')?->first('rule'));

        $this->as($admin)->post($this->url('/policy/rules'), [
            'label' => 'everyone',
            'effect' => 'allow',
            'requirement' => '{"leaf":"public"}',
        ])->assertSessionHasNoErrors();

        $this->as($admin)->get($this->url())->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->has('policy.rules', 1)
            ->where('policy.rules.0.label', 'everyone'));
    }

    /** 🛑 §8.12.16: a share link needs an expiry, and its secret is shown exactly once. */
    public function test_a_share_link_secret_is_shown_once_and_the_link_can_be_revoked(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);
        $binding = $this->bindingFor($admin, 'shared_link', 'auditors');

        $this->as($admin)->post($this->url('/share-links'), [
            'binding_id' => $binding,
            'kind' => 'shared_link',
            'label' => 'forever',
        ])->assertSessionHasErrors('share');
        $this->assertStringStartsWith('credential.share_link_needs_expiry', (string) session('errors')?->first('share'));

        $this->as($admin)->post($this->url('/share-links'), [
            'binding_id' => $binding,
            'kind' => 'shared_link',
            'label' => 'for the auditors',
            'expires_at' => now()->addWeek()->toDateTimeString(),
        ])->assertSessionHasNoErrors();

        $first = $this->as($admin)->get($this->url());
        // RM-694 (§8.13.6): flash data, which Inertia keeps out of history; never a prop.
        $this->assertArrayNotHasKey('issuedSecret', $first->viewData('page')['props']);
        $secret = $first->viewData('page')['flash']['issuedSecret']['secret'] ?? null;
        $this->assertIsString($secret);
        $this->assertStringStartsWith('docup_link', $secret);

        $this->as($admin)->get($this->url())->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->missingFlash('issuedSecret')
            ->where('shareLinks.0.label', 'for the auditors'));

        $link = (string) DB::table('reader_credentials')->where('project_id', $this->project->id)->value('id');
        $this->as($admin)->delete($this->url('/share-links/'.Uuid::toText($link)))->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('reader_credentials')->where('id', $link)->value('revoked_at'));
    }

    /** 🛑 §8.13.5: an access write outside the step-up window is sent to confirm, and writes nothing. */
    public function test_an_access_write_needs_a_recent_confirmation(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);

        $this->actingAs($admin)
            ->withSession([...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHour()->getTimestamp()])
            ->post($this->url('/policy'))
            ->assertRedirect();

        $this->assertSame(0, DB::table('reader_policies')->where('project_id', $this->project->id)->count());
    }

    /**
     * 🛑 §8.10.20 (RM-229): a policy that would close one project on a shared
     * hostname is refused with its reason, not a 500, and nothing is stored.
     */
    public function test_a_policy_that_would_split_a_shared_hostname_is_refused_with_its_reason(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);
        $this->project->forceFill(['visibility' => 'public'])->save();
        $neighbour = Project::query()->create([
            'slug' => 'neighbour-'.bin2hex(random_bytes(3)),
            'name' => 'Neighbour',
            'visibility' => 'public',
        ]);
        foreach ([$this->project, $neighbour] as $project) {
            // The kernel is asked per version; a project with none has no level to compare.
            (new ProjectVersion)->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $this->organisation->id,
                'project_id' => $project->id,
                'slug' => 'v1',
                'kind' => 'channel',
                'language' => 'en',
                'active' => true,
                'listed' => true,
                'published' => false,
                'visibility' => 'public',
            ])->save();
        }
        $domains = app(Domains::class);
        $domain = $domains->add($this->organisation->id, 'shared-'.bin2hex(random_bytes(4)).'.example');
        $domains->mount($domain, $neighbour);
        $domains->mount($domain, $this->project, 'screen');

        $this->as($admin)->post($this->url('/policy'))->assertRedirect()->assertSessionHasErrors('policy');

        $error = (string) session('errors')?->first('policy');
        $this->assertStringStartsWith('domain.shared_origin_exposure_mismatch: ', $error);
        $this->assertStringContainsString($domain->host, $error);

        $this->assertNull(app(ReaderPolicies::class)->policyRow($this->project));
    }

    /**
     * 🛑 RM-370: a password binding made on the screen has its password, kept
     * only as a hash. The form had no field for one, so the binding it made
     * let nobody in.
     */
    public function test_a_password_binding_made_on_the_screen_keeps_its_password_as_a_hash(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);

        $this->as($admin)->post($this->url('/bindings'), [
            'type' => 'password',
            'name' => 'handbook',
            'password' => 'Reading-Room-42',
            'password_confirmation' => 'Reading-Room-42',
        ])->assertSessionHasNoErrors();

        $hash = $this->passwordHashOf('handbook');
        $this->assertNotSame('Reading-Room-42', $hash);
        $this->assertTrue(Hash::check('Reading-Room-42', $hash));
    }

    /**
     * RM-370: the shared password follows the dashboard's policy, length and
     * the four character types only, and nothing is created when it does not.
     *
     * @param  array<string, string>  $fields
     */
    #[DataProvider('refusedPasswords')]
    public function test_a_password_binding_needs_a_password_that_meets_the_policy(array $fields): void
    {
        $this->as($this->userWithRole(Role::OrgAdmin))
            ->post($this->url('/bindings'), ['type' => 'password', 'name' => 'refused', ...$fields])
            ->assertSessionHasErrors('password');

        $this->assertSame(0, DB::table('auth_provider_bindings')->where('name', 'refused')->count());
    }

    /** @return array<string, array{array<string, string>}> */
    public static function refusedPasswords(): array
    {
        return [
            'none' => [[]],
            'too short' => [['password' => 'Ab1!xyz', 'password_confirmation' => 'Ab1!xyz']],
            'no symbol' => [['password' => 'ReadingRoom42', 'password_confirmation' => 'ReadingRoom42']],
            'not confirmed' => [['password' => 'Reading-Room-42', 'password_confirmation' => 'Reading-Room-43']],
        ];
    }

    /** RM-370: an administrator gives a password binding a new password; the old one stops working. */
    public function test_a_password_bindings_password_can_be_changed(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);
        $this->as($admin)->post($this->url('/bindings'), [
            'type' => 'password',
            'name' => 'handbook',
            'password' => 'Reading-Room-42',
            'password_confirmation' => 'Reading-Room-42',
        ])->assertSessionHasNoErrors();
        $id = Uuid::toText((string) DB::table('auth_provider_bindings')->where('name', 'handbook')->value('id'));

        $this->as($admin)->put($this->url('/bindings/'.$id.'/password'), [
            'password' => 'New-Reading-Room-7',
            'password_confirmation' => 'New-Reading-Room-7',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'binding-password-changed');

        $hash = $this->passwordHashOf('handbook');
        $this->assertTrue(Hash::check('New-Reading-Room-7', $hash));
        $this->assertFalse(Hash::check('Reading-Room-42', $hash));
        $this->assertSame(
            'password_hash',
            DB::table('audit_events')->where('action', 'authz.binding.secrets_set')->where('subject_id', Uuid::toBytes($id))->latest('id')->value('payload->keys'),
            'the change is audited by key, never by value',
        );

        // 🛑 On the organisation's chain, which its auditor reads (RM-806, B20-9).
        $this->assertSame(
            $this->organisation->id,
            DB::table('audit_events')->where('action', 'authz.binding.secrets_set')->where('subject_id', Uuid::toBytes($id))->latest('id')->value('organisation_id'),
            'the password change was filed on the installation\'s chain',
        );
    }

    /** Only a password binding has a password to change. */
    public function test_a_binding_of_another_type_has_no_password_to_change(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);
        $binding = $this->bindingFor($admin, 'shared_link', 'auditors');

        $this->as($admin)->put($this->url('/bindings/'.$binding.'/password'), [
            'password' => 'New-Reading-Room-7',
            'password_confirmation' => 'New-Reading-Room-7',
        ])->assertNotFound();
    }

    /**
     * 🛑 RM-371: each of the OIDC driver's three modes reaches the driver
     * unchanged. The form offered `existing_only`, which the driver refused,
     * and could not offer `create_reader_and_map_groups`.
     */
    #[DataProvider('provisioningModes')]
    public function test_each_oidc_provisioning_mode_reaches_the_driver(string $mode): void
    {
        $this->as($this->userWithRole(Role::OrgAdmin))->post($this->url('/bindings'), [
            'type' => 'oidc',
            'name' => 'staff-'.$mode,
            'issuer' => 'https://idp.example.test/realms/staff',
            'client_id' => 'docup',
            'provisioning' => $mode,
        ])->assertSessionHasNoErrors();

        $config = json_decode((string) DB::table('auth_provider_bindings')->where('name', 'staff-'.$mode)->value('config'), true);
        $this->assertIsArray($config);
        $this->assertSame($mode, $config['provisioning'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function provisioningModes(): array
    {
        return [
            'disabled' => ['disabled'],
            'create_reader' => ['create_reader'],
            'create_reader_and_map_groups' => ['create_reader_and_map_groups'],
        ];
    }

    /** RM-371: a mode the driver does not know is refused at the form, not deep in the driver. */
    public function test_an_unknown_provisioning_mode_is_refused_at_the_form(): void
    {
        $this->as($this->userWithRole(Role::OrgAdmin))->post($this->url('/bindings'), [
            'type' => 'oidc',
            'name' => 'staff',
            'issuer' => 'https://idp.example.test/realms/staff',
            'client_id' => 'docup',
            'provisioning' => 'existing_only',
        ])->assertSessionHasErrors('provisioning');
    }

    private function passwordHashOf(string $name): string
    {
        $hash = app(Bindings::class)
            ->byId((string) DB::table('auth_provider_bindings')->where('name', $name)->value('id'))
            ?->secret('password_hash');
        $this->assertIsString($hash);

        return $hash;
    }

    private function bindingFor(User $admin, string $type, string $name): string
    {
        $this->as($admin)->post($this->url('/bindings'), ['type' => $type, 'name' => $name, 'shareable' => true])
            ->assertSessionHasNoErrors();

        return Uuid::toText((string) DB::table('auth_provider_bindings')->where('name', $name)->value('id'));
    }

    /** A signed-in request with a fresh step-up stamp, as a session that just signed in has. */
    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(SessionStamps::fresh());
    }

    private function url(string $suffix = ''): string
    {
        return '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/access'.$suffix;
    }

    private function userWithRole(Role $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
