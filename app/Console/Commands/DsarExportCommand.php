<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\DataProtection\DataSubject;
use App\DataProtection\DsarExport;
use App\DataProtection\PersonalDataRegister;
use App\DataProtection\SubjectLookup;
use App\Operations\OperatorAudit;
use App\Support\PrivateFile;
use Illuminate\Console\Command;

/**
 * `docup:dsar:export` — §8.22.7's subject-access export.
 *
 * 🛑 Verified complete by `ColumnCoverageTest` rather than by inspection. The
 * columns come from {@see PersonalDataRegister}, which is
 * joined to the schema's `data_class_annotations` by that test, so a personal
 * column with no register entry fails CI. The exit criterion is stated as a
 * failure for a reason: "adding a classified personal-data column without
 * extending the export fails CI."
 *
 * The export changes no data, and it is audited: `dsar.exported` records that
 * one subject's data left the installation, naming the subject by id and
 * never by address (§8.22.4, §8.22.5). An auditor may rely on that event.
 *
 * 🛑 The file is created `0600` through {@see PrivateFile}, and an existing
 * file is refused without `--force`. It holds every personal-data column about
 * one person, and under the usual umask it was readable by every account on
 * the host (RM-801, B25-15).
 */
final class DsarExportCommand extends Command
{
    protected $signature = 'docup:dsar:export
        {subject : An email address, or a UUID}
        {--reader : Treat the subject as a reader identity rather than a dashboard account}
        {--output= : Write the bundle to this file instead of standard output}
        {--force : Replace a file already at --output}
        {--json : Machine-readable output (the default when --output is given)}';

    protected $description = 'Export every personal-data column held about one subject';

    /** Export every personal-data column held about one subject (§8.22.7). */
    public function handle(SubjectLookup $lookup, DsarExport $export): int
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
            /*
             * 🛑 Reported as a finding, not as an empty bundle.
             *
             * An export for a subject who does not exist must not read as "we
             * hold nothing about this person" — that is the same output a
             * complete export of an erased account would produce, and the
             * difference is the whole answer.
             */
            $this->components->error(sprintf('No %s matches %s.', $subject->value, $needle));

            return self::FAILURE;
        }

        // §8.22.4: recorded before the subject's data is gathered. The
        // address stays out of the payload (§8.22.5); the subject id names them.
        OperatorAudit::record('dsar.exported', $subject->value, subjectId: $found['id']);

        $bundle = $export->forSubject($subject, $found['id'], $found['email']);

        $encoded = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $path = $this->option('output');

        if (is_string($path) && $path !== '') {
            try {
                PrivateFile::write($path, $encoded.PHP_EOL, replace: (bool) $this->option('force'));
            } catch (\RuntimeException $failure) {
                $this->components->error('Could not write '.$path.': '.$failure->getMessage().'. Add --force to replace a file.');

                return self::FAILURE;
            }

            $this->components->info(sprintf(
                'Wrote %s — %d table%s.',
                $path,
                count($bundle['tables']),
                count($bundle['tables']) === 1 ? '' : 's',
            ));

            return self::SUCCESS;
        }

        if ($this->option('json') === true) {
            $this->line($encoded);

            return self::SUCCESS;
        }

        return $this->render($bundle);
    }

    /**
     * @param  array{subject: array{type: string, id: string}, generated_at: string, boundary: list<string>, tables: array<string, array{note: string, rows: list<array<string, mixed>>}>, erased: array<int, array{erased_at: string, operator_actions: list<string>}>}  $bundle
     */
    private function render(array $bundle): int
    {
        $this->newLine();
        $this->line(sprintf('  <options=bold>%s</> %s', $bundle['subject']['type'], $bundle['subject']['id']));
        $this->newLine();

        $total = 0;

        foreach ($bundle['tables'] as $table => $held) {
            $count = count($held['rows']);
            $total += $count;

            $this->line(sprintf(
                '  %-32s %s',
                $table,
                $count === 0 ? '<fg=gray>nothing held</>' : sprintf('<fg=green>%d row%s</>', $count, $count === 1 ? '' : 's'),
            ));
        }

        $this->newLine();
        $this->line(sprintf('  %d row%s across %d table%s.', $total, $total === 1 ? '' : 's', count($bundle['tables']), count($bundle['tables']) === 1 ? '' : 's'));

        if ($bundle['erased'] !== []) {
            $this->newLine();
            $this->line('  <fg=yellow>Already erased:</>');

            foreach ($bundle['erased'] as $tombstone) {
                $this->line('        '.$tombstone['erased_at']);
            }
        }

        /*
         * 🛑 The boundary is printed with the bundle, not left in the
         * documentation. §8.22.9 asks for honesty, and a statement an operator
         * has to go and look up is one they will paraphrase from memory when a
         * data subject asks them what was included.
         */
        $this->newLine();
        $this->line('  <options=bold>What this covers (§8.22.9)</>');
        $this->newLine();

        foreach ($bundle['boundary'] as $statement) {
            foreach (explode("\n", wordwrap($statement, 92)) as $index => $line) {
                $this->line(($index === 0 ? '  • ' : '    ').$line);
            }

            $this->newLine();
        }

        $this->line('  Use <options=bold>--json</> or <options=bold>--output=FILE</> for the rows themselves.');
        $this->newLine();

        return self::SUCCESS;
    }
}
