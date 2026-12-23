<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\ReaderCredentials;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\SecretToken;
use App\Support\Uuid;
use App\Unsafe\UnsafeMode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * 🛑 §8.12.16's reader credentials, the share link and the reader token,
 * driven directly.
 *
 * `ReaderProviderTest` drives them through the documentation origin, where
 * a credential that resolves wrongly and one that is refused can both end
 * in the same 404. This file asks the class itself. It checks what each
 * method stores, what it resolves to, where each limit falls to the second
 * and to the use, and what each records in the audit chain.
 */
final class ReaderCredentialsTest extends TestCase
{
    use DatabaseTransactions;

    /** A moment the tests' expiries are measured from: a day ahead, so issuing never sees it as past. */
    private int $soon;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private User $operator;

    /** An active reader-token binding on the project. */
    private string $tokens;

    /** An active, shareable share-link binding on the project. */
    private string $links;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->soon = time() + 86400;

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Credential Co',
            'slug' => 'cred-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);

        $this->project = $this->project('cred-'.bin2hex(random_bytes(3)));
        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'cred-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $this->tokens = $this->binding('reader_token', BindingState::Active);
        $this->links = $this->binding('shared_link', BindingState::Active, shareable: true);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------------ issuing

    /** What is issued is stored as issued, and only the secret's hash is kept. */
    public function test_an_issued_credential_is_stored_as_it_was_issued(): void
    {
        $label = str_repeat('é', 121);
        $issued = $this->link(
            label: $label,
            versionSlugs: ['v1', 'v2'],
            pathPrefixes: ['/guide/'],
            maxUses: 3,
            password: 'open sesame',
            actorId: $this->operator->id,
        );
        $row = $this->row($issued['id']);

        $this->assertStringStartsWith('docup_link', $issued['secret']);
        $this->assertSame('shared_link', $row->kind);
        $this->assertSame($this->organisation->id, $row->organisation_id);
        $this->assertSame($this->project->id, $row->project_id);
        $this->assertSame($this->links, $row->binding_id);
        $this->assertSame(str_repeat('é', 120), $row->label, 'a label is cut at 120 characters, not bytes');
        $this->assertSame(SecretToken::hash($issued['secret']), $row->secret_hash);
        $this->assertSame(SecretToken::prefix($issued['secret']), $row->secret_hash_prefix);
        $this->assertTrue(Hash::check('open sesame', (string) $row->password_hash));
        $this->assertSame(['v1', 'v2'], json_decode((string) $row->version_selector, true));
        $this->assertSame(['/guide/'], json_decode((string) $row->path_patterns, true));
        $this->assertSame($this->soon, strtotime((string) $row->expires_at));
        $this->assertSame(3, (int) $row->max_uses);
        $this->assertSame(0, (int) $row->uses);
        $this->assertSame($this->operator->id, $row->created_by);
        $this->assertNotNull($row->created_at);
        $this->assertNotNull($row->updated_at);
        $this->assertNull($row->revoked_at);

        $token = $this->issue();
        $this->assertStringStartsWith('docup_rtok', $token['secret']);
        $this->assertSame('reader_token', $this->row($token['id'])->kind);
        $this->assertNull($this->row($token['id'])->expires_at);
        $this->assertNull($this->row($token['id'])->max_uses);
        $this->assertNull($this->row($token['id'])->created_by);
    }

    /** Issuing is audited: by whom, for what, and with which limits, but never the secret or the label. */
    public function test_issuing_is_audited_with_who_issued_what(): void
    {
        $byOperator = $this->link(password: 'pw', actorId: $this->operator->id);
        $bySystem = $this->issue();

        $event = $this->auditFor($byOperator['id'], 'reader.credential.issued');
        $this->assertSame('user', $event->actor_type);
        $this->assertSame($this->operator->id, $event->actor_id);
        $this->assertSame($this->organisation->id, $event->organisation_id);
        $this->assertSame('reader_credential', $event->subject_type);
        $this->assertSame(
            ['audiences' => 'docs', 'expires' => 'set', 'kind' => 'shared_link', 'passworded' => 'yes', 'project' => Uuid::toText($this->project->id)],
            $this->payloadOf($event),
        );

        $event = $this->auditFor($bySystem['id'], 'reader.credential.issued');
        $this->assertSame('system', $event->actor_type);
        $this->assertNull($event->actor_id);
        $this->assertSame(
            ['audiences' => 'docs', 'expires' => 'never', 'kind' => 'reader_token', 'passworded' => 'no', 'project' => Uuid::toText($this->project->id)],
            $this->payloadOf($event),
        );
    }

    /**
     * An empty password is no password, in the row and in the audit record
     * alike. The record once said `passworded: yes` beside a row with no
     * hash.
     */
    public function test_an_empty_password_is_no_password_in_the_row_or_the_record(): void
    {
        foreach (['a share link' => $this->link(password: ''), 'a reader token' => $this->issue(password: '')] as $case => $issued) {
            $this->assertNull($this->row($issued['id'])->password_hash, $case);
            $this->assertSame('no', $this->payloadOf($this->auditFor($issued['id'], 'reader.credential.issued'))['passworded'] ?? null, $case);
        }
    }

    /**
     * 🛑 §8.12.16: a password belongs to a share link. A reader token asked
     * for with one is refused before anything is read or written. The table
     * holds the same rule, but its refusal reached an API caller as a 500.
     */
    public function test_a_reader_token_with_a_password_is_refused(): void
    {
        $refused = $this->refusal(fn () => $this->issue(binding: Uuid::toBytes(Uuid::v7()), password: 'pw'));

        $this->assertSame(BindingRejection::ConfigInvalid, $refused->rejection);
        $this->assertSame('a reader token takes no password; a password is for a share link (§8.12.16)', $refused->getMessage());
        $this->assertSame(0, DB::table('reader_credentials')->where('project_id', $this->project->id)->count());
    }

    /**
     * 🛑 §8.12.16: a share link must expire, and is issued only against a
     * binding marked shareable. 🛑 §8.1.5: single-origin mode issues none
     * at all, whatever the binding.
     */
    public function test_a_share_link_needs_an_expiry_a_shareable_binding_and_two_origins(): void
    {
        /* Left in draft: a share-link binding is activated only once shareable, and issuing reads no state. */
        $unshareable = $this->binding('shared_link');

        $cases = [
            'no expiry' => [
                fn () => $this->issue(kind: 'shared_link', binding: $this->links),
                BindingRejection::ShareLinkNeedsExpiry,
                'a share link must expire (§8.12.16)',
            ],
            'a binding not marked shareable' => [
                fn () => $this->link(binding: $unshareable),
                BindingRejection::BindingNotShareable,
                'this binding is not marked shareable',
            ],
        ];

        foreach ($cases as $case => [$attempt, $rejection, $message]) {
            $refused = $this->refusal($attempt);

            $this->assertSame($rejection, $refused->rejection, $case);
            $this->assertSame($message, $refused->getMessage(), $case);
        }

        config()->set(UnsafeMode::SingleOrigin->configKey(), true);

        foreach (['a share link' => fn () => $this->link(), 'a reader token' => fn () => $this->issue()] as $case => $attempt) {
            $refused = $this->refusal($attempt);

            $this->assertSame(BindingRejection::SharingDisabled, $refused->rejection, $case);
            $this->assertSame('DOCUP_UNSAFE_SINGLE_ORIGIN disables private-document sharing (§8.1.5)', $refused->getMessage(), $case);
        }

        $this->assertSame(0, DB::table('reader_credentials')->where('project_id', $this->project->id)->count());
    }

    /** 🛑 A credential is issued only against a binding of its own kind. */
    public function test_a_credential_is_issued_only_against_a_binding_of_its_own_kind(): void
    {
        $refused = $this->refusal(fn () => $this->issue(kind: 'shared_link', expiresAt: $this->soon));

        $this->assertSame(BindingRejection::ConfigInvalid, $refused->rejection);
        $this->assertSame('a shared_link is issued against a shared_link binding, not a reader_token one', $refused->getMessage());
    }

    /**
     * 🛑 A binding reaches the project it is scoped to, every project of its
     * organisation, or every project of the installation, and no other. A
     * binding it does not reach is "no such binding", as one that does not
     * exist is.
     */
    public function test_a_binding_reaches_only_the_projects_in_its_scope(): void
    {
        $this->context->spanAllOrganisations();
        $other = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'cred-o-'.bin2hex(random_bytes(4))]);
        $this->context->for($this->organisation->id);
        $sibling = $this->project('cred-s-'.bin2hex(random_bytes(3)));
        $this->context->forget();

        $reaches = [
            'this organisation' => $this->binding('reader_token', scopeType: 'organisation', scopeId: $this->organisation->id),
            'the installation' => $this->binding('reader_token', scopeType: 'installation', scopeId: null, organisationId: null),
        ];
        $reachesNot = [
            'another project' => $this->binding('reader_token', project: $sibling),
            'another organisation' => $this->binding('reader_token', scopeType: 'organisation', scopeId: $other->id, organisationId: $other->id),
            'no binding at all' => Uuid::toBytes(Uuid::v7()),
        ];

        foreach ($reaches as $case => $binding) {
            $this->assertSame($binding, $this->row($this->issue(binding: $binding)['id'])->binding_id, $case);
        }

        foreach ($reachesNot as $case => $binding) {
            $refused = $this->refusal(fn () => $this->issue(binding: $binding));

            $this->assertSame(BindingRejection::UnknownDriver, $refused->rejection, $case);
            $this->assertSame('no such binding', $refused->getMessage(), $case);
        }
    }

    /** 🛑 A project holds at most 200 live credentials. A revoked one does not count. */
    public function test_a_project_holds_at_most_two_hundred_live_credentials(): void
    {
        $this->insertCredentials(ReaderCredentials::MAX_PER_PROJECT - 1);
        $this->insertCredentials(1, ['revoked_at' => now()->format('Y-m-d H:i:s.v')]);

        $this->assertSame('reader_token', $this->row($this->issue()['id'])->kind, 'the 200th is issued');

        $refused = $this->refusal(fn () => $this->issue());

        $this->assertSame(BindingRejection::ConfigInvalid, $refused->rejection);
        $this->assertSame('a project may hold at most 200 live reader credentials', $refused->getMessage());
    }

    // ------------------------------------------------------------ resolving

    /** A credential resolves to its binding, its scope and the time it has left. */
    public function test_a_credential_resolves_with_its_scope_and_lifetime(): void
    {
        $issued = $this->issue(versionSlugs: ['v1'], pathPrefixes: ['/guide/'], expiresAt: $this->soon);

        $resolved = $this->resolve($issued['secret'], now: $this->soon - 100);

        $this->assertNotNull($resolved);
        $this->assertSame($issued['id'], $resolved['id']);
        $this->assertSame($this->tokens, $resolved['bindingId']);
        $this->assertSame($this->project->id, $resolved['scope']->projectId);
        $this->assertSame(['v1'], $resolved['scope']->versionSlugs);
        $this->assertSame(['/guide/'], $resolved['scope']->pathPrefixes);
        $this->assertFalse($resolved['passworded']);
        $this->assertSame(100, $resolved['expiresIn'], 'the cookie lives as long as the credential');

        $unending = $this->issue();
        $this->assertSame(3600, $this->resolve($unending['secret'])['expiresIn'] ?? null, 'one that never expires gets an hour');

        $passworded = $this->link(password: 'pw');
        $withHash = $this->resolve($passworded['secret'], kind: 'shared_link');

        DB::table('reader_credentials')->where('id', $passworded['id'])->update(['password_hash' => '']);
        $withEmptyHash = $this->resolve($passworded['secret'], kind: 'shared_link');

        $this->assertTrue($withHash['passworded'] ?? null);
        $this->assertFalse($withEmptyHash['passworded'] ?? null, 'an empty hash is no password');
    }

    /** 🛑 It stops resolving at its expiry, to the second, and at its use limit, to the use. */
    public function test_a_credential_stops_at_its_expiry_and_its_use_limit(): void
    {
        $expiring = $this->issue(expiresAt: $this->soon);

        $this->assertSame(1, $this->resolve($expiring['secret'], now: $this->soon - 1)['expiresIn'] ?? null);
        $this->assertNull($this->resolve($expiring['secret'], now: $this->soon), '🛑 §17: an expired link 404s');

        $limited = $this->issue(maxUses: 3);
        DB::table('reader_credentials')->where('id', $limited['id'])->update(['uses' => 2]);
        $this->assertNotNull($this->resolve($limited['secret']), 'one use left');

        DB::table('reader_credentials')->where('id', $limited['id'])->update(['uses' => 3]);
        $this->assertNull($this->resolve($limited['secret']), '🛑 none left');

        $unlimited = $this->issue();
        DB::table('reader_credentials')->where('id', $unlimited['id'])->update(['uses' => 100000]);
        $this->assertNotNull($this->resolve($unlimited['secret']), 'no limit is no limit');
    }

    /** 🛑 And it resolves only for its own kind, its own project, while live, on an active binding. */
    public function test_a_credential_resolves_only_where_it_belongs(): void
    {
        $issued = $this->issue();

        $this->assertNull(app(ReaderCredentials::class)->resolve($issued['secret'], 'shared_link', $this->project->id), 'another kind');
        $this->assertNull(app(ReaderCredentials::class)->resolve($issued['secret'], 'reader_token', Uuid::toBytes(Uuid::v7())), 'another project');

        $verifying = $this->issue(binding: $this->binding('reader_token', BindingState::Verifying));
        $this->assertNull($this->resolve($verifying['secret']), 'a binding not yet active');

        app(ReaderCredentials::class)->revoke($issued['id'], 'leaked');
        $this->assertNull($this->resolve($issued['secret']), 'a revoked credential');
    }

    /**
     * A row sharing the secret's hash prefix but not its hash is passed over,
     * and the search goes on to the row that matches. The prefix is an index,
     * not an identity.
     */
    public function test_a_lookalike_sharing_the_prefix_is_passed_over(): void
    {
        $issued = $this->issue();
        $this->insertCredentials(1, [
            'id' => Uuid::toBytes('00000000-0000-7000-8000-000000000001'),
            'secret_hash_prefix' => SecretToken::prefix($issued['secret']),
            'secret_hash' => SecretToken::hash('not the secret'),
        ]);

        $this->assertSame($issued['id'], $this->resolve($issued['secret'])['id'] ?? null);

        $verifying = $this->binding('reader_token', BindingState::Verifying);
        $testing = $this->issue(binding: $verifying);
        $this->insertCredentials(1, [
            'id' => Uuid::toBytes('00000000-0000-7000-8000-000000000002'),
            'binding_id' => $verifying,
            'secret_hash_prefix' => SecretToken::prefix($testing['secret']),
            'secret_hash' => SecretToken::hash('not the secret either'),
        ]);

        $this->assertTrue(app(ReaderCredentials::class)->presentsForTestLogin($testing['secret'], $verifying, null, null));
    }

    /**
     * A stored version or path list keeps only its non-empty strings, and is
     * read to a depth of four. Anything else in it is dropped, not cast.
     */
    public function test_a_stored_scope_list_keeps_only_its_strings(): void
    {
        $issued = $this->issue();

        $lists = [
            '["v1", "", 3, null, true, "v2"]' => ['v1', 'v2'],
            '{"a": "v1"}' => ['v1'],
            '"v1"' => [],
            '["v1", [["x"]]]' => ['v1'],
            '["v1", [[["x"]]]]' => [],
        ];

        foreach ($lists as $stored => $read) {
            DB::table('reader_credentials')->where('id', $issued['id'])->update(['version_selector' => $stored, 'path_patterns' => $stored]);

            $scope = $this->resolve($issued['secret'])['scope'] ?? null;

            $this->assertNotNull($scope);
            $this->assertSame($read, $scope->versionSlugs, $stored);
            $this->assertSame($read, $scope->pathPrefixes, $stored);
        }
    }

    // ------------------------------------------------------------ the test login

    /**
     * 🛑 §8.12.19: an operator's test login presents a credential only on a
     * binding still being verified, within its expiry and its uses, and with
     * its password when it has one. Each presentation is counted.
     */
    public function test_a_test_login_presents_only_on_a_binding_being_verified(): void
    {
        $verifying = $this->binding('reader_token', BindingState::Verifying);
        $credentials = app(ReaderCredentials::class);

        $plain = $this->issue(binding: $verifying, expiresAt: $this->soon, maxUses: 1);
        $this->assertFalse($credentials->presentsForTestLogin($plain['secret'], $verifying, null, null, $this->soon), 'expired');
        $this->assertTrue($credentials->presentsForTestLogin($plain['secret'], $verifying, null, null, $this->soon - 1));
        $this->assertSame(1, (int) $this->row($plain['id'])->uses, 'the presentation is counted');
        $this->assertFalse($credentials->presentsForTestLogin($plain['secret'], $verifying, null, null, $this->soon - 1), 'its one use is spent');

        $active = $this->issue();
        $this->assertFalse($credentials->presentsForTestLogin($active['secret'], $this->tokens, null, null), '🛑 an active binding is past its test');

        $verifyingLinks = $this->binding('shared_link', BindingState::Verifying, shareable: true);
        $locked = $this->link(binding: $verifyingLinks, password: 'right');
        foreach (['no password' => null, 'an empty one' => '', 'the wrong one' => 'wrong'] as $case => $password) {
            $this->assertFalse($credentials->presentsForTestLogin($locked['secret'], $verifyingLinks, $password, null), $case);
        }
        $this->assertTrue($credentials->presentsForTestLogin($locked['secret'], $verifyingLinks, 'right', null), 'the right one');
        $this->assertFalse($credentials->presentsForTestLogin($locked['secret'], $verifying, 'right', null), 'presented against another binding');
    }

    // ------------------------------------------------------------ passwords

    /**
     * 🛑 A credential's password is throttled per client and per credential.
     * Five failures from one address hold that address back on that
     * credential, even with the right password, while another address and
     * another credential are untouched. A success clears the address's count.
     */
    public function test_a_password_is_throttled_per_client_and_per_credential(): void
    {
        $credentials = app(ReaderCredentials::class);
        $first = $this->link(password: 'right')['id'];
        $second = $this->link(password: 'right')['id'];
        $client = '198.51.100.7';

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($credentials->passwordMatches($first, 'wrong', $client));
        }

        $this->assertFalse($credentials->passwordMatches($first, 'right', $client), '🛑 this address is held back');
        $this->assertTrue($credentials->passwordMatches($first, 'right', '203.0.113.9'), 'another address is not');
        $this->assertTrue($credentials->passwordMatches($second, 'right', $client), 'another credential is not');

        $third = $this->link(password: 'right')['id'];
        foreach ([1, 2] as $round) {
            for ($i = 0; $i < 4; $i++) {
                $credentials->passwordMatches($third, 'wrong', $client);
            }

            $this->assertTrue($credentials->passwordMatches($third, 'right', $client), 'round '.$round.': a success clears the count');
        }

        $this->assertFalse($credentials->passwordMatches($this->issue()['id'], 'anything', null), 'a credential with no password has none to match');
    }

    // ------------------------------------------------------------ uses, revocation, sweep

    /** A use is counted, with when, until the limit; then it is refused and nothing changes. */
    public function test_a_use_is_counted_until_the_limit(): void
    {
        $credentials = app(ReaderCredentials::class);
        $limited = $this->issue(maxUses: 2)['id'];
        $at = $this->soon;

        $this->assertTrue($credentials->countUse($limited, $at));
        $this->assertSame(date('Y-m-d H:i:s', $at), substr((string) $this->row($limited)->last_used_at, 0, 19));
        $this->assertTrue($credentials->countUse($limited, $at));
        $this->assertFalse($credentials->countUse($limited, $at), 'the limit is reached');
        $this->assertSame(2, (int) $this->row($limited)->uses);

        $unlimited = $this->issue()['id'];
        $this->assertTrue($credentials->countUse($unlimited));
        $this->assertSame(1, (int) $this->row($unlimited)->uses);

        $credentials->revoke($unlimited, 'rotated');
        $this->assertFalse($credentials->countUse($unlimited), 'a revoked credential is not used');
    }

    /** Revoking happens once, is audited once, and records who did it and why. */
    public function test_revoking_happens_once_and_is_audited(): void
    {
        $credentials = app(ReaderCredentials::class);
        $byOperator = $this->issue()['id'];
        $bySystem = $this->issue()['id'];

        $this->assertFalse($credentials->revoke(Uuid::toBytes(Uuid::v7()), 'no such credential'));

        $this->assertTrue($credentials->revoke($byOperator, 'leaked', $this->operator->id));
        $this->assertFalse($credentials->revoke($byOperator, 'leaked again', $this->operator->id), 'once');

        $row = $this->row($byOperator);
        $this->assertNotNull($row->revoked_at);
        $this->assertSame('leaked', $row->revoked_reason);

        $events = DB::table('audit_events')->where('action', 'reader.credential.revoked')->where('subject_id', $byOperator)->get();
        $this->assertCount(1, $events, 'audited once');
        $this->assertSame('user', $events[0]->actor_type);
        $this->assertSame($this->operator->id, $events[0]->actor_id);
        $this->assertSame($this->organisation->id, $events[0]->organisation_id);
        $this->assertSame('reader_credential', $events[0]->subject_type);
        $this->assertSame(['kind' => 'reader_token', 'reason' => 'leaked'], $this->payloadOf($events[0]));

        $this->assertTrue($credentials->revoke($bySystem, 'rotated'));
        $this->assertSame('system', $this->auditFor($bySystem, 'reader.credential.revoked')->actor_type);
    }

    /**
     * The sweep deletes what expired thirty days ago or more, to the second,
     * and leaves the rest. The days between are kept so a reader holding a
     * just-expired link gets "expired", not "no such link".
     */
    public function test_the_sweep_deletes_what_expired_thirty_days_ago(): void
    {
        /* In 2001, so that nothing outside this test is old enough to be swept with it. */
        $now = (int) strtotime('2001-06-01 00:00:00');
        $at = static fn (int $time): string => date('Y-m-d H:i:s.v', $time);
        $month = 30 * 86400;

        $swept = [
            $this->insertCredentials(1, ['expires_at' => $at($now - $month)]),
            $this->insertCredentials(1, ['expires_at' => $at($now - $month - 86400)]),
        ];
        $kept = [
            $this->insertCredentials(1, ['expires_at' => $at($now - $month + 1)]),
            $this->insertCredentials(1, ['expires_at' => $at($now + 86400)]),
            $this->insertCredentials(1),
        ];

        $this->assertSame(2, app(ReaderCredentials::class)->sweep($now));

        foreach ($swept as $id) {
            $this->assertNull($this->rowOrNull($id));
        }

        foreach ($kept as $id) {
            $this->assertNotNull($this->rowOrNull($id));
        }
    }

    /** A credential is found by its reference only within its own project. */
    public function test_a_credential_is_found_by_its_reference_within_its_project(): void
    {
        $issued = $this->issue()['id'];
        $credentials = app(ReaderCredentials::class);

        $this->assertSame($issued, $credentials->rowForProject($this->project, Uuid::toText($issued))?->id);
        $this->assertNull($credentials->rowForProject($this->project, 'not-a-reference'));

        $this->context->for($this->organisation->id);
        $elsewhere = $this->project('cred-e-'.bin2hex(random_bytes(3)));
        $this->context->forget();

        $this->assertNull($credentials->rowForProject($elsewhere, Uuid::toText($issued)), 'another project');
    }

    // ------------------------------------------------------------ fixtures

    private function project(string $slug): Project
    {
        return Project::query()->create(['slug' => $slug, 'name' => 'Credentials', 'visibility' => 'public']);
    }

    /**
     * A reader binding, taken to the given state the way an operator would.
     *
     * @param  'reader_token'|'shared_link'  $type
     * @param  'installation'|'organisation'|'project'  $scopeType
     */
    private function binding(
        string $type,
        BindingState $state = BindingState::Draft,
        bool $shareable = false,
        string $scopeType = 'project',
        ?string $scopeId = 'this project',
        ?string $organisationId = 'this organisation',
        ?Project $project = null,
    ): string {
        $this->context->spanAllOrganisations();
        $bindings = app(Bindings::class);

        $id = $bindings->create(
            scopeType: $scopeType,
            scopeId: $scopeId === 'this project' ? ($project ?? $this->project)->id : $scopeId,
            type: $type,
            name: $type.' '.bin2hex(random_bytes(2)),
            organisationId: $organisationId === 'this organisation' ? $this->organisation->id : $organisationId,
            shareable: $shareable,
        );

        if ($state !== BindingState::Draft) {
            $bindings->transition($id, BindingState::Verifying);
        }

        if ($state === BindingState::Active) {
            $bindings->probe($id);
            $bindings->recordTestLogin($id, $this->operator->id);
            $bindings->transition($id, BindingState::Active);
        }

        Cache::flush();
        $this->context->forget();

        return $id;
    }

    /**
     * @phpstan-impure
     *
     * @param  'reader_token'|'shared_link'  $kind
     * @param  list<string>  $versionSlugs
     * @param  list<string>  $pathPrefixes
     * @return array{id: string, secret: string}
     */
    private function issue(
        string $kind = 'reader_token',
        ?string $binding = null,
        string $label = 'a credential',
        array $versionSlugs = [],
        array $pathPrefixes = [],
        ?int $expiresAt = null,
        ?int $maxUses = null,
        ?string $password = null,
        ?string $actorId = null,
    ): array {
        return app(ReaderCredentials::class)->issue(
            project: $this->project,
            bindingId: $binding ?? $this->tokens,
            kind: $kind,
            label: $label,
            versionSlugs: $versionSlugs,
            pathPrefixes: $pathPrefixes,
            expiresAt: $expiresAt,
            maxUses: $maxUses,
            password: $password,
            actorId: $actorId,
            // RM-504: only a token for agents, whose MCP requests are counted, takes a use limit.
            forAgents: $kind === 'reader_token' && $maxUses !== null,
        );
    }

    /**
     * A share link, expiring at `$this->soon` and issued against the
     * shareable binding unless the test names another.
     *
     * @phpstan-impure
     *
     * @param  list<string>  $versionSlugs
     * @param  list<string>  $pathPrefixes
     * @return array{id: string, secret: string}
     */
    private function link(
        ?string $binding = null,
        string $label = 'a link',
        array $versionSlugs = [],
        array $pathPrefixes = [],
        ?int $maxUses = null,
        ?string $password = null,
        ?string $actorId = null,
    ): array {
        return $this->issue(
            kind: 'shared_link',
            binding: $binding ?? $this->links,
            label: $label,
            versionSlugs: $versionSlugs,
            pathPrefixes: $pathPrefixes,
            expiresAt: $this->soon,
            maxUses: $maxUses,
            password: $password,
            actorId: $actorId,
        );
    }

    /**
     * @phpstan-impure
     *
     * @param  'reader_token'|'shared_link'  $kind
     * @return array<string, mixed>|null
     */
    private function resolve(string $secret, ?int $now = null, string $kind = 'reader_token'): ?array
    {
        return app(ReaderCredentials::class)->resolve($secret, $kind, $this->project->id, $now);
    }

    /**
     * Rows written straight to the table, for a count or a shape no issue
     * would produce.
     *
     * @param  array<string, mixed>  $overrides
     * @return string the last row's id
     */
    private function insertCredentials(int $count, array $overrides = []): string
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = array_merge([
                'id' => Uuid::toBytes(Uuid::v7()),
                'organisation_id' => $this->organisation->id,
                'project_id' => $this->project->id,
                'binding_id' => $this->tokens,
                'kind' => 'reader_token',
                'label' => 'filler',
                'secret_hash' => SecretToken::hash(bin2hex(random_bytes(16))),
                'secret_hash_prefix' => bin2hex(random_bytes(6)),
                'version_selector' => '[]',
                'path_patterns' => '[]',
                'uses' => 0,
                'created_at' => now()->format('Y-m-d H:i:s.v'),
                'updated_at' => now()->format('Y-m-d H:i:s.v'),
            ], $overrides);
        }

        DB::table('reader_credentials')->insert($rows);

        return (string) $rows[count($rows) - 1]['id'];
    }

    /** @phpstan-impure */
    private function row(string $id): \stdClass
    {
        $row = $this->rowOrNull($id);
        $this->assertNotNull($row);

        return $row;
    }

    /** @phpstan-impure */
    private function rowOrNull(string $id): ?\stdClass
    {
        return DB::table('reader_credentials')->where('id', $id)->first();
    }

    private function auditFor(string $subjectId, string $action): \stdClass
    {
        $event = DB::table('audit_events')->where('action', $action)->where('subject_id', $subjectId)->first();
        $this->assertNotNull($event, $action);

        return $event;
    }

    /**
     * The event's payload, keys sorted: MySQL's JSON type stores an object's
     * keys by length and then by bytes, not in the order they were written.
     *
     * @return array<string, mixed>
     */
    private function payloadOf(\stdClass $event): array
    {
        $payload = json_decode((string) $event->payload, true);
        $this->assertIsArray($payload);
        ksort($payload);

        return $payload;
    }

    /** @param  \Closure(): mixed  $attempt */
    private function refusal(\Closure $attempt): BindingRefused
    {
        try {
            $attempt();
        } catch (BindingRefused $refused) {
            return $refused;
        }

        $this->fail('nothing was refused');
    }
}
