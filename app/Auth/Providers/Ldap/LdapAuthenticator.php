<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Ldap;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Federation\ProvisioningMode;
use App\Auth\Providers\Federation\ProvisioningRefused;
use App\Auth\Providers\Federation\ReaderProvisioning;
use App\Auth\Providers\Federation\ReaderSubject;
use App\Credentials\EnvelopeCipher;
use App\Credentials\EnvelopeEncrypter;
use App\Models\ReaderIdentity;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * §8.12.18's LDAP sign-in, orchestrated once.
 *
 * 🛑 **The only place in DocUp where a reader's directory password is
 * handled.** {@see LdapDriver} deliberately holds none of this: its
 * `attempt()` is satisfied by a *session*, because binding on every reader
 * request would put the password on every request and a directory round-trip
 * in front of every page. The bind happens here, once, and §8.12.10's handoff
 * carries it afterwards.
 *
 * The protocol requirements are not restated here either — they live in
 * {@see LdapConnection} and {@see LdapFilter}, with no options to weaken. What
 * this class owns is the **order** of the three steps and what each failure is
 * allowed to tell the reader.
 *
 * ## 🛑 Search, then bind — and never the other way round
 *
 * A reader types a username, not a DN. The service account searches for the
 * entry, and the reader's password is then verified by binding **as the DN the
 * directory returned**. Building a DN by interpolating the username into a
 * template is the alternative, and it is wrong twice over: it assumes a flat
 * directory, and `ldap_bind()` with a crafted value is how an injected DN
 * authenticates as somebody else.
 *
 * ## 🛑 Not found and wrong password are the same answer
 *
 * {@see self::authenticate()} throws {@see LdapRefused} for both, and the
 * caller is given no way to tell them apart. The reason is not politeness:
 * a form that said "no such user" would be a **username oracle against the
 * operator's own directory**, readable by anyone who can reach the sign-in
 * page, and the thing it enumerates is the employee list. §8.12.23's
 * disclosure rule says the same thing about 404-versus-401, and the reasoning
 * transfers intact.
 *
 * 🛑 And the search result is **not** short-circuited: when no entry matches,
 * the password is still checked against a DN that cannot bind, so the two
 * paths both pay for one directory round-trip. This is a narrowing of the
 * timing signal, not a constant-time guarantee — a remote directory's own
 * latency is not ours to flatten — and saying so is the point of this
 * paragraph, because a comment claiming constant time would be read as one.
 *
 * ## 🛑 And the one read that needs no password (C-15)
 *
 * A sign-in is the only moment a reader's password reaches DocUp, but it need
 * not be the only moment the directory is asked about them. §8.13.7 reconciles
 * groups "on every login", and for a protocol that hands over facts only at a
 * login that is the whole of what can be done. A directory is different: the
 * service account can read the reader's entry again at any time. So a sign-in
 * through a binding that maps groups records **which entry** it read, and
 * {@see self::reconfirm()} reads that entry again for {@see DirectoryGroups},
 * which is how a group removed in the directory leaves the reader before they
 * next sign in.
 */
final readonly class LdapAuthenticator implements ReaderDirectory
{
    /**
     * 🛑 A DN that exists in no directory, used to spend the same bind a real
     * reader's password would.
     *
     * `cn=` with an empty value is syntactically a DN and semantically
     * nothing: RFC 4514 permits the empty attribute value, every directory
     * parses it, and none of them has an entry at it. A random DN would also
     * work and would be worse — it would occasionally name something.
     */
    private const string NO_SUCH_DN = 'cn=,dc=invalid';

    /**
     * @param  ReaderProvisioning  $provisioning  the reader a bind vouches for, and
     *                                            their groups
     * @param  OrganisationContext  $context  identities are read across organisations
     */
    public function __construct(
        private ReaderProvisioning $provisioning,
        private OrganisationContext $context,
    ) {}

    /**
     * Authenticate a reader against the directory this binding names.
     *
     * @param  string  $username  as the reader typed it; escaped by
     *                            {@see LdapFilter::build()} before it reaches
     *                            the directory and never used to build a DN
     *
     * @throws LdapRefused when the extension is absent, the directory is
     *                     unreachable, its TLS cannot be verified, the service
     *                     account cannot bind, the search fails or is
     *                     ambiguous, or the reader's credentials do not verify
     *                     — the last of which deliberately covers both "no
     *                     such entry" and "wrong password"
     * @throws ProvisioningRefused when the
     *                             binding's provisioning mode refuses this reader
     */
    public function authenticate(BindingContext $binding, string $username, string $password): ReaderIdentity
    {
        $entry = $this->vouch($binding, $username, $password);
        $groupsAttribute = $binding->string('groups_attribute') ?? 'memberOf';

        $mode = ProvisioningMode::fromConfig($binding->string('provisioning'));

        $identity = $this->provisioning->provision(
            binding: $binding,
            mode: $mode,
            claims: $entry['claims'],
            groupsClaim: $groupsAttribute,
        );

        /*
         * 🛑 C-15: the entry this sign-in read, and that it is current as of
         * now, so {@see DirectoryGroups} can ask again before the reader signs
         * in again, and knows when it last did.
         *
         * For every LDAP binding, not only one that maps groups (RM-510).
         * The same re-read ends the sessions of an entry gone from the
         * directory (RM-223), and a leaver under the default `create_reader`
         * kept reading for up to a day because no entry was on record to ask
         * about. The DN is personal data, sealed, and now it buys something.
         */
        $this->recordConfirmation($identity, $entry['dn'], time());

        return $identity;
    }

    /**
     * Check a username and password as a reader's sign-in would, and keep
     * nothing: §8.12.19's test login (RM-437).
     *
     * @throws LdapRefused as {@see self::authenticate()}
     */
    public function check(BindingContext $binding, string $username, string $password): void
    {
        $this->vouch($binding, $username, $password);
    }

    /**
     * What the directory says about a person who has just proved who they are.
     *
     * @return array{dn: string, claims: array<string, string|list<string>>}
     *
     * @throws LdapRefused as {@see self::authenticate()}
     */
    private function vouch(BindingContext $binding, string $username, string $password): array
    {
        $uri = $this->required($binding, 'uri');
        $subjectAttribute = $binding->string('subject_attribute') ?? 'uid';
        $groupsAttribute = $binding->string('groups_attribute') ?? 'memberOf';
        $displayAttribute = $binding->string('display_attribute') ?? 'cn';

        $connection = LdapConnection::open(
            $uri,
            $this->required($binding, 'bind_dn'),
            $binding->secret('bind_password') ?? '',
        );

        try {
            $entry = $this->lookUp(
                connection: $connection,
                baseDn: $this->required($binding, 'base_dn'),
                filter: LdapFilter::build($this->required($binding, 'user_filter'), ['username' => $username]),
                attributes: array_values(array_unique([$subjectAttribute, $groupsAttribute, $displayAttribute])),
            );
        } finally {
            /*
             * Closed before the reader's own bind, not after. The service
             * account's handle has nothing left to do, and a connection held
             * open across a second bind is the shape that invites somebody to
             * re-use it — which {@see LdapConnection::verifyPassword()}
             * explains is how the service account's privileges get left behind.
             */
            $connection->close();
        }

        if (! LdapConnection::verifyPassword($uri, $entry['dn'], $password)) {
            throw LdapRefused::of(LdapRejection::CredentialsRejected);
        }

        /*
         * 🛑 A reader whose entry was not found reaches this line having spent
         * a real bind, and is refused here rather than earlier. See the class
         * note: the refusal must not say which of the two it was.
         */
        if ($entry['found'] === false) {
            throw LdapRefused::of(LdapRejection::CredentialsRejected);
        }

        $subject = $this->firstValue($entry['attributes'], $subjectAttribute);

        if ($subject === null) {
            /*
             * 🛑 The configured subject attribute is empty on this entry, and
             * that is a refusal rather than a fallback to the DN or to an
             * email. §8.12.1 keys reader identities on `(binding_id,
             * subject_hash)` and forbids email for linking; a silent fallback
             * would key two readers on whatever the fallback happened to
             * share.
             */
            throw LdapRefused::of(
                LdapRejection::SubjectNotFound,
                'the entry carries no `'.$subjectAttribute.'`',
            );
        }

        $claims = ['sub' => $subject];

        /*
         * 🛑 Keyed by the OPERATOR's spelling, and read by the DIRECTORY's.
         *
         * {@see LdapConnection::findOne()} returns attributes keyed in lower
         * case, because `ldap_get_entries()` lowercases them -- LDAP attribute
         * names are case-insensitive by RFC 4512 and the extension picks one
         * spelling. The operator, meanwhile, configured `memberOf`, and
         * `GroupMappings::assertedGroups()` looks the claim up by the name this
         * driver reports. So the two spellings are reconciled exactly here, and
         * {@see self::firstValue()} and {@see self::valuesOf()} are that seam.
         *
         * 🛑 Measured against a real directory: `uid` and `cn` are already
         * lower case and worked by luck, and `memberOf` did not -- so every
         * group arrived empty while the subject and the display name arrived
         * fine. Eight tests passed and the two about groups failed, which is a
         * much better outcome than the reverse and is the reason this comment
         * names the mechanism rather than the symptom.
         *
         * The groups arrive as a list because §8.13.7 reads them as one, and
         * the display name as a string for the same reason SAML's does.
         */
        $groups = $this->valuesOf($entry['attributes'], $groupsAttribute);

        if ($groups !== []) {
            $claims[$groupsAttribute] = $groups;
        }

        $display = $this->firstValue($entry['attributes'], $displayAttribute);

        if ($displayAttribute !== $subjectAttribute && $display !== null) {
            $claims[$displayAttribute] = $display;

            // As `name` too, the claim ReaderSubject::displayLabel() reads.
            // Under `cn` alone the setting had no effect, and every LDAP
            // reader was listed as a digest (RM-787, B05-16).
            $claims['name'] = $display;
        }

        return ['dn' => $entry['dn'], 'claims' => $claims];
    }

    /**
     * 🛑 Read a signed-in reader's entry again, with the service account and
     * no password, and reconcile their groups to what it says now (C-15).
     *
     * Three outcomes, and the difference between the last two is the point:
     *
     * - the entry is there and is still this reader → its groups are
     *   reconciled, added **and** removed, through §8.13.7's one
     *   implementation, which moves `identity_epoch` if anything changed;
     * - the directory answers and the entry is gone, or now belongs to somebody
     *   else → the directory vouches for **no** group, and every one is
     *   removed the same way;
     * - the directory cannot be asked → {@see LdapRefused}, nothing is
     *   confirmed, and {@see DirectoryGroups} lets the groups lapse instead.
     *
     * A binding whose mode no longer maps groups is not asked at all, and
     * confirms nothing either, so groups it mapped before the change lapse.
     *
     * @param  int|null  $now  unix seconds; null reads the clock
     *
     * @throws LdapRefused when the directory could not be asked, or when this
     *                     identity has no entry on record to ask about — after
     *                     an erasure, or because it was sealed under a key this
     *                     installation no longer holds
     */
    public function reconfirm(BindingContext $binding, ReaderIdentity $identity, ?int $now = null): void
    {
        $now ??= time();

        /*
         * 🛑 The identity must be this binding's. A caller pairing a reader
         * with another binding would have that binding's directory decide
         * this reader's groups, so it is refused before anything is read.
         */
        if (! hash_equals($binding->id, (string) $identity->binding_id)) {
            throw LdapRefused::of(LdapRejection::SubjectNotFound, 'the identity belongs to another binding');
        }

        $mode = ProvisioningMode::fromConfig($binding->string('provisioning'));

        /*
         * 🛑 Read for every mode (RM-510): whether the entry is still there,
         * and still matches `active_filter`, decides whether the reader's
         * sessions go on, groups or not. A binding that maps no groups holds
         * none: {@see ReaderProvisioning::reconcileBetweenSignIns()} clears
         * whatever the column still holds from when it did, so the
         * confirmation recorded below vouches for no stale group.
         */
        $dn = self::openEntry($identity);

        if ($dn === null) {
            throw LdapRefused::of(LdapRejection::SubjectNotFound, 'no directory entry is on record for this reader');
        }

        $subjectAttribute = $binding->string('subject_attribute') ?? 'uid';
        $groupsAttribute = $binding->string('groups_attribute') ?? 'memberOf';

        $connection = LdapConnection::open(
            $this->required($binding, 'uri'),
            $this->required($binding, 'bind_dn'),
            $binding->secret('bind_password') ?? '',
        );

        try {
            /*
             * 🛑 RM-510: with the binding's `active_filter`, an entry that is
             * still there but disabled (Active Directory's flag, a locked
             * account) reads as gone, and its sessions end like a deleted one's.
             */
            $attributes = $connection->read(
                $dn,
                array_values(array_unique([$subjectAttribute, $groupsAttribute])),
                $binding->string('active_filter') ?? '(objectClass=*)',
            );
        } finally {
            $connection->close();
        }

        $claims = [];

        if ($attributes !== null) {
            $subject = $this->firstValue($attributes, $subjectAttribute);

            /*
             * 🛑 The entry at the recorded DN is believed only if its subject
             * still hashes to this identity's §8.12.1 key. A DN is a location,
             * not an identity: an entry renamed away and another created in
             * its place, or a row whose DN was copied from another reader's,
             * would otherwise lend this reader somebody else's groups. A
             * mismatch is treated as the reader being gone.
             */
            if ($subject !== null && self::isTheSameReader($binding, $identity, $subject)) {
                $claims = ['sub' => $subject];

                $groups = $this->valuesOf($attributes, $groupsAttribute);

                if ($groups !== []) {
                    $claims[$groupsAttribute] = $groups;
                }
            }
        }

        $this->provisioning->reconcileBetweenSignIns(
            binding: $binding,
            mode: $mode,
            identity: $identity,
            claims: $claims,
            groupsClaim: $groupsAttribute,
            // Null when the DN holds no entry, which ends the reader's sessions (RM-223).
            entry: $attributes,
            now: $now,
        );

        $this->recordConfirmation($identity, null, $now);
    }

    /**
     * Record that the directory answered for this reader now, and where.
     *
     * 🛑 The DN is sealed with the application key, never stored readable.
     * §8.12.1's `subject_hash` is keyed so that a copy of this table without
     * `APP_KEY` cannot say who reads what ({@see ReaderSubject}), and a
     * readable DN beside it — `uid=…,ou=people,…` usually spells the username
     * — would hand that answer back. Sealed, the row tells a copy nothing the
     * key does not, and an entry the installation can no longer open is
     * simply not re-read, which lets its groups lapse until the next sign-in
     * seals it again under the current key.
     *
     * @param  string|null  $dn  null keeps the entry already on record
     */
    private function recordConfirmation(ReaderIdentity $identity, ?string $dn, int $now): void
    {
        $updates = ['directory_checked_at' => date('Y-m-d H:i:s.v', $now)];

        if ($dn !== null) {
            $updates['sealed_directory_dn'] = self::sealerFor($identity)->encrypt($dn);
        }

        /*
         * 🛑 Across every organisation, for the reason
         * {@see ReaderProvisioning} spans: an installation binding's reader
         * has no organisation, and §8.2.1's global scope would otherwise hide
         * the row this write is for.
         */
        $this->context->acrossAllOrganisations(
            static function () use ($identity, $updates): void {
                $identity->forceFill($updates)->save();
            },
        );
    }

    /**
     * The recorded DN, or null when there is none this installation can open.
     *
     * 🛑 A seal that will not open is **not** an error to raise. It means the
     * entry was sealed under a key no longer configured, and the answer to
     * that is the one an erased entry gets: nothing is confirmed, the groups
     * lapse, and the reader's next sign-in records the entry again.
     */
    private static function openEntry(ReaderIdentity $identity): ?string
    {
        $sealed = $identity->sealed_directory_dn;

        if ($sealed === null || $sealed === '') {
            return null;
        }

        try {
            $dn = self::sealerFor($identity)->decrypt($sealed, unserialize: false);
        } catch (DecryptException) {
            return null;
        }

        return $dn === '' ? null : $dn;
    }

    /** Seals this reader's entry to their own row, under a key a rotation can re-wrap (§9.1.7). */
    private static function sealerFor(ReaderIdentity $identity): EnvelopeEncrypter
    {
        return new EnvelopeEncrypter(EnvelopeCipher::directoryEntryAad($identity->id));
    }

    /**
     * Whether a subject the directory returned is this identity's own,
     * under the current application key or a previous one.
     */
    private static function isTheSameReader(BindingContext $binding, ReaderIdentity $identity, string $subject): bool
    {
        $stored = (string) $identity->subject_hash;

        foreach (ReaderSubject::candidates($binding->id, $subject) as $candidate) {
            if (hash_equals($stored, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The entry, or a stand-in that spends the same bind as a real one.
     *
     * @param  list<string>  $attributes
     * @return array{dn: string, attributes: array<string, list<string>>, found: bool}
     *
     * @throws LdapRefused on any failure that is not "no such entry"
     */
    private function lookUp(
        LdapConnection $connection,
        string $baseDn,
        string $filter,
        array $attributes,
    ): array {
        try {
            $entry = $connection->findOne($baseDn, $filter, $attributes);

            return [...$entry, 'found' => true];
        } catch (LdapRefused $refused) {
            /*
             * 🛑 Only this one case is absorbed. `SubjectAmbiguous`,
             * `SearchFailed` and everything else propagate, because they are
             * the operator's faults and the audit chain is owed the reason —
             * and absorbing them would hide a misconfigured filter behind
             * "wrong password" for every reader at once.
             */
            if ($refused->rejection !== LdapRejection::SubjectNotFound) {
                throw $refused;
            }

            return ['dn' => self::NO_SUCH_DN, 'attributes' => [], 'found' => false];
        }
    }

    /**
     * Every value of one attribute, looked up by the directory's spelling.
     *
     * @param  array<string, list<string>>  $attributes
     * @return list<string>
     */
    private function valuesOf(array $attributes, string $name): array
    {
        return $attributes[mb_strtolower($name)] ?? [];
    }

    /**
     * The first value of one attribute, or null where it is absent or empty.
     *
     * @param  array<string, list<string>>  $attributes
     */
    private function firstValue(array $attributes, string $name): ?string
    {
        $value = $this->valuesOf($attributes, $name)[0] ?? null;

        return $value === '' ? null : $value;
    }

    /**
     * @throws LdapRefused when the binding lacks a value its own validation
     *                     required, which means the row was written by
     *                     something other than {@see LdapDriver::validate()}
     */
    private function required(BindingContext $binding, string $key): string
    {
        $value = $binding->string($key);

        if ($value === null || $value === '') {
            throw LdapRefused::of(LdapRejection::BindCredentialsMissing, 'the binding has no `'.$key.'`');
        }

        return $value;
    }
}
