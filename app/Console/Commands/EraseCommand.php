<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\DataProtection\DataSubject;
use App\DataProtection\ErasureBoundary;
use App\DataProtection\Erasures;
use App\DataProtection\Jobs\EraseSubject;
use App\DataProtection\SubjectLookup;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:erase` — §8.22.9's erasure of platform personal data.
 *
 * 🛑 Phase 35's exit criterion: "`docup:erase` leaves no platform personal data
 * **while `audit:verify` still passes**." Both halves, and they pull in
 * opposite directions — §8.22.5's separation of the hashed chain from the
 * mutable `actor_labels` table is what makes them compatible, and
 * {@see Erasures} is where that shows.
 *
 * ## Why this refuses by default
 *
 * Erasure is irreversible and it is not a deletion: there is no recovery
 * window and no trash. §8.22.6's thirty days apply to a dashboard delete; this
 * command destroys now. So it prints what it would do, prints §8.22.9's
 * boundary, and does nothing until `--confirm`.
 *
 * 🛑 The boundary is printed BEFORE the confirmation rather than after the
 * work. The one thing an operator must understand before erasing somebody is
 * what erasure does not reach — a name committed into documentation content is
 * still published afterwards, and an operator who discovers that from a data
 * subject rather than from this command has been told something untrue by
 * omission.
 */
final class EraseCommand extends Command
{
    protected $signature = 'docup:erase
        {subject : An email address, or a UUID}
        {--reader : Treat the subject as a reader identity rather than a dashboard account}
        {--confirm : Actually erase, in a worker. Without this the command reports and stops}
        {--now : With --confirm, erase here instead and print the full report}
        {--json : Machine-readable output}';

    protected $description = 'Erase one subject\'s platform personal data, leaving the audit chain verifiable';

    /** Erase one subject's platform personal data, leaving the audit chain verifiable (§8.22.9). */
    public function handle(SubjectLookup $lookup, Erasures $erasures): int
    {
        $needle = $this->argument('subject');

        if ($needle === '') {
            $this->components->error('Give an email address or a UUID.');

            return self::INVALID;
        }

        $subject = $this->option('reader') === true
            ? DataSubject::ReaderIdentity
            : DataSubject::User;

        $found = $lookup->find($subject, $needle);

        if ($found === null) {
            $this->components->error(sprintf('No %s matches %s.', $subject->value, $needle));

            return self::FAILURE;
        }

        /*
         * 🛑 RM-498: erasure takes away the account's roles, so erasing the
         * last installation owner would leave nobody able to run the
         * installation. Refused before anything is rehearsed or queued.
         */
        $user = $subject === DataSubject::User ? User::query()->find($found['id']) : null;

        if ($user instanceof User && Erasures::isLastOwner($user)) {
            $this->components->error('This is the last installation owner. Make someone else an owner first, with docup:roles:assign.');

            return self::FAILURE;
        }

        if ($this->option('confirm') !== true) {
            return $this->rehearse($subject, $needle);
        }

        /*
         * RM-523: an address only invitations hold is erased at once. The
         * queued job finds its subject again by key, and this one's key names
         * no row, so queued it would erase nothing and say nothing.
         */
        if ($this->option('now') !== true && ($found['invited_only'] ?? false) !== true) {
            return $this->queue($subject, $found['id']);
        }

        $result = $erasures->erase(
            $subject,
            $found['id'],
            $found['email'],

            /*
             * No actor and no role: this is the console. §8.22's tombstone
             * takes a nullable `requested_by` precisely so that a command-line
             * erasure records "nobody was signed in" rather than attributing
             * it to the installation owner by default — a guess in an evidence
             * record is worse than a gap.
             */
            null,
            'console',
        );

        if ($this->option('json') === true) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        return $this->report($result);
    }

    /**
     * Hand the erasure to a worker, and say how to learn that it happened.
     *
     * @param  string  $subjectId  raw 16 bytes
     */
    private function queue(DataSubject $subject, string $subjectId): int
    {
        EraseSubject::dispatch($subject, $subjectId);

        $id = Uuid::toText($subjectId);

        if ($this->option('json') === true) {
            $this->line((string) json_encode(
                ['queued' => true, 'subject' => ['type' => $subject->value, 'id' => $id]],
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line(sprintf('  <fg=green>Queued</> the erasure of %s <options=bold>%s</>.', $subject->value, $id));
        $this->newLine();
        $this->line('  A worker erases it. The tombstone and the `user.erased` audit event record that it');
        $this->line('  happened, and a dashboard account holder gets a receipt by mail. A failure is logged');
        $this->line('  as `erasure.failed`. Use --now to erase here and read the full report.');
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Report what erasure would do, and stop.
     */
    private function rehearse(DataSubject $subject, string $needle): int
    {
        // Under --json, the rehearsal as an object: it printed prose only (RM-801, B25-14).
        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'erased' => false,
                'subject' => ['type' => $subject->value, 'match' => $needle],
                'reaches' => ErasureBoundary::STATEMENTS,
                'content_procedure' => ErasureBoundary::CONTENT_PROCEDURE,
                'next' => 'Re-run with --confirm to erase. There is no recovery window.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line(sprintf('  <fg=yellow>Not erased.</> %s matching <options=bold>%s</>.', $subject->value, $needle));
        $this->newLine();
        $this->line('  <options=bold>§8.22.9 — what erasure reaches</>');
        $this->newLine();

        $this->statements(ErasureBoundary::STATEMENTS);

        $this->line('  <options=bold>The content and git-provenance procedure, which is yours</>');
        $this->newLine();

        $this->statements(ErasureBoundary::CONTENT_PROCEDURE, true);

        $this->line('  Re-run with <options=bold>--confirm</> to erase. There is no recovery window.');
        $this->newLine();

        /*
         * SUCCESS, not FAILURE. A rehearsal that reported failure would make
         * `docup:erase` without `--confirm` indistinguishable from an erasure
         * that went wrong, and the two need different reactions.
         */
        return self::SUCCESS;
    }

    /**
     * @param  array{subject: array{type: string, id: string}, tables: array<string, array{deleted: int, overwritten: int}>, operator_actions: list<string>, retained: list<string>, rows_deleted: int, values_overwritten: int, tombstone: string}  $result
     */
    private function report(array $result): int
    {
        $this->newLine();
        $this->line(sprintf(
            '  <fg=green>Erased</> %s <options=bold>%s</> — %d row%s deleted, %d value%s overwritten.',
            $result['subject']['type'],
            $result['subject']['id'],
            $result['rows_deleted'],
            $result['rows_deleted'] === 1 ? '' : 's',
            $result['values_overwritten'],
            $result['values_overwritten'] === 1 ? '' : 's',
        ));
        $this->newLine();

        foreach ($result['tables'] as $table => $outcome) {
            $this->line(sprintf(
                '        %-32s %s',
                $table,
                $outcome['deleted'] === 0 && $outcome['overwritten'] === 0
                    ? '<fg=gray>nothing held</>'
                    : sprintf('%d deleted, %d overwritten', $outcome['deleted'], $outcome['overwritten']),
            ));
        }

        $this->newLine();
        $this->line('  <options=bold>Tombstone</> '.$result['tombstone'].' (§8.22.9)');

        if ($result['retained'] !== []) {
            $this->newLine();
            $this->line('  <options=bold>Retained, with its reason</>');
            $this->newLine();
            $this->statements($result['retained'], true);
        }

        if ($result['operator_actions'] !== []) {
            $this->newLine();
            $this->line('  <fg=yellow>🛑 Erasure could not reach these. They are yours:</>');
            $this->newLine();
            $this->statements($result['operator_actions'], true);
        }

        $this->newLine();
        $this->line('  <fg=yellow>🛑 Content and git provenance are not erased.</> Run `docup:erase <subject>` without');
        $this->line('     `--confirm` to re-read the procedure, then record what you did against the tombstone.');
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Print wrapped statements as a list.
     *
     * @param  list<string>  $statements
     */
    private function statements(array $statements, bool $numbered = false): void
    {
        foreach ($statements as $index => $statement) {
            $marker = $numbered ? sprintf('%d. ', $index + 1) : '• ';

            foreach (explode("\n", wordwrap($statement, 92)) as $line => $text) {
                $this->line(($line === 0 ? '  '.$marker : str_repeat(' ', 2 + mb_strlen($marker))).$text);
            }

            $this->newLine();
        }
    }
}
