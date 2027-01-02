<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\BuildAccess;
use App\Builds\Log\BuildLog;
use App\Credentials\SecretRedactor;
use App\Credentials\SecretRegistry;
use App\Models\ApiToken;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Projects\Projects;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §8.5.22's offset-addressed contract, over HTTP.
 *
 * > "Build logs MUST be exposed through one offset-addressed contract
 * > (`GET /api/v3/builds/{id}/log?from=<seq>`) consumable by both
 * > transports … Log access MUST be authorised by the same policy as the
 * > project, and build-log visibility for anonymous readers of public
 * > projects MUST be a per-project setting defaulting to **off**."
 *
 * 🛑 **Two readers with independent cursors is the exit criterion**, not
 * an incidental property: "a nine-minute build's log reaches two
 * browsers by byte-offset poll". A contract that worked for one reader
 * and not two would be one that kept state on the server, which is
 * exactly what offset addressing is for.
 */
final class BuildLogApiTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Build $build;

    private string $token;

    private User $holder;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('builds.log_spool', sys_get_temp_dir().'/docup-logapi-'.bin2hex(random_bytes(6)));
        SecretRegistry::flush();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Watchers',
            'slug' => 'watch-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'watch-'.bin2hex(random_bytes(3)),
            'name' => 'Watched',
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $component = Component::query()->create([
            'key' => 'watch-'.bin2hex(random_bytes(4)),
            'name' => 'Watched',
            'min_access' => 'public',
        ]);

        $this->build = new Build;
        $this->build->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'content_key' => bin2hex(random_bytes(32)),
            'state' => 'running',
            'kind' => 'full',
            'started_at' => now(),
        ])->save();

        $user = User::query()->create([
            'name' => 'Watcher',
            'email' => 'watch-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        /*
         * 🛑 The role comes first. §8.13.6 refuses to mint a token holding
         * a capability the minter does not hold — "otherwise minting is an
         * escalation primitive" — so a fixture that skipped this would be
         * testing a token nobody could have created.
         */
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->holder = $user;
        $this->token = $this->mint([Capability::ProjectView]);
    }

    protected function tearDown(): void
    {
        BuildLog::open(bin2hex($this->build->id))->delete();
        SecretRegistry::flush();

        parent::tearDown();
    }

    /** 🛑 The exit criterion: two readers, two cursors, no shared state. */
    public function test_two_readers_follow_the_same_log_independently(): void
    {
        $log = $this->log();
        $log->append('starting');
        $log->append('step one');

        // Reader A catches up.
        $a = $this->read();
        $a->assertOk();
        $this->assertSame(['starting', 'step one'], $this->texts($a->json('lines')));
        $cursorA = (int) $a->json('next');

        // Reader B arrives late and gets everything from the beginning.
        $b = $this->read();
        $this->assertSame(['starting', 'step one'], $this->texts($b->json('lines')));

        $log->append('step two');

        // A sees only what is new to A.
        $a2 = $this->read($cursorA);
        $this->assertSame(['step two'], $this->texts($a2->json('lines')));

        // B, still holding its own cursor, sees the same one line.
        $b2 = $this->read((int) $b->json('next'));
        $this->assertSame(['step two'], $this->texts($b2->json('lines')));

        // And re-sending a cursor is safe: no server-side state moved.
        $again = $this->read($cursorA);
        $this->assertSame(['step two'], $this->texts($again->json('lines')));
    }

    /**
     * 🛑 `complete` comes from the build's state, not from an empty page.
     *
     * An empty page means "nothing new yet" while a build runs and "that
     * is all there is" once it ends. A client that could not tell them
     * apart would either stop polling early or poll a finished build for
     * ever.
     */
    public function test_complete_reflects_the_build_state_not_the_page(): void
    {
        $this->log()->append('only line');

        $running = $this->read((int) $this->read()->json('next'));
        $running->assertOk();
        $this->assertSame([], $running->json('lines'));
        $this->assertFalse($running->json('complete'));

        $this->build->forceFill(['state' => 'published', 'finished_at' => now()])->save();

        $finished = $this->read();
        $this->assertTrue($finished->json('complete'));
    }

    /** §8.5.21's NDJSON form, from the same endpoint and the same cursor. */
    public function test_the_same_contract_serves_ndjson(): void
    {
        $log = $this->log();
        $log->append('one');
        $log->append('two');

        $response = $this->withToken($this->token)
            ->get('/api/v3/builds/'.bin2hex($this->build->id).'/log', ['Accept' => 'application/x-ndjson']);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/x-ndjson');
        $response->assertHeader('X-DocUp-Log-Next', '3');

        $lines = array_values(array_filter(explode("\n", (string) $response->getContent())));

        $this->assertCount(2, $lines);

        /** @var array<string, mixed> $first */
        $first = json_decode($lines[0], true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $first['seq']);
        $this->assertSame('one', $first['text']);
    }

    /** 🛑 §8.5.22: anonymous readers get nothing by default. */
    public function test_an_anonymous_reader_is_refused_by_default(): void
    {
        $this->log()->append('secret-ish paths and dependency versions');

        $this->assertFalse($this->project->anonymous_build_logs, 'the setting must default to off');

        $this->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log')->assertNotFound();
    }

    /**
     * ...and get the log once the project's owner turns the setting on,
     * through the writer the API and the project page use (RM-845).
     */
    public function test_an_anonymous_reader_is_served_when_the_project_opts_in(): void
    {
        $this->log()->append('public enough');
        app(Projects::class)->update($this->project, ['anonymous_build_logs' => true]);

        $response = $this->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log');

        $response->assertOk();
        $this->assertSame(['public enough'], $this->texts($response->json('lines')));
    }

    /**
     * 🛑 The setting widens access to a project people can already read;
     * it does not grant access to one they cannot.
     */
    public function test_the_setting_does_not_expose_a_private_project(): void
    {
        // §9.4's `buildlog-004`: 🛑 the setting WIDENS access to a project
        // people can already read; it does not grant access to one they
        // cannot. Both conditions, in that order.
        $this->assertSame('404', AbuseCorpus::expect('buildlog-004'));

        $this->log()->append('private');
        $this->project->forceFill([
            'visibility' => 'members',
            'anonymous_build_logs' => true,
        ])->save();

        $this->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log')->assertNotFound();
    }

    /**
     * 🛑 Nor to a version that is not public, in a project that is. Only the
     * project was asked, so a restricted version's build and log were
     * readable by anybody holding the build's id (RM-805, B19-6).
     */
    public function test_the_setting_does_not_expose_a_restricted_version(): void
    {
        $this->log()->append('unreleased');
        $this->project->forceFill(['anonymous_build_logs' => true])->save();
        DB::table('project_versions')->where('id', $this->build->project_version_id)->update(['visibility' => 'restricted']);

        $this->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log')->assertNotFound();
        $this->getJson('/api/v3/builds/'.bin2hex($this->build->id))->assertNotFound();
    }

    /**
     * 🛑 A WRONG credential is 401, never a silent downgrade to the
     * anonymous view.
     *
     * `api.token:optional` means "no credential is acceptable" and never
     * "a bad credential is ignored" — a caller with a revoked token who
     * was quietly shown the public view would believe they were
     * authenticated.
     */
    public function test_a_revoked_token_is_rejected_rather_than_downgraded(): void
    {
        // §9.4's `buildlog-005`: 🛑 `optional` means no credential is
        // acceptable, never that a wrong one is ignored. Falling through would
        // silently downgrade a caller who believes they are authenticated.
        $this->assertStringContainsString('401', AbuseCorpus::expect('buildlog-005'));

        $this->log()->append('anything');
        $this->project->forceFill(['anonymous_build_logs' => true])->save();

        $this->withToken('docup_pat_'.str_repeat('0', 40))
            ->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log')
            ->assertUnauthorized();
    }

    /**
     * 🛑 §8.5.22 (RM-252): a token that carries neither `project.view` nor
     * `project.version.publish` reads no build, even where the anonymous
     * rule would have served one. It is judged as the credential it is.
     */
    public function test_a_token_without_a_reading_capability_finds_no_build(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('buildlog-010'));

        $this->log()->append('anything');
        $this->project->forceFill(['anonymous_build_logs' => true])->save();

        $token = $this->mint([Capability::ProjectCreate]);
        $id = bin2hex($this->build->id);

        $this->withToken($token)->getJson("/api/v3/builds/{$id}")->assertNotFound();
        $this->withToken($token)->getJson("/api/v3/builds/{$id}/log")->assertNotFound();
    }

    /** A pipeline polls the build it started with the token that started it. */
    public function test_a_publish_only_token_reads_its_build(): void
    {
        $this->log()->append('published');

        $token = $this->mint([Capability::ProjectVersionPublish]);
        $id = bin2hex($this->build->id);

        $this->withToken($token)->getJson("/api/v3/builds/{$id}")->assertOk();
        $this->withToken($token)->getJson("/api/v3/builds/{$id}/log")->assertOk();
    }

    /**
     * 🛑 §8.13.6: the token's capability is re-checked against its holder's
     * roles as they are now. A holder whose role was taken away after the
     * token was minted reads nothing with it.
     */
    public function test_a_token_whose_holder_lost_the_role_finds_no_build(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('buildlog-011'));

        $this->log()->append('anything');
        $id = bin2hex($this->build->id);

        $this->withToken($this->token)->getJson("/api/v3/builds/{$id}/log")->assertOk();

        DB::table('role_assignments')->where('subject_id', $this->holder->id)->delete();

        $this->withToken($this->token)->getJson("/api/v3/builds/{$id}")->assertNotFound();
        $this->withToken($this->token)->getJson("/api/v3/builds/{$id}/log")->assertNotFound();
    }

    /**
     * 🛑 The capability the token carries and the one its holder has must be
     * the same one. A publish-only token whose holder may now only view the
     * project reads nothing: neither half can vouch for the other.
     */
    public function test_the_token_and_its_holder_must_agree_on_one_capability(): void
    {
        $this->log()->append('anything');
        $token = $this->mint([Capability::ProjectVersionPublish]);

        DB::table('role_assignments')->where('subject_id', $this->holder->id)->update([
            'role' => Role::ProjectReader->value,
            'scope_type' => 'project',
            'scope_id' => $this->project->id,
        ]);

        $id = bin2hex($this->build->id);

        $this->withToken($token)->getJson("/api/v3/builds/{$id}/log")->assertNotFound();
        $this->withToken($this->token)->getJson("/api/v3/builds/{$id}/log")->assertOk();
    }

    /** A token with no holder to judge reads nothing. The schema forbids one; the check does not rely on it. */
    public function test_a_token_with_no_holder_finds_no_build(): void
    {
        $this->project->forceFill(['anonymous_build_logs' => true])->save();

        $token = ApiToken::query()->where('user_id', $this->holder->id)->firstOrFail();
        $request = Request::create('/');
        $request->attributes->set(ApiTokens::REQUEST_ATTRIBUTE, $token);
        $id = bin2hex($this->build->id);

        $this->assertNotNull(BuildAccess::resolve($request, $id), 'the token reads nothing anyway, so this proves nothing');

        $token->setRelation('user', null);

        $this->assertNull(BuildAccess::resolve($request, $id));
    }

    /** §8.2.2's "404, never 403" for a build in another tenant. */
    public function test_a_build_that_does_not_exist_is_404(): void
    {
        $this->withToken($this->token)
            ->getJson('/api/v3/builds/'.bin2hex(random_bytes(16)).'/log')
            ->assertNotFound();
    }

    /** A malformed identifier is a 404 too, not a 500. */
    public function test_a_malformed_identifier_is_404(): void
    {
        $this->withToken($this->token)
            ->getJson('/api/v3/builds/..%2F..%2Fetc/log')
            ->assertNotFound();
    }

    /**
     * Without a credential, an identifier that is no build's, a build that
     * does not exist and a build whose project was deleted are each a 404,
     * never an error: the anonymous path reads the project before its
     * setting, so a missing one must end the request rather than be read.
     */
    public function test_an_anonymous_reader_finds_nothing_that_does_not_resolve(): void
    {
        $this->log()->append('opted in');
        $this->project->forceFill(['anonymous_build_logs' => true])->save();

        $this->getJson('/api/v3/builds/not-a-build/log')->assertNotFound();
        $this->getJson('/api/v3/builds/'.bin2hex(random_bytes(16)).'/log')->assertNotFound();

        DB::table('projects')->where('id', $this->project->id)->update(['deleted_at' => now()]);

        $this->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log')->assertNotFound();
    }

    /** A build is named by its UUID's dashed text form as well as by its hex. */
    public function test_a_build_is_found_by_its_dashed_uuid(): void
    {
        $this->log()->append('found by text');
        $this->project->forceFill(['anonymous_build_logs' => true])->save();

        $response = $this->getJson('/api/v3/builds/'.Uuid::toText($this->build->id).'/log');

        $response->assertOk();
        $this->assertSame(['found by text'], $this->texts($response->json('lines')));
    }

    /** A build's hex is read in either case. */
    public function test_a_build_is_found_by_its_hex_in_either_case(): void
    {
        $this->log()->append('found by hex');

        $this->withToken($this->token)
            ->getJson('/api/v3/builds/'.strtoupper(bin2hex($this->build->id)).'/log')
            ->assertOk();
    }

    /**
     * Without a credential, a build whose version was deleted is a 404, not
     * an error: there is no project left whose setting could allow it, and
     * the anonymous path must stop at the missing version rather than read
     * through it.
     */
    public function test_an_anonymous_reader_finds_no_build_whose_version_was_deleted(): void
    {
        $this->log()->append('orphaned');
        $this->project->forceFill(['anonymous_build_logs' => true])->save();

        DB::table('project_versions')->where('id', $this->build->project_version_id)->update(['deleted_at' => now()]);

        $this->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log')->assertNotFound();
    }

    /**
     * 🛑 With a token, a build whose version or project was deleted is not
     * found either, on either endpoint. reaches() reads a missing project
     * as a route that names none, which an organisation's token reaches, so
     * the project's absence has to end the request before scope is asked.
     * Restored, the build is readable again: the 404s were the deletion's.
     */
    public function test_a_token_finds_no_build_whose_version_or_project_was_deleted(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('buildlog-009'));

        $id = bin2hex($this->build->id);
        $this->log()->append('orphaned');

        foreach (['project_versions' => $this->build->project_version_id, 'projects' => $this->project->id] as $table => $row) {
            DB::table($table)->where('id', $row)->update(['deleted_at' => now()]);

            $this->withToken($this->token)->getJson("/api/v3/builds/{$id}")->assertNotFound();
            $this->withToken($this->token)->getJson("/api/v3/builds/{$id}/log")->assertNotFound();

            DB::table($table)->where('id', $row)->update(['deleted_at' => null]);
        }

        $this->withToken($this->token)->getJson("/api/v3/builds/{$id}/log")->assertOk();
    }

    /** 🛑 A secret planted in the log never reaches a reader. */
    public function test_a_planted_secret_never_reaches_the_api(): void
    {
        $secret = 'ghp_'.str_repeat('a', 36);
        SecretRegistry::remember($secret);

        $log = BuildLog::open(bin2hex($this->build->id), new SecretRedactor);
        $log->append('cloning with '.$secret);
        $log->close();

        $body = (string) $this->withToken($this->token)
            ->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log')
            ->getContent();

        $this->assertStringNotContainsString($secret, $body);
        $this->assertStringContainsString(SecretRedactor::MARKER, $body);
    }

    /** §8.5.23's queue position and estimate, from the build endpoint. */
    public function test_the_build_endpoint_carries_the_queue_position(): void
    {
        $this->build->forceFill(['state' => 'queued', 'queued_at' => now()])->save();

        $response = $this->withToken($this->token)->getJson('/api/v3/builds/'.bin2hex($this->build->id));

        $response->assertOk();
        $response->assertJsonStructure([
            'build', 'state', 'queue_position', 'running_builds',
            'estimated_wait_seconds', 'median_duration_seconds', 'log',
        ]);

        $this->assertSame(1, $response->json('queue_position'));

        /*
         * 🛑 Null, not a guess. This project has never finished a build,
         * so there is nothing to estimate from — and an invented figure
         * is worse than none, because a reader told "about 2 minutes" who
         * waits eleven stops believing the number at all.
         */
        $this->assertNull($response->json('estimated_wait_seconds'));
    }

    /**
     * 🛑 Two cancels write one request and one audit row, naming the token.
     * Read before the transaction and saved unconditionally, a retried
     * cancel audited twice, and the row named the holder's user id as an
     * api_token actor (RM-805, B19-14).
     */
    public function test_two_cancels_record_one_request_naming_the_token(): void
    {
        [$token, $plaintext] = app(ApiTokens::class)->mint($this->holder, $this->organisation, 'canceller', [Capability::ProjectView, Capability::ProjectVersionPublish]);

        foreach ([1, 2] as $attempt) {
            $this->withToken($plaintext)->postJson('/api/v3/builds/'.bin2hex($this->build->id).'/cancel')->assertStatus(202);
        }

        $rows = DB::table('audit_events')->where('action', 'build.cancel.requested')->where('subject_id', $this->build->id)->get(['actor_id', 'actor_type']);

        $this->assertCount(1, $rows, 'the second cancel was audited too');
        $this->assertSame('api_token', $rows[0]->actor_type);
        $this->assertSame($token->id, $rows[0]->actor_id);
    }

    /** @param  list<Capability>  $capabilities */
    private function mint(array $capabilities): string
    {
        [, $plaintext] = app(ApiTokens::class)->mint($this->holder, $this->organisation, 'log reader', $capabilities);

        return $plaintext;
    }

    private function log(): BuildLog
    {
        return BuildLog::open(bin2hex($this->build->id));
    }

    /** @return TestResponse<JsonResponse> */
    private function read(int $from = 1): TestResponse
    {
        return $this->withToken($this->token)
            ->getJson('/api/v3/builds/'.bin2hex($this->build->id).'/log?from='.$from);
    }

    /**
     * @return list<string>
     */
    private function texts(mixed $lines): array
    {
        $texts = [];

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (is_array($line) && is_string($line['text'] ?? null)) {
                $texts[] = $line['text'];
            }
        }

        return $texts;
    }
}
