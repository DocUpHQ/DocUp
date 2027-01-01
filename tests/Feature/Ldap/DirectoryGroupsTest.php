<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Ldap;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\Federation\GroupMappings;
use App\Auth\Providers\Federation\ProvisioningMode;
use App\Auth\Providers\Federation\ReaderProvisioning;
use App\Auth\Providers\Ldap\DirectoryGroups;
use App\Auth\Providers\Ldap\LdapAuthenticator;
use App\Auth\Providers\Ldap\LdapRefused;
use App\Auth\Providers\Ldap\LdapRejection;
use App\Credentials\EnvelopeCipher;
use App\Credentials\EnvelopeEncrypter;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ReaderIdentity;
use App\Readers\Grants\GrantMinter;
use App\Readers\ReaderCookies;
use App\Readers\ReaderGroups;
use App\Readers\ReaderResolver;
use App\Readers\ReaderSessions;
use App\Readers\SessionRecord;
use App\Serving\SnapshotProject;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 C-15, with no directory at all: when an LDAP reader's groups stop
 * counting, and when DocUp asks the directory again.
 *
 * {@see LdapDirectoryTest} proves against a real OpenLDAP that a re-read
 * reconciles a removal without a sign-in. What it cannot show cheaply is the
 * other half — that groups nobody has confirmed lapse on their own, so the
 * bound holds when the directory does **not** answer — and that is the half
 * that makes it a bound. Everything here runs in the ordinary suite.
 *
 * The reader is provisioned through §8.13.7's own path; only the confirmation
 * a sign-in records is written by hand, because its age is what is under test.
 */
final class DirectoryGroupsTest extends TestCase
{
    use DatabaseTransactions;

    private const string READERS_GROUP = 'cn=docs-readers,ou=groups,dc=docup,dc=test';

    private const string DANA_DN = 'uid=dana,ou=people,dc=docup,dc=test';

    /** The raw 16 bytes, which is what `Uuid::v7()` returns and what every column holds. */
    private string $bindingId;

    private string $organisationId;

    private OrganisationContext $context;

    private Project $project;

    private string $domainId;

    private string $host;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bindingId = Uuid::v7();
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Directory Groups Fixture',
            'slug' => 'dirgroups-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($organisation->id);
        $this->organisationId = $organisation->id;

        $this->project = Project::query()->create([
            'organisation_id' => $organisation->id,
            'name' => 'Docs',
            'slug' => 'docs-'.bin2hex(random_bytes(4)),
            'visibility' => 'members',
        ]);

        $this->domainId = Uuid::v7();
        $this->host = 'dirgroups-'.bin2hex(random_bytes(4)).'.example.test';

        DB::table('domains')->insert([
            'id' => $this->domainId,
            'organisation_id' => $organisation->id,
            'host' => $this->host,
            'kind' => 'custom',
            'state' => 'active',
            'tls_mode' => 'managed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /*
         * 🛑 Installation scope, the only one §8.12.4 permits this driver, and
         * NO sealed service-account password. Nothing in this file may reach a
         * directory: a re-read that got as far as opening a connection is
         * refused with `ldap.bind_credentials_missing` before any socket, and
         * that audit event is what the tests below look for.
         */
        DB::table('auth_provider_bindings')->insert([
            'id' => $this->bindingId,
            'organisation_id' => null,
            'scope_type' => 'installation',
            'scope_id' => null,
            'type' => 'ldap',
            'name' => 'Directory groups fixture',
            'config' => json_encode($this->config(), JSON_THROW_ON_ERROR),
            'state' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(GroupMappings::class)->add(
            bindingId: $this->bindingId,
            bindingScopeType: 'installation',
            // RM-817: an installation-wide binding's reader group names its organisation.
            organisationId: $organisation->id,
            providerGroup: self::READERS_GROUP,
            target: 'group',
            targetValue: 'docs-readers',
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->context)) {
            $this->context->forget();
        }

        parent::tearDown();
    }

    // ------------------------------------------------- one organisation only

    /**
     * 🛑 `provider-031` (RM-817): a group mapped for one organisation makes the
     * reader a member there and nowhere else. This binding is installation-wide,
     * so it serves every organisation, and the reader's one identity opens
     * projects in each. Before, any stored group reached `members` everywhere.
     */
    public function test_a_group_mapped_for_one_organisation_is_members_there_and_nowhere_else(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: 0);
        $session = $this->sessionFor($identity);

        $this->context->spanAllOrganisations();
        $other = Organisation::query()->create(['name' => 'Another Tenant', 'slug' => 'other-'.bin2hex(random_bytes(4))]);
        $this->context->for($other->id);
        $elsewhere = Project::query()->create([
            'organisation_id' => $other->id,
            'name' => 'Theirs',
            'slug' => 'theirs-'.bin2hex(random_bytes(4)),
            'visibility' => 'members',
        ]);

        $this->assertSame(AccessLevel::Members, $this->levelOf($session), 'the mapped organisation');
        $this->assertSame(
            AbuseCorpus::expect('provider-031'),
            app(ReaderSessions::class)->contextFor($session, $elsewhere)->level->value,
            '🛑 a group mapped for one organisation made the reader a member of another',
        );
    }

    /** 🛑 RM-817: an installation-wide binding's reader group must say which organisation it is for. */
    public function test_a_reader_group_on_an_installation_binding_names_its_organisation(): void
    {
        $this->expectException(BindingRefused::class);

        app(GroupMappings::class)->add(
            bindingId: $this->bindingId,
            bindingScopeType: 'installation',
            organisationId: null,
            providerGroup: 'cn=anyone,ou=groups,dc=docup,dc=test',
            target: 'group',
            targetValue: 'anyone',
        );
    }

    // ------------------------------------------------------------- the lapse

    /**
     * 🛑 `provider-025`: a group the directory has stopped confirming no longer
     * reaches §12.3's `members` rung, whatever `reader_groups` still says.
     *
     * Before C-15 the column was the whole answer and only a sign-in wrote it,
     * so a reader removed from the group kept `members` for the life of their
     * session. The column is deliberately left holding the group here: what
     * drops the level is the confirmation's age, which is the mechanism that
     * holds when the directory cannot be asked.
     */
    public function test_a_group_the_directory_has_stopped_confirming_no_longer_reaches_members(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: 0);
        $session = $this->sessionFor($identity);

        $this->assertSame(
            AccessLevel::Members,
            $this->levelOf($session),
            'a group the directory has just confirmed did not reach `members`',
        );

        $this->confirm($identity, secondsAgo: DirectoryGroups::LAPSE_AFTER_SECONDS + 1);

        $this->assertSame(
            AbuseCorpus::expect('provider-025'),
            $this->levelOf($session)->value,
            '🛑 C-15: a group no directory has confirmed for longer than the bound still reached `members`',
        );

        $this->assertSame(
            ['docs-readers'],
            $this->groupsOf($identity),
            'the column changed, so this measured a reconciliation rather than the lapse',
        );
    }

    /**
     * The bound, at its edge: a confirmation one re-read interval plus one
     * grant lifetime old still counts, and one second more does not.
     */
    public function test_a_confirmation_counts_until_the_bound_and_not_after(): void
    {
        $now = 2_000_000_000;
        $bound = DirectoryGroups::RECHECK_AFTER_SECONDS + GrantMinter::MAX_TTL_SECONDS;

        $this->assertTrue(DirectoryGroups::stillConfirmed($now - $bound, $now));
        $this->assertFalse(DirectoryGroups::stillConfirmed($now - $bound - 1, $now));
    }

    /**
     * The stored column, read the one way serving and §8.12.25's simulator
     * share (RM-217). A parseable timestamp is that instant. One that will not
     * parse is read as the Unix epoch exactly, the oldest there is, so a
     * corrupted value lapses the groups rather than keeping them. The epoch
     * is pinned at the bound's edge: one second either way would change the
     * answer.
     */
    public function test_the_stored_column_is_read_as_its_instant_and_garbage_as_the_epoch(): void
    {
        $bound = DirectoryGroups::LAPSE_AFTER_SECONDS;

        $this->assertTrue(DirectoryGroups::stillConfirmedAt(null, 2_000_000_000));
        $this->assertTrue(DirectoryGroups::stillConfirmedAt('2033-05-18 03:33:20', 2_000_000_000 + $bound));
        $this->assertFalse(DirectoryGroups::stillConfirmedAt('2033-05-18 03:33:20', 2_000_000_000 + $bound + 1));

        // At exactly the bound, the epoch still counts; a second later it does not.
        $this->assertTrue(DirectoryGroups::stillConfirmedAt('not a timestamp', $bound));
        $this->assertFalse(DirectoryGroups::stillConfirmedAt('not a timestamp', $bound + 1));
    }

    /**
     * 🛑 Groups an OIDC or SAML provider asserted at sign-in carry no directory
     * confirmation, and are not aged: those protocols hand facts over only at a
     * login, so §8.13.7's every-login reconciliation is all there is for them.
     */
    public function test_groups_a_provider_asserted_at_sign_in_are_not_aged(): void
    {
        $identity = $this->reader();

        $this->assertNull($this->checkedAt($identity));
        $this->assertSame(AccessLevel::Members, $this->levelOf($this->sessionFor($identity)));
    }

    /**
     * 🛑 RM-224: and because nothing ages them, a binding that stops mapping
     * groups must clear them itself. A binding switched to `create_reader`
     * otherwise left its readers at `members` for good, its sign-ins no longer
     * reconciling anything. The next sign-in under the new mode clears them,
     * and a session established before it is re-decided at once.
     */
    public function test_a_sign_in_under_a_mode_that_maps_no_groups_clears_them(): void
    {
        $identity = $this->reader();
        $session = $this->sessionFor($identity);
        $this->assertSame(AccessLevel::Members, $this->levelOf($session));

        $audited = fn (): int => DB::table('audit_events')
            ->where('action', 'reader.identity.groups_reconciled')
            ->where('subject_id', $identity->id)
            ->count();
        $before = $audited();

        app(ReaderProvisioning::class)->provision(
            binding: $this->binding($this->bindingId, ['provisioning' => ProvisioningMode::CreateReader->value]),
            mode: ProvisioningMode::CreateReader,
            claims: ['sub' => 'dana', 'memberOf' => [self::READERS_GROUP]],
            groupsClaim: 'memberOf',
        );

        $this->assertSame([], $this->groupsOf($identity), '🛑 RM-224: the stale groups survived the switch');
        $this->assertSame(AccessLevel::Authenticated, $this->levelOf($session));
        $this->assertSame($before + 1, $audited(), 'the clearing is audited, as every reconciliation is');
    }

    /**
     * 🛑 RM-223, decided without a directory: an entry gone from it ends the
     * reader's sessions, at the instant given, audited with its binding and
     * count, with the epochs bumped — and the identity is not deprovisioned,
     * because a moved entry looks the same at its old DN.
     *
     * `LdapDirectoryTest` proves the same against a real OpenLDAP; this is the
     * proof that runs where no directory does.
     */
    public function test_an_entry_gone_from_the_directory_ends_the_readers_sessions(): void
    {
        $identity = $this->reader();
        $session = $this->sessionFor($identity);
        $at = time() - 600;

        /*
         * No groups to begin with, so clearing them changes nothing and bumps
         * no epoch: the bump measured below is the session ending's own.
         */
        $this->update($identity, ['reader_groups' => '[]']);
        $identity = $this->fresh($identity);

        /*
         * A second project in the binding's scope, where the reader holds no
         * session. Ending sessions bumps only the projects that had one; the
         * scope-wide bump is what reaches a grant the reader still holds on
         * any other, as {@see ReaderProvisioning::withdraw()} does.
         */
        $other = Project::query()->create([
            'organisation_id' => $this->project->organisation_id,
            'name' => 'Other',
            'slug' => 'other-'.bin2hex(random_bytes(4)),
            'visibility' => 'members',
        ]);
        $epochOf = static fn (): int => (int) DB::table('projects')->where('id', $other->id)->value('identity_epoch');
        $epoch = $epochOf();

        app(ReaderProvisioning::class)->reconcileBetweenSignIns(
            binding: $this->binding($this->bindingId),
            mode: ProvisioningMode::CreateReaderAndMapGroups,
            identity: $identity,
            claims: [],
            groupsClaim: 'memberOf',
            entry: null,
            now: $at,
        );

        $row = DB::table('docs_sessions')->where('id', $session->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(date('Y-m-d H:i:s', $at), substr((string) $row->revoked_at, 0, 19), '🛑 the session outlived its entry, or ended at the wrong instant');
        $this->assertSame(ReaderProvisioning::ENTRY_GONE, $row->revoked_reason);
        $this->assertSame([], $this->groupsOf($identity));
        $this->assertNull($this->fresh($identity)->deprovisioned_at, '🛑 a moved entry would be locked out for good');
        $this->assertGreaterThan($epoch, $epochOf(), '🛑 a project in the binding\'s scope kept a grant the vanished entry could still use');

        $audit = DB::table('audit_events')
            ->where('action', 'reader.identity.directory_entry_gone')
            ->where('subject_id', $identity->id)
            ->first();
        $this->assertNotNull($audit);
        $payload = json_decode((string) $audit->payload, true);
        $this->assertSame(['binding' => Uuid::toText($this->bindingId), 'sessions_revoked' => 1], $payload);
    }

    /** An entry that is there, even one vouching for no group, ends nothing. */
    public function test_an_entry_still_there_ends_no_session(): void
    {
        $identity = $this->reader();
        $session = $this->sessionFor($identity);

        app(ReaderProvisioning::class)->reconcileBetweenSignIns(
            binding: $this->binding($this->bindingId),
            mode: ProvisioningMode::CreateReaderAndMapGroups,
            identity: $identity,
            claims: ['sub' => 'dana'],
            groupsClaim: 'memberOf',
            entry: ['uid' => ['dana']],
        );

        $this->assertNull(DB::table('docs_sessions')->where('id', $session->id)->value('revoked_at'));
    }

    /**
     * RM-224 between sign-ins: under a mode that maps no groups, the re-read
     * clears them too, at the instant given.
     */
    public function test_a_re_read_under_a_mode_that_maps_no_groups_clears_them(): void
    {
        $identity = $this->reader();
        $at = time() - 600;

        app(ReaderProvisioning::class)->reconcileBetweenSignIns(
            binding: $this->binding($this->bindingId, ['provisioning' => ProvisioningMode::CreateReader->value]),
            mode: ProvisioningMode::CreateReader,
            identity: $identity,
            claims: ['sub' => 'dana', 'memberOf' => [self::READERS_GROUP]],
            groupsClaim: 'memberOf',
            entry: ['uid' => ['dana']],
            now: $at,
        );

        $this->assertSame([], $this->groupsOf($identity), '🛑 the stale groups survived the re-read');
        $this->assertSame(
            date('Y-m-d H:i:s', $at),
            substr((string) DB::table('reader_identities')->where('id', $identity->id)->value('updated_at'), 0, 19),
        );
    }

    // ------------------------------------------------------------ the re-read

    /** Not due: the directory is not asked, and nothing is recorded. */
    public function test_a_confirmation_that_is_not_due_asks_no_directory(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: 10);
        $before = $this->checkedAt($identity);

        app(DirectoryGroups::class)->refresh($identity->id);

        $this->assertSame($before, $this->checkedAt($identity));
        $this->assertSame(0, $this->directoryRefusals(), 'a confirmation ten seconds old was re-read');
    }

    /**
     * 🛑 The serving path's own session step re-reads a reader whose
     * confirmation is due — the call that turns the bound from "until the next
     * sign-in" into "until the next grant".
     *
     * The fixture's binding holds no service-account password, so the re-read
     * is refused before any socket opens, and the refusal is the evidence it
     * was attempted. And a single failed re-read does not strip the reader:
     * the confirmation is not yet past the bound, so they stay at `members`.
     */
    public function test_the_session_step_re_reads_the_directory_once_the_confirmation_is_due(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: DirectoryGroups::RECHECK_AFTER_SECONDS + 1);
        $before = $this->checkedAt($identity);

        $established = app(ReaderSessions::class)->establish(
            $this->project,
            $this->domainId,
            $identity,
            combinedEpoch: 0,
        );

        app(ReaderResolver::class)->establish(
            Request::create('https://'.$this->host.'/', 'GET', [], [ReaderCookies::SESSION => $established['handle']]),
            $this->domainId,
            $this->snapshot(),
        );

        $this->assertSame(1, $this->directoryRefusals(), 'the session step did not ask the directory');
        $this->assertSame($before, $this->checkedAt($identity), 'a refused re-read recorded a confirmation');
        $this->assertSame(AccessLevel::Members, $this->levelOf($established['session']));
    }

    /**
     * 🛑 An erased entry stops the re-read without asking anybody, and the
     * groups then lapse — §8.22.7's erasure narrows access, never widens it.
     */
    public function test_an_erased_entry_confirms_nothing_and_asks_no_directory(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: DirectoryGroups::RECHECK_AFTER_SECONDS + 1);
        $session = $this->sessionFor($identity);

        /* What `docup:erase --reader` does to the column, per the personal-data register. */
        $this->update($identity, ['sealed_directory_dn' => null]);

        $before = $this->checkedAt($identity);

        app(DirectoryGroups::class)->refresh($identity->id);

        $this->assertSame($before, $this->checkedAt($identity));
        $this->assertSame(0, $this->directoryRefusals(), 'an erased entry is not an operator fault');

        $this->confirm($identity, secondsAgo: DirectoryGroups::LAPSE_AFTER_SECONDS + 1);

        $this->assertSame(AccessLevel::Authenticated, $this->levelOf($session));
    }

    /** §8.12.19: a binding that is not active vouches for no group, so nothing is confirmed. */
    public function test_a_binding_that_is_not_active_confirms_nothing(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: DirectoryGroups::RECHECK_AFTER_SECONDS + 1);
        $before = $this->checkedAt($identity);

        DB::table('auth_provider_bindings')->where('id', $this->bindingId)->update(['state' => 'disabled']);

        app(DirectoryGroups::class)->refresh($identity->id);

        $this->assertSame($before, $this->checkedAt($identity));
        $this->assertSame(0, $this->directoryRefusals());
    }

    /**
     * 🛑 A binding switched away from mapping groups confirms none, so the
     * groups it mapped before the switch lapse rather than being vouched for
     * by a directory nobody asked about them.
     *
     * The binding here holds no service-account password: a re-read that got
     * past the mode would be refused for it, so a return without a refusal
     * shows nothing was read.
     */
    public function test_a_binding_that_no_longer_maps_groups_still_asks_the_directory(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: DirectoryGroups::RECHECK_AFTER_SECONDS + 1);

        /*
         * 🛑 RM-510: it goes to the directory, whose answer decides whether
         * the reader's sessions go on, groups or not. The fixture holds no
         * service-account password, so the refusal is the proof it asked.
         * `LdapDirectoryTest` proves the rest against a real directory.
         */
        try {
            app(LdapAuthenticator::class)->reconfirm(
                $this->binding($this->bindingId, ['provisioning' => ProvisioningMode::CreateReader->value]),
                $this->fresh($identity),
            );
            $this->fail('a binding that maps no groups did not ask the directory');
        } catch (LdapRefused $refused) {
            $this->assertSame(LdapRejection::BindCredentialsMissing, $refused->rejection);
        }
    }

    /**
     * 🛑 §9.1.7, RM-291: an entry sealed before the upgrade still opens, and
     * one copied from another reader's row does not.
     *
     * The refusals tell the two apart. With an entry to look for, the re-read
     * goes on to the service account's password, which the fixture has none of.
     */
    public function test_an_entry_opens_whenever_it_was_sealed_and_only_for_its_own_reader(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: 0);
        $anothers = (new EnvelopeEncrypter(EnvelopeCipher::directoryEntryAad(Uuid::v7())))->encrypt(self::DANA_DN);

        foreach ([
            [Crypt::encryptString(self::DANA_DN), LdapRejection::BindCredentialsMissing],
            [$anothers, LdapRejection::SubjectNotFound],
        ] as [$sealed, $expected]) {
            $this->update($identity, ['sealed_directory_dn' => $sealed]);

            try {
                app(LdapAuthenticator::class)->reconfirm($this->binding($this->bindingId), $this->fresh($identity));

                $this->fail('a re-read with no service account password was not refused');
            } catch (LdapRefused $refused) {
                $this->assertSame($expected, $refused->rejection);
            }
        }
    }

    /** 🛑 One binding's directory never decides another binding's reader. */
    public function test_a_reader_is_not_reconfirmed_through_another_binding(): void
    {
        $identity = $this->directoryReader(confirmedSecondsAgo: 0);

        try {
            app(LdapAuthenticator::class)->reconfirm($this->binding(Uuid::v7()), $this->fresh($identity));

            $this->fail('a reader was re-read through a binding that did not vouch for them');
        } catch (LdapRefused $refused) {
            $this->assertSame(LdapRejection::SubjectNotFound, $refused->rejection);
        }

        $this->assertSame(['docs-readers'], $this->groupsOf($identity));
    }

    // ------------------------------------------------------------ the plumbing

    /** A reader in the mapped group, through §8.13.7's own provisioning path. */
    private function reader(): ReaderIdentity
    {
        return app(ReaderProvisioning::class)->provision(
            binding: $this->binding($this->bindingId),
            mode: ProvisioningMode::CreateReaderAndMapGroups,
            claims: ['sub' => 'dana', 'memberOf' => [self::READERS_GROUP]],
            groupsClaim: 'memberOf',
        );
    }

    /** The same reader, with the entry and confirmation an LDAP sign-in records. */
    private function directoryReader(int $confirmedSecondsAgo): ReaderIdentity
    {
        $identity = $this->reader();

        $this->update($identity, ['sealed_directory_dn' => (new EnvelopeEncrypter(EnvelopeCipher::directoryEntryAad($identity->id)))->encrypt(self::DANA_DN)]);
        $this->confirm($identity, secondsAgo: $confirmedSecondsAgo);

        return $identity;
    }

    private function confirm(ReaderIdentity $identity, int $secondsAgo): void
    {
        $this->update($identity, ['directory_checked_at' => date('Y-m-d H:i:s.v', time() - $secondsAgo)]);
    }

    /** @param array<string, mixed> $values */
    private function update(ReaderIdentity $identity, array $values): void
    {
        $this->context->acrossAllOrganisations(
            static fn (): int => DB::table('reader_identities')->where('id', $identity->id)->update($values),
        );
    }

    private function fresh(ReaderIdentity $identity): ReaderIdentity
    {
        $fresh = $this->context->acrossAllOrganisations(
            static fn (): ?ReaderIdentity => ReaderIdentity::query()->whereKey($identity->id)->first(),
        );

        $this->assertNotNull($fresh, 'the identity vanished');

        return $fresh;
    }

    private function checkedAt(ReaderIdentity $identity): ?string
    {
        $value = $this->context->acrossAllOrganisations(
            static fn (): mixed => DB::table('reader_identities')->where('id', $identity->id)->value('directory_checked_at'),
        );

        return is_string($value) ? $value : null;
    }

    /** @return list<string> */
    private function groupsOf(ReaderIdentity $identity): array
    {
        // RM-817: stored per organisation; these are the fixture organisation's.
        return ReaderGroups::namesFor($this->fresh($identity)->reader_groups, $this->organisationId);
    }

    private function sessionFor(ReaderIdentity $identity): SessionRecord
    {
        return app(ReaderSessions::class)->establish(
            $this->project,
            $this->domainId,
            $identity,
            combinedEpoch: 0,
        )['session'];
    }

    private function levelOf(SessionRecord $session): AccessLevel
    {
        return app(ReaderSessions::class)->contextFor($session, $this->project)->level;
    }

    /** `ldap.*` refusals recorded against this file's binding: the trace of a re-read attempted. */
    private function directoryRefusals(): int
    {
        return DB::table('audit_events')
            ->where('subject_type', 'auth_provider_binding')
            ->where('subject_id', $this->bindingId)
            ->where('action', 'like', 'ldap.%')
            ->count();
    }

    private function snapshot(): SnapshotProject
    {
        return new SnapshotProject(
            id: (string) $this->project->id,
            slug: (string) $this->project->slug,
            urlPrefix: null,
            versioningScheme: 'lang_and_version',
            routingEpoch: 0,
            visibility: 'members',
            chromeMode: 'docup',
            defaultVersionId: null,
            organisationId: (string) $this->project->organisation_id,
        );
    }

    /**
     * @param  string  $id  raw 16 bytes
     * @param  array<string, mixed>  $overrides
     */
    private function binding(string $id, array $overrides = []): BindingContext
    {
        return new BindingContext(
            id: $id,
            type: 'ldap',
            name: 'Directory groups fixture',
            config: [...$this->config(), ...$overrides],
            state: BindingState::Active,
        );
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return [
            /* Never dialled: see `setUp()`. Loopback, so a mistake fails fast rather than waiting on DNS. */
            'uri' => 'ldaps://127.0.0.1:1',
            'base_dn' => 'dc=docup,dc=test',
            'user_filter' => '(&(objectClass=inetOrgPerson)(uid={username}))',
            'bind_dn' => 'cn=svc-docup,dc=docup,dc=test',
            'subject_attribute' => 'uid',
            'groups_attribute' => 'memberOf',
            'display_attribute' => 'cn',
            'provisioning' => ProvisioningMode::CreateReaderAndMapGroups->value,
        ];
    }
}
