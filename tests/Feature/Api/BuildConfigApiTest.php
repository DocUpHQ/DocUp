<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Automation\AutomationAction;
use App\Builds\ComponentEnvironment;
use App\Builds\ComponentVariables;
use App\Builds\Stage;
use App\Credentials\EnvelopeCipher;
use App\Models\BuildSchedule;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §8.19.1's build-shaped floor: §8.5.25's environment variables, §8.6.8's
 * automation rules and §8.5.4's schedules.
 *
 * 🛑 **The variable tests are about a secret that must not come back and a
 * secret that must still work.** Those pull in opposite directions, which is
 * why both are here: a presenter that returned nothing at all would pass the
 * first on its own, and a write path that sealed against the wrong AAD would
 * pass it too — and fail at build time, hours later, with a message about
 * authenticated decryption.
 */
final class BuildConfigApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'buildcfg-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------------- variables

    /**
     * 🛑 §8.5.25: "never returned by any API or UI" — including by the request
     * that set it, and including its length.
     */
    public function test_a_secret_variable_never_comes_back(): void
    {
        [, $token, $component] = $this->componentOf();

        $written = $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/INDEX_TOKEN', [
                'value' => 'npm_s3cr3t_value_nobody_should_see',
                'public' => false,
            ])
            ->assertOk()
            ->json('data');

        $this->assertIsArray($written);
        $this->assertArrayNotHasKey('value', $written);
        $this->assertTrue($written['has_value']);
        $this->assertFalse($written['public']);

        $listing = $this->withToken($token)
            ->getJson('/api/v3/components/'.$component.'/variables')
            ->assertOk();

        $this->assertStringNotContainsString(
            'npm_s3cr3t_value_nobody_should_see',
            (string) $listing->getContent(),
        );

        $listed = $listing->json('data');
        $this->assertIsArray($listed);

        $secret = null;

        foreach ($listed as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === 'INDEX_TOKEN') {
                $secret = $entry;
            }
        }

        $this->assertIsArray($secret, 'the secret variable is listed');

        /*
         * 🛑 The published key set, asserted whole rather than name by name.
         * A presenter that later gains `value`, `value_bytes`, `length` or
         * `ciphertext` fails here without anyone having remembered to forbid
         * that particular name — which is the only kind of assertion that
         * survives the next person to edit the presenter.
         */
        $this->assertSame(
            ['id', 'component_id', 'name', 'public', 'has_value', 'created_at', 'updated_at'],
            array_keys($secret),
        );

        /*
         * Nor the length of it, in any published field. The first spelling of
         * this was `assertStringNotContainsString('33', $body)`, which is a
         * coincidence detector rather than a test: the body carries canonical
         * UUIDs, 32 hex characters each, so `33` turns up in one often enough
         * to fail a run at random — and a flaky 🛑 test is worse than none,
         * because the next real failure gets dismissed as flake.
         */
        $length = strlen('npm_s3cr3t_value_nobody_should_see');

        foreach ($secret as $key => $value) {
            $this->assertNotSame($length, $value, $key.' publishes the secret length');
            $this->assertNotSame((string) $length, $value, $key.' publishes the secret length');
        }

        // A public one is published, because that is what public means: it is
        // in §8.5.19's fragment digest and therefore in the content key.
        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/INDEX_HOST', [
                'value' => 'packages.example.test',
                'public' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.value', 'packages.example.test');
    }

    /**
     * 🛑 Every field is accepted at its permitted maximum and refused past it,
     * rather than accepted and then refused by MySQL as a 500 with no field
     * named (RM-781, B35-7). A variable of 4,096 quotation marks is the worst
     * case for its sealed form: each is two characters once escaped, and the
     * 4,096-byte column refused it.
     */
    public function test_each_field_holds_its_permitted_maximum(): void
    {
        [, $token, $component] = $this->componentOf();

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/KEY_FILE', ['value' => str_repeat('"', 4096), 'public' => false])
            ->assertOk();

        $this->withToken($token)->postJson('/api/v3/projects', ['slug' => 'long', 'name' => 'Long', 'description' => str_repeat('d', 500)])->assertCreated();
        $this->withToken($token)->postJson('/api/v3/projects', ['slug' => 'longer', 'name' => 'Longer', 'description' => str_repeat('d', 501)])->assertStatus(422);

        $this->withToken($token)->postJson('/api/v3/projects/long/versions', ['slug' => 'v1', 'language' => 'zh-hans'])->assertStatus(422);
        $this->withToken($token)->postJson('/api/v3/components/'.$component.'/sources', ['repository' => Uuid::toText(Uuid::v7()), 'source_path' => str_repeat('p', 256)])->assertStatus(422);
    }

    /**
     * 🛑 And the build path can still open it.
     *
     * The AAD binds the row id, the organisation, the component and the name
     * ({@see EnvelopeCipher::variableAad()}), so this fails if
     * the write sealed against any of them differently — which is a failure
     * that would otherwise surface at build time.
     */
    public function test_what_the_api_sealed_is_what_the_build_path_opens(): void
    {
        [$organisation, $token, $componentId] = $this->componentOf();

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$componentId.'/variables/INDEX_TOKEN', [
                'value' => 'npm_s3cr3t',
                'public' => false,
            ])
            ->assertOk();

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$componentId.'/variables/INDEX_HOST', [
                'value' => 'packages.example.test',
                'public' => true,
            ])
            ->assertOk();

        $this->context->for($organisation->id);

        $component = Component::query()->whereKey(Uuid::toBytes($componentId))->firstOrFail();

        $environment = ComponentEnvironment::forComponent($component, fromFork: false);

        $this->assertSame(['INDEX_HOST' => 'packages.example.test'], $environment->public);
        $this->assertSame('npm_s3cr3t', $environment->secret['INDEX_TOKEN']->reveal());

        // §8.5.19: a build given a secret may not cache its fragment.
        $this->assertTrue($environment->makesFragmentUncacheable());

        $this->assertSame(
            ['INDEX_HOST' => 'packages.example.test', 'INDEX_TOKEN' => 'npm_s3cr3t'],
            $environment->forStage(Stage::Build),
        );

        // 🛑 §8.5.10: a fork build receives nothing, public flag or not.
        $fork = ComponentEnvironment::forComponent($component, fromFork: true);

        $this->assertSame([], $fork->public);
        $this->assertSame([], $fork->secret);

        $this->context->forget();
    }

    /**
     * 🛑 A visibility flip with no value would publish a secret the request
     * never mentioned, into §8.5.19's digest and out of §8.5.21's redaction.
     */
    public function test_a_visibility_flip_without_the_value_is_refused(): void
    {
        [, $token, $component] = $this->componentOf();

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/INDEX_TOKEN', [
                'value' => 'npm_s3cr3t',
                'public' => false,
            ])
            ->assertOk();

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/INDEX_TOKEN', ['public' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'variable.visibility_change_needs_value');

        // Re-asserting the same visibility without a value is not a flip.
        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/INDEX_TOKEN', ['public' => false])
            ->assertOk()
            ->assertJsonPath('data.has_value', true);

        // With the value supplied, the operator has said what they publish.
        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/INDEX_TOKEN', [
                'value' => 'packages.example.test',
                'public' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.value', 'packages.example.test');
    }

    /** 🛑 §8.5.12's egress proxy is configured by environment variable. */
    public function test_a_name_the_sandbox_owns_is_refused(): void
    {
        [, $token, $component] = $this->componentOf();

        foreach (['DOCUP_PROXY_IP', 'DOCUP_ANYTHING_AT_ALL'] as $name) {
            $this->withToken($token)
                ->putJson('/api/v3/components/'.$component.'/variables/'.$name, [
                    'value' => '127.0.0.1',
                    'public' => true,
                ])
                ->assertStatus(422)
                ->assertJsonPath('error', 'variable.name_reserved');
        }

        foreach (ComponentVariables::RESERVED as $name) {
            $this->withToken($token)
                ->putJson('/api/v3/components/'.$component.'/variables/'.$name, [
                    'value' => '/tmp/evil',
                    'public' => true,
                ])
                ->assertStatus(422)
                ->assertJsonPath('error', 'variable.name_reserved');
        }

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/9LIVES', [
                'value' => 'x',
                'public' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'variable.name_unusable');
    }

    /** §8.5.25's configurable caps, with the limits published beside the list. */
    public function test_the_caps_are_enforced_and_published(): void
    {
        [, $token, $component] = $this->componentOf();

        $this->withToken($token)
            ->getJson('/api/v3/components/'.$component.'/variables')
            ->assertOk()
            ->assertJsonPath('limits.max_value_bytes', 4096)
            ->assertJsonPath('limits.max_per_component', 100);

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/BIG', [
                'value' => str_repeat('x', 4097),
                'public' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'variable.value_too_large');

        // RM-568: a value on two lines is refused when it is set, not by every build.
        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/KEY', [
                'value' => "-----BEGIN KEY-----\nabc\n-----END KEY-----",
                'public' => false,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'variable.value_has_line_break');

        config(['builds.variables.max_per_component' => 1]);

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/FIRST', ['value' => 'a', 'public' => true])
            ->assertOk();

        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/SECOND', ['value' => 'b', 'public' => true])
            ->assertStatus(422)
            ->assertJsonPath('error', 'variable.too_many');

        // 🛑 Replacing an existing one is never refused for the count: the
        // budget is computed over the OTHER variables plus this one.
        $this->withToken($token)
            ->putJson('/api/v3/components/'.$component.'/variables/FIRST', ['value' => 'c', 'public' => true])
            ->assertOk()
            ->assertJsonPath('data.value', 'c');
    }

    // --------------------------------------------------------- automation

    /**
     * 🛑 §8.6.8's action/trigger matrix, enforced on write.
     *
     * {@see AutomationAction::isValidFor()} says why: a rule
     * that silently never fires is worse than one refused at creation.
     */
    public function test_an_action_its_trigger_cannot_take_is_refused(): void
    {
        [, $token, , $project] = $this->componentOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/automation-rules', [
                'label' => 'tidy up',
                'trigger' => 'version_created',
                'action' => 'delete_version',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'automation.action_not_valid_for_trigger');

        $rule = $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/automation-rules', [
                'label' => 'tidy up',
                'trigger' => 'version_disappeared',
                'action' => 'delete_version',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($rule);

        // 🛑 And moving the trigger afterwards is the same invalid rule.
        $this->withToken($token)
            ->patchJson('/api/v3/projects/'.$project.'/automation-rules/'.$rule['id'], [
                'trigger' => 'version_created',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'automation.action_not_valid_for_trigger');

        $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project.'/automation-rules')
            ->assertOk()
            ->assertJsonPath('actions_by_trigger.version_disappeared', fn (array $actions): bool => in_array('delete_version', $actions, true))
            ->assertJsonPath('actions_by_trigger.version_created', fn (array $actions): bool => ! in_array('delete_version', $actions, true));
    }

    /**
     * 🛑 RM-616 (§8.6.8): rules added without a position go after the last,
     * and a taken position is refused by name. Every rule after the first
     * defaulted to position 0 and failed with a 500.
     */
    public function test_rules_without_a_position_line_up_and_a_taken_one_is_refused(): void
    {
        [, $token, , $project] = $this->componentOf();
        $rules = '/api/v3/projects/'.$project.'/automation-rules';

        $first = $this->withToken($token)->postJson($rules, ['label' => 'one', 'trigger' => 'version_created', 'action' => 'hide'])->assertCreated()->json('data');
        $second = $this->withToken($token)->postJson($rules, ['label' => 'two', 'trigger' => 'version_created', 'action' => 'hide'])->assertCreated()->json('data');

        $this->assertIsArray($first);
        $this->assertIsArray($second);
        $this->assertGreaterThan($first['position'], $second['position'], '🛑 the second rule did not go after the first');

        $this->withToken($token)
            ->patchJson($rules.'/'.$second['id'], ['position' => $first['position']])
            ->assertStatus(422)
            ->assertJsonPath('error', 'automation.position_taken');
    }

    /**
     * 🛑 §12.2 (RM-463), abuse corpus `authz-040`: a rule does nothing its author
     * could not do by hand.
     *
     * On creation, on turning an existing rule into one, and on any other change to
     * one that is already there: widening its pattern publishes versions too.
     */
    public function test_a_rule_needs_what_its_action_needs(): void
    {
        [$organisation, $token, , $project] = $this->componentOf();
        $rules = '/api/v3/projects/'.$project.'/automation-rules';
        $refused = (int) AbuseCorpus::expect('authz-040');

        $harmless = $this->withToken($token)
            ->postJson($rules, ['label' => 'x', 'trigger' => 'version_created', 'action' => 'hide'])
            ->assertCreated()
            ->json('data.id');

        foreach (['make_public' => Capability::ProjectVisibilityUpdate, 'make_private' => Capability::ProjectVisibilityUpdate, 'build' => Capability::ProjectVersionPublish] as $action => $needed) {
            $rule = ['label' => $action, 'trigger' => 'version_created', 'action' => $action, 'position' => 5];
            $able = $this->mintFor($organisation, [$needed]);

            $this->withToken($token)->postJson($rules, $rule)->assertStatus($refused)->assertJsonPath('error', 'forbidden');
            $this->withToken($token)->patchJson($rules.'/'.$harmless, ['action' => $action])->assertStatus($refused);

            $made = $this->withToken($able)->postJson($rules, $rule)->assertCreated()->json('data.id');
            $this->withToken($token)->patchJson($rules.'/'.$made, ['ref_pattern' => '.*'])->assertStatus($refused);
            $this->withToken($able)->patchJson($rules.'/'.$made, ['ref_pattern' => '^v'])->assertOk();
            $this->withToken($token)->deleteJson($rules.'/'.$made)->assertNoContent();
        }

        // The token still says so, and the person behind it may not any more.
        $able = $this->mintFor($organisation, [Capability::ProjectVisibilityUpdate]);
        DB::table('role_assignments')->where('subject_id', $this->operator->id)->update([
            'organisation_id' => $organisation->id,
            'scope_type' => 'project',
            'scope_id' => DB::table('projects')->where('organisation_id', $organisation->id)->where('slug', $project)->value('id'),
            'role' => Role::ProjectMaintainer->value,
        ]);
        $this->withToken($able)
            ->postJson($rules, ['label' => 'x', 'trigger' => 'version_created', 'action' => 'make_public', 'position' => 6])
            ->assertStatus($refused);
    }

    /**
     * 🛑 A filter that will not compile is an exception inside version sync,
     * which runs with no operator present.
     */
    public function test_a_pattern_the_engine_will_not_run_is_refused_at_the_write(): void
    {
        [, $token, , $project] = $this->componentOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/automation-rules', [
                'label' => 'releases',
                'trigger' => 'version_created',
                'action' => 'activate',
                'ref_pattern' => 'v(1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'automation.pattern_unsafe');

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/automation-rules', [
                'label' => 'docs only',
                'trigger' => 'version_created',
                'action' => 'activate',
                'path_globs' => ['/etc/passwd'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'automation.path_glob_unusable');

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/automation-rules', [
                'label' => 'releases',
                'trigger' => 'version_created',
                'action' => 'activate',
                'ref_pattern' => '^v[0-9]+\.[0-9]+$',
                'path_globs' => ['docs/**'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.ref_pattern', '^v[0-9]+\.[0-9]+$');
    }

    // ---------------------------------------------------------- schedules

    /**
     * 🛑 `next_run_at` is computed at the write, in the schedule's own zone.
     *
     * A row created without one is never selected by the scheduler, so the
     * schedule an operator configured would simply not exist.
     */
    public function test_a_schedule_is_given_its_next_run_in_its_own_zone(): void
    {
        [$organisation, $token, , $project] = $this->componentOf();

        $this->travelTo('2026-06-15 08:30:00');

        $schedule = $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/schedules', [
                'cron_expression' => '0 9 * * *',
                'timezone' => 'Europe/London',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($schedule);
        $this->assertSame('Europe/London', $schedule['timezone']);
        $this->assertIsString($schedule['next_run_at']);

        /*
         * 09:00 Europe/London in June is 08:00 UTC — which is in the PAST
         * relative to the 08:30 UTC we travelled to, so the next occurrence is
         * tomorrow. That is the DST semantics §8.5.4 asks to be stated: the
         * same expression in January would have fired at 09:00 UTC today.
         */
        $this->context->for($organisation->id);

        $row = BuildSchedule::query()->whereKey(Uuid::toBytes((string) $schedule['id']))->firstOrFail();

        $this->assertNotNull($row->next_run_at);
        $this->assertSame('2026-06-16 08:00', $row->next_run_at->utc()->format('Y-m-d H:i'));

        $this->context->forget();

        // 🛑 An unrelated edit must not move it: disabling and re-enabling at
        // 08:59 would otherwise lose the 09:00 build.
        $this->withToken($token)
            ->patchJson('/api/v3/projects/'.$project.'/schedules/'.$schedule['id'], ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.next_run_at', $schedule['next_run_at']);

        // Changing the expression does move it.
        $moved = $this->withToken($token)
            ->patchJson('/api/v3/projects/'.$project.'/schedules/'.$schedule['id'], [
                'cron_expression' => '30 23 * * *',
            ])
            ->assertOk()
            ->json('data.next_run_at');

        $this->assertNotSame($schedule['next_run_at'], $moved);
    }

    public function test_a_cron_expression_and_a_zone_are_both_refused_when_unusable(): void
    {
        [, $token, , $project] = $this->componentOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/schedules', [
                'cron_expression' => 'every tuesday',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'schedule.cron_expression_unusable');

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/schedules', [
                'cron_expression' => '0 9 * * *',
                'timezone' => 'BST',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'schedule.timezone_unknown');
    }

    // ---------------------------------------------------------- fixtures

    /**
     * An organisation, a token, a component identifier and a project slug.
     *
     * @return array{0: Organisation, 1: string, 2: string, 3: string}
     */
    private function componentOf(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'buildcfg-'.bin2hex(random_bytes(4)),
            'name' => 'Build Config Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();

        $token = $this->mintFor($organisation);

        $component = $this->withToken($token)
            ->postJson('/api/v3/components', ['key' => 'guide', 'name' => 'Guide'])
            ->assertCreated()
            ->json('data.id');

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'widget', 'name' => 'Widget'])
            ->assertCreated()
            ->json('data.slug');

        return [$organisation, $token, (string) $component, (string) $project];
    }

    /** @param  list<Capability>  $also */
    private function mintFor(Organisation $organisation, array $also = []): string
    {
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'buildcfg-'.bin2hex(random_bytes(3)),
            capabilities: [
                Capability::OrganisationView,
                Capability::OrganisationComponentManage,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
                ...$also,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
