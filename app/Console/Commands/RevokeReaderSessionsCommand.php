<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ReaderIdentity;
use App\Models\User;
use App\Readers\ReaderSessions;
use App\Support\Uuid;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * End reader sessions now (§8.12.15, RM-373).
 *
 * An operator who learns that a reader's account is compromised, or that a
 * private project leaked, had nothing to end those sessions with: the old
 * guides said "revoke the reader identity", which no command, API call or
 * page offered. Three ways to name what to end:
 *
 * - `--project=<slug or id>`: every reader session on the project;
 * - `--identity=<id>`: every session one reader identity holds, anywhere;
 * - `--binding=<id> --subject=<subject>`: the same, for the reader a binding
 *   knows by that subject (an email address or a username), because identities
 *   are stored by a keyed digest and an operator knows the subject, not the id.
 *
 * Each ends the sessions at once (the identity epoch is bumped, so a reader's
 * next request is refused) and is audited. Nothing else changes: the reader
 * can sign in again unless their account is also removed at the identity
 * provider or the binding's password is changed.
 */
final class RevokeReaderSessionsCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:readers:revoke
        {--project= : End every reader session on this project (organisation/project, its id, or a slug only one organisation uses)}
        {--identity= : End every session this reader identity holds (its id)}
        {--binding= : With --subject: the binding that knows the reader (its id)}
        {--subject= : With --binding: the reader as the binding knows them, such as an email address}
        {--user= : End every documentation session this dashboard user holds (their email address)}
        {--reason=operator_revoke : Recorded with each ended session and in the audit log}';

    protected $description = 'End reader sessions now: every one on a project, every one a reader holds, or every one a dashboard user holds';

    /** End the sessions the options name, and say how many. */
    public function handle(ReaderSessions $sessions, OrganisationContext $context): int
    {
        $reason = mb_substr(trim((string) $this->option('reason')), 0, 64);
        $reason = $reason === '' ? 'operator_revoke' : $reason;
        $project = $this->stringOption('project');
        $identity = $this->stringOption('identity');
        $binding = $this->stringOption('binding');
        $subject = $this->stringOption('subject');
        $user = $this->stringOption('user');

        $named = count(array_filter([$project !== null, $identity !== null, $binding !== null || $subject !== null, $user !== null]));

        if ($named !== 1 || (($binding === null) !== ($subject === null))) {
            $this->error('Name exactly one of: --project, --identity, --user, or --binding with --subject.');

            return self::INVALID;
        }

        if ($user !== null) {
            // RM-491: one person's sessions, on every project, as a password change ends them.
            $person = User::query()->where('email', $user)->first();

            if (! $person instanceof User) {
                $this->error('No dashboard user has that email address.');

                return self::FAILURE;
            }

            $this->line('sessions_revoked='.$sessions->revokeUser($person, $reason));

            return self::SUCCESS;
        }

        if ($project !== null) {
            /*
             * 🛑 One project, or none (RM-639, §8.12.15). Slugs are unique per
             * organisation only, and a bare slug picked whichever project the
             * database returned first: the wrong organisation's readers were
             * signed out while the leaked sessions stayed valid.
             */
            $resolved = $this->resolveProject($context, $project);

            if (! $resolved instanceof Project) {
                return self::FAILURE;
            }

            $owner = Organisation::query()->whereKey($resolved->organisation_id)->value('slug');
            $this->line('project='.(is_string($owner) ? $owner.'/' : '').$resolved->slug);
            $this->line('sessions_revoked='.$sessions->revokeProject($resolved, $reason));

            return self::SUCCESS;
        }

        $reader = $identity !== null
            ? $this->identity($context, $identity)
            : $this->bySubject($sessions, (string) $binding, (string) $subject);

        if (! $reader instanceof ReaderIdentity) {
            $this->error('No reader identity matches.');

            return self::FAILURE;
        }

        $this->line('sessions_revoked='.$sessions->revokeIdentity($reader, $reason));

        return self::SUCCESS;
    }

    private function identity(OrganisationContext $context, string $id): ?ReaderIdentity
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        return $context->acrossAllOrganisations(
            static fn (): ?ReaderIdentity => ReaderIdentity::query()->find(Uuid::toBytes($id)),
        );
    }

    private function bySubject(ReaderSessions $sessions, string $binding, string $subject): ?ReaderIdentity
    {
        return Str::isUuid($binding) ? $sessions->identityBySubject(Uuid::toBytes($binding), $subject) : null;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
