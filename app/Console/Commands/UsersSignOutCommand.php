<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\User;
use App\Operations\OperatorAudit;
use App\Readers\ReaderSessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 End every session one person holds: the dashboard's and their reader
 * sessions on documentation (§8.13.3, ASVS V7.4.2 and V7.4.5; RM-716).
 *
 * No administrator could end a dashboard user's sessions. A person removed
 * from every role, or suspected of a stolen cookie, stayed signed in until
 * the idle timeout or the absolute lifetime. The dashboard's sessions are
 * rows in `sessions`, so deleting them ends each on its next request; the
 * reader sessions go through ReaderSessions, which moves the epoch that ends
 * the grants already in their cookies.
 */
final class UsersSignOutCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:users:sign-out
        {email : Whose sessions end}
        {--confirm : Actually end them; without this the command reports how many there are}';

    protected $description = 'End every dashboard and documentation session one person holds';

    /** End every session one person holds, now (§8.13.3). */
    public function handle(ReaderSessions $readers): int
    {
        $user = $this->resolveUser((string) $this->argument('email'));

        if (! $user instanceof User) {
            return self::FAILURE;
        }

        $dashboard = DB::table('sessions')->where('user_id', $user->id)->count();

        if ($this->option('confirm') !== true) {
            $this->components->warn(sprintf(
                'This signs the account out of %d dashboard session%s and every documentation session. Run it again with --confirm.',
                $dashboard,
                $dashboard === 1 ? '' : 's',
            ));

            return self::SUCCESS;
        }

        // §8.22.4: the change and its audit event commit together, or neither does.
        $documentation = DB::transaction(static function () use ($user, $readers): int {
            $ended = DB::table('sessions')->where('user_id', $user->id)->delete();
            $reader = $readers->revokeUser($user, 'operator_sign_out');

            OperatorAudit::record('user.sessions.ended', 'user', subjectId: $user->id, payload: [
                'dashboard' => (string) $ended,
                'documentation' => (string) $reader,
            ]);

            return $reader;
        });

        $this->components->info(sprintf('Signed out of %d dashboard and %d documentation session(s).', $dashboard, $documentation));

        return self::SUCCESS;
    }
}
