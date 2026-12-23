<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Drivers\PasswordDriver;
use App\Auth\Providers\Federation\ReaderSubject;
use App\Auth\Providers\ReaderPresentation;
use App\Models\Project;
use App\Models\ReaderIdentity;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.12.16's password credential, exchanged once for a reader session
 * (RM-51 C-05).
 *
 * Before this class a `password` binding was satisfied by a `docup_password`
 * parameter read on every request, so a browser reader had to put the shared
 * secret in every URL — and from there into proxy logs, history and `Referer`.
 * Now the dashboard's credential page checks the password once and the reader
 * leaves with a session, exactly as an LDAP reader does: later requests carry
 * a session cookie and a grant, and no password.
 *
 * 🛑 **One reader identity per sign-in**, never one per binding. A session is
 * established for a subject, and {@see ReaderSessions::establish()} ends that
 * subject's other sessions on the same origin ("superseded") — which is right
 * for a person and wrong for a shared password: with one identity for "holders
 * of the password", the second reader to sign in would sign the first out. An
 * identity here records nothing about anybody. Its subject is random, its label
 * is the word "Password", and its binding is what makes the session satisfy a
 * rule that names the binding ({@see PasswordDriver::attempt()}).
 *
 * 🛑 **A new password ends every session the old one opened**
 * ({@see self::endSessions()}, called by {@see Bindings::setSecrets()}).
 * A shared password is rotated precisely to shut out the people who had it;
 * a session that outlived the rotation would make the rotation a formality.
 */
final readonly class PasswordReaders
{
    /** The label every password identity carries; it names a method, not a person. */
    public const string LABEL = 'Password';

    /**
     * @param  PasswordDriver  $driver  checks a typed password against the binding
     * @param  ReaderSessions  $sessions  ends a password identity's sessions when it
     *                                    is revoked
     * @param  OrganisationContext  $context  identities are read across organisations
     */
    public function __construct(
        private PasswordDriver $driver,
        private ReaderSessions $sessions,
        private OrganisationContext $context,
    ) {}

    /**
     * Check a typed password against the binding and, if it is right, return
     * the identity the session will be established for.
     *
     * 🛑 The check is the driver's own {@see PasswordDriver::attempt()}, with
     * its throttle and its Argon2id comparison, not a second copy of them. Two
     * implementations of "is this the password" would drift, and the one that
     * drifted would be the one an attacker used.
     *
     * @param  BindingContext  $binding  a usable `password` binding resolved
     *                                   through §8.12.3, or for an agent's
     *                                   reader one of {@see Bindings::forAgents()}
     * @param  Project|null  $project  the project the reader is signing in to;
     *                                 null for an agent's reader, whose grant
     *                                 reaches the organisation (§8.24.8)
     * @param  string|null  $organisationId  raw 16 bytes, for an installation
     *                                       binding with no project
     * @return ReaderIdentity|null null for every failure alike: a wrong
     *                             password, a throttled client, a binding with
     *                             no password set
     */
    public function signIn(BindingContext $binding, ?Project $project, string $password, ?string $address, ?string $organisationId = null): ?ReaderIdentity
    {
        if ($binding->type !== PasswordDriver::type() || $password === '') {
            return null;
        }

        $result = $this->driver->attempt($binding, new ReaderPresentation(
            password: $password,
            remoteAddress: $address,
        ));

        if (! $result->satisfied) {
            return null;
        }

        $id = Uuid::toBytes(Uuid::v7());
        $now = date('Y-m-d H:i:s.v');

        /*
         * 🛑 A random subject, so no two sign-ins share an identity (see the
         * class comment). Keyed through {@see ReaderSubject} like every other
         * subject, so the column holds what it always holds: a digest.
         */
        $subject = ReaderSubject::candidates($binding->id, 'password:'.SecretToken::generate('docup_pwr'))[0];

        $organisationId = $binding->organisationId ?? $project->organisation_id ?? $organisationId;

        $identity = $this->context->acrossAllOrganisations(
            static function () use ($id, $organisationId, $binding, $subject, $now): ReaderIdentity {
                $identity = new ReaderIdentity;

                $identity->forceFill([
                    'id' => $id,
                    'organisation_id' => $organisationId,
                    'binding_id' => $binding->id,
                    'subject_hash' => $subject,
                    'display_label' => self::LABEL,
                    'last_seen_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->save();

                return $identity;
            },
        );

        Audit::record(
            action: 'reader.password.signed_in',
            actorType: ActorType::System,
            organisationId: $organisationId,
            subjectType: 'reader_identity',
            subjectId: $id,
            payload: ['binding' => Uuid::toText($binding->id), 'project' => $project === null ? 'agent' : Uuid::toText($project->id)],
        );

        return $identity;
    }

    /**
     * End every reader session a password binding's old password opened.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @return int the number of sessions ended
     */
    public function endSessions(string $bindingId, string $reason = 'password_changed'): int
    {
        // RM-494: one statement, not one per identity (ReaderSessions::revokeBinding()).
        $ended = $this->sessions->revokeBinding($bindingId, $reason);

        if ($ended > 0) {
            Audit::record(
                action: 'reader.password.sessions_ended',
                actorType: ActorType::System,
                subjectType: 'auth_provider_binding',
                subjectId: $bindingId,
                payload: ['sessions' => $ended, 'reason' => $reason],
            );
        }

        return $ended;
    }

    /**
     * Forget the identities shared-password sign-ins left behind (RM-494).
     *
     * Each sign-in makes a new identity with a random subject, so one with
     * no live session will never be used again: nothing can sign in as it.
     * Kept for a day after it was last seen, so a sign-in that is still
     * completing keeps its row, and never while an agent connection or an
     * authorization in flight still names it.
     *
     * @return int the number of identities removed
     */
    public function sweep(?int $now = null): int
    {
        $cutoff = date('Y-m-d H:i:s.v', ($now ?? time()) - 86_400);

        $bindings = Bindings::idsOfType(PasswordDriver::type());

        if ($bindings === []) {
            return 0;
        }

        return $this->context->acrossAllOrganisations(static fn (): int => DB::table('reader_identities')
            ->whereIn('binding_id', $bindings)
            ->where('last_seen_at', '<', $cutoff)
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('docs_sessions')
                ->whereColumn('docs_sessions.reader_identity_id', 'reader_identities.id')
                ->whereNull('docs_sessions.revoked_at'))
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('oauth_grants')
                ->whereColumn('oauth_grants.reader_identity_id', 'reader_identities.id'))
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('oauth_authorization_codes')
                ->whereColumn('oauth_authorization_codes.reader_identity_id', 'reader_identities.id'))
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('oauth_pending_authorizations')
                ->whereColumn('oauth_pending_authorizations.reader_identity_id', 'reader_identities.id'))
            ->delete());
    }

    /**
     * Whether any reader identity exists for a binding; for tests and `doctor`.
     *
     * @param  string  $bindingId  raw 16 bytes
     */
    public function identitiesFor(string $bindingId): int
    {
        return $this->context->acrossAllOrganisations(
            static fn (): int => DB::table('reader_identities')->where('binding_id', $bindingId)->count(),
        );
    }
}
