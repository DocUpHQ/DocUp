<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\Log\BuildLogAppended;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * §8.5.22's WebSocket profile: optional, and a second transport rather
 * than a second contract.
 *
 * > "Polling MUST be the default and the only thing in the core compose
 * > file; WebSocket streaming MUST be an optional profile."
 *
 * 🛑 **What is asserted here is the SHAPE, not a running server.** The
 * core profile ships no WebSocket server and this suite does not stand
 * one up — doing so would make every test depend on the thing §19/22
 * specifically keeps out of the core. What can be checked, and what
 * actually goes wrong, is whether the profile has leaked into the core
 * file and whether the socket could ever carry more than the poll does.
 */
final class BuildLogBroadcastTest extends TestCase
{
    use DatabaseTransactions;

    /** 🛑 "...the only thing in the core compose file." */
    public function test_the_core_compose_file_contains_no_websocket_service(): void
    {
        /** @var array<string, mixed> $core */
        $core = Yaml::parseFile(base_path('compose.yaml'));

        /** @var array<string, mixed> $services */
        $services = is_array($core['services'] ?? null) ? $core['services'] : [];

        $this->assertArrayNotHasKey('websocket', $services);

        $raw = (string) file_get_contents(base_path('compose.yaml'));

        foreach (['reverb', 'REVERB', 'BROADCAST_CONNECTION', 'websocket'] as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $raw,
                'the optional WebSocket profile has leaked into the core compose file (§8.5.22)',
            );
        }
    }

    /** ...and the overlay that is the whole of the profile does exist. */
    public function test_the_optional_overlay_exists_and_declares_the_service(): void
    {
        $this->assertFileExists(base_path('compose.websocket.yaml'));

        /** @var array<string, mixed> $overlay */
        $overlay = Yaml::parseFile(base_path('compose.websocket.yaml'));

        /** @var array<string, mixed> $services */
        $services = is_array($overlay['services'] ?? null) ? $overlay['services'] : [];

        $this->assertArrayHasKey('websocket', $services);

        /*
         * 🛑 Loopback only. A WebSocket carrying build logs carries paths,
         * dependency versions and sometimes content — §8.5.22's own
         * reasoning for the per-project anonymous setting applies with
         * more force to a port.
         */
        $raw = (string) file_get_contents(base_path('compose.websocket.yaml'));
        $this->assertStringContainsString('127.0.0.1:', $raw);
    }

    /**
     * 🛑 The profile starts beside the core file with every default: no two
     * services publish the same default host port, and app and worker send
     * to the port the socket listens on. Both shared 8080, so the socket
     * could not start, and moving it moved the port they sent to as well
     * (RM-778, B43-6).
     */
    public function test_the_overlay_starts_beside_the_core_file_and_is_sent_to_where_it_listens(): void
    {
        $published = [];

        // Every compose file, because they are combined in any order: the dev
        // overlay's phpMyAdmin already held 8081.
        foreach (array_map('basename', glob(base_path('compose*.yaml')) ?: []) as $file) {
            /** @var array{services?: array<string, array<string, mixed>>} $compose */
            $compose = Yaml::parseFile(base_path($file), Yaml::PARSE_CUSTOM_TAGS);

            foreach ($compose['services'] ?? [] as $service => $definition) {
                foreach ((array) ($definition['ports'] ?? []) as $port) {
                    // The host side: a default inside ${NAME:-port}, or a literal.
                    $host = preg_match('/\$\{[A-Z_]+:-(\d+)\}:\d+$/', (string) $port, $m) === 1 ? $m[1] : (string) preg_replace('/:\d+$/', '', (string) $port);
                    $published[$host][] = "{$file} {$service}";
                }
            }
        }

        $shared = array_filter($published, static fn (array $services): bool => count($services) > 1);
        $this->assertSame([], $shared, 'two services publish one default host port, and the second does not start');

        /** @var array{services: array<string, array{environment?: array<string, string>, command?: list<string>}>} $overlay */
        $overlay = Yaml::parseFile(base_path('compose.websocket.yaml'));
        $this->assertContains('--port=8080', $overlay['services']['websocket']['command'] ?? []);
        $this->assertArrayHasKey('healthcheck', $overlay['services']['websocket']);

        foreach (['app', 'worker'] as $sender) {
            $this->assertSame('8080', $overlay['services'][$sender]['environment']['REVERB_PORT'] ?? null, "{$sender} sends to the port the socket listens on");
        }
    }

    /** 🛑 Broadcasting is off unless an operator turns it on. */
    public function test_broadcasting_defaults_to_null(): void
    {
        $this->assertSame('null', (string) config('broadcasting.connections.null.driver'));

        $fresh = require base_path('config/broadcasting.php');

        $this->assertSame('null', $fresh['default'], 'the shipped default must broadcast nothing');

        /*
         * 🛑 And it survives the trap: `BROADCAST_CONNECTION=null` in an
         * environment file is parsed as PHP null, so a plain default
         * argument would be skipped and Laravel would fail to resolve any
         * connection at all.
         */
        $this->assertSame('null', (string) config('broadcasting.default'));
    }

    /**
     * 🛑 Under the `null` connection a build queues nothing. The event was
     * queued every tick to send nothing, about 9,000 jobs in half an hour of
     * steady output; with WebSockets on, it is sent at once rather than after
     * the build that occupies the worker (RM-791, B13-19).
     */
    public function test_a_log_tick_queues_nothing_and_sends_at_once(): void
    {
        Queue::fake();

        BuildLogAppended::dispatch(str_repeat('a', 32), 2, false);

        Queue::assertNothingPushed();
        $this->assertFalse((new BuildLogAppended(str_repeat('a', 32), 2, false))->broadcastWhen());

        config(['broadcasting.default' => 'reverb']);
        $this->assertTrue((new BuildLogAppended(str_repeat('a', 32), 2, false))->broadcastWhen());
        $this->assertInstanceOf(ShouldBroadcastNow::class, new BuildLogAppended(str_repeat('a', 32), 2, false));
    }

    /**
     * 🛑 The event carries a CURSOR, never a line.
     *
     * This is what makes "one contract, both transports" true. A payload
     * containing the log text would be a second serialisation that could
     * disagree with the endpoint's — and the one that disagreed would be
     * the untested one, because polling is what the suite exercises.
     */
    public function test_the_broadcast_payload_is_a_cursor_and_nothing_else(): void
    {
        $event = new BuildLogAppended(str_repeat('a', 32), 42, false);

        $this->assertSame(['next' => 42, 'complete' => false], $event->broadcastWith());
        $this->assertSame('log.appended', $event->broadcastAs());
    }

    /** 🛑 And a private channel, so the socket is an authorisation boundary. */
    public function test_the_channel_is_private_and_named_for_the_build(): void
    {
        $build = str_repeat('b', 32);
        $channel = (new BuildLogAppended($build, 1, true))->broadcastOn();

        $this->assertInstanceOf(PrivateChannel::class, $channel);
        $this->assertSame('private-builds.'.$build, $channel->name);
    }

    /**
     * 🛑 The channel authorisation exists at all.
     *
     * A private channel with no registered callback is one Laravel
     * refuses — which looks identical to a channel nobody secured, right
     * up until an operator enables the profile and it does not work. The
     * callback is registered from `bootstrap/app.php` whether or not a
     * broadcaster is configured, for exactly that reason.
     */
    /**
     * 🛑 §8.5.22: the channel's own callback, called as Laravel calls it
     * (RM-762, B54-5). Reading the file for strings passed a callback that
     * returned true early, negated the answer or checked the wrong
     * organisation.
     */
    public function test_only_somebody_who_may_view_the_project_may_listen(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $organisation = Organisation::query()->create(['name' => 'Logs Co', 'slug' => 'logs-'.bin2hex(random_bytes(4))]);
        $elsewhere = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'other-'.bin2hex(random_bytes(4))]);
        $context->for($organisation->id);

        $project = Project::query()->create(['slug' => 'logs-'.bin2hex(random_bytes(3)), 'name' => 'Docs', 'visibility' => 'members']);
        $sibling = Project::query()->create(['slug' => 'sibling-'.bin2hex(random_bytes(3)), 'name' => 'Sibling', 'visibility' => 'members']);
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $organisation->id, 'project_id' => $project->id,
            'slug' => 'latest', 'kind' => 'channel', 'language' => 'en', 'visibility' => 'members',
        ])->save();

        $component = Component::query()->create(['key' => 'part-'.bin2hex(random_bytes(3)), 'name' => 'Part', 'min_access' => 'public']);
        $build = new Build;
        $build->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'content_key' => hash('sha256', random_bytes(16)),
            'state' => 'running',
            'started_at' => now(),
        ])->save();
        $context->forget();

        $member = $this->holder(Role::OrgMember, $organisation->id, 'organisation', $organisation->id);
        $projectReader = $this->holder(Role::ProjectReader, $organisation->id, 'project', $project->id);
        $siblingReader = $this->holder(Role::ProjectReader, $organisation->id, 'project', $sibling->id);
        $outsider = $this->holder(Role::OrgAdmin, $elsewhere->id, 'organisation', $elsewhere->id);

        $authorise = Broadcast::getChannels()['builds.{buildHex}'] ?? null;
        $this->assertIsCallable($authorise, 'the build-log channel has no callback');

        $hex = bin2hex($build->id);

        $this->assertTrue($authorise($member, $hex), 'a member of the organisation may listen');
        $this->assertTrue($authorise($projectReader, $hex), 'a project-scoped role counts');
        $this->assertFalse($authorise($siblingReader, $hex), 'a role on another project does not');
        $this->assertFalse($authorise($outsider, $hex), 'an administrator of another organisation may not');
        $this->assertFalse($authorise($member, str_repeat('0', 32)), 'a build that does not exist');
        $this->assertFalse($authorise($member, 'not-hex'), 'a malformed identifier');
    }

    private function holder(Role $role, string $organisationId, string $scopeType, string $scopeId): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisationId,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_the_channel_authorisation_is_registered(): void
    {
        $channels = (string) file_get_contents(base_path('routes/channels.php'));

        $this->assertStringContainsString("Broadcast::channel('builds.{buildHex}'", $channels);
        $this->assertStringContainsString('Capability::ProjectView', $channels);
        $this->assertStringContainsString(
            'channels:',
            (string) file_get_contents(base_path('bootstrap/app.php')),
            'the channel file is not registered, so every private channel is refused',
        );
    }
}
