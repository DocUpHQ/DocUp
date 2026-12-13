<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 §8.22.12's written promise, as a property.
 *
 * > "... with a written promise it will never gate a feature."
 *
 * A promise in a privacy policy is checked by reading the code, once, by
 * whoever is suspicious enough to look. This checks it on every push: the
 * telemetry flag has exactly one reader in `app/`, the class that sends the
 * payload. A second reader is how "we would never gate a feature on telemetry"
 * becomes false — not by anybody deciding to, but by a warning banner, a nag,
 * or a "help us improve DocUp" interstitial that seemed harmless to whoever
 * added it.
 *
 * The advisory check is held to the same rule for the same reason. It is a
 * separate switch and its own reader, and nothing else may branch on it.
 */
final class TelemetryArchitectureTest extends TestCase
{
    /** The files allowed to read either switch. */
    private const array READERS = [
        'app/Telemetry/Telemetry.php',
        // `doctor` reports both postures, which is §15's job and not a gate:
        // it changes no behaviour, it prints a finding.
        'app/Console/Doctor/Checks/TelemetryCheck.php',
    ];

    #[Test]
    public function telemetry_has_one_reader_and_gates_nothing(): void
    {
        $this->assertSoleReaders([
            'Feature::Telemetry',
            'Feature::AdvisoryCheck',
            "'docup.telemetry.enabled'",
            "'docup.telemetry.advisory_check'",
        ]);
    }

    /** @param  list<string>  $needles */
    private function assertSoleReaders(array $needles): void
    {
        $offenders = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', str_replace(base_path().DIRECTORY_SEPARATOR, '', $file));

            if (in_array($relative, self::READERS, true)) {
                continue;
            }

            /*
             * The registry declares the flags and the command prints them;
             * neither branches on the value. Comments are stripped, so a note
             * explaining the rule is not itself a violation —
             * `RetentionArchitectureTest` records why that matters.
             */
            if (in_array($relative, ['app/Features/Feature.php', 'app/Console/Commands/TelemetryCommand.php'], true)) {
                continue;
            }

            $source = $this->withoutComments((string) file_get_contents($file));

            foreach ($needles as $needle) {
                if (str_contains($source, $needle)) {
                    $offenders[] = $relative.' reads '.$needle;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            '§8.22.12: telemetry must never gate a feature, so it has one reader: '
            .implode('; ', $offenders),
        );
    }

    /** @return list<string> */
    private function phpFilesUnder(string $path): array
    {
        /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $iterator */
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
        );

        $files = [];

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function withoutComments(string $source): string
    {
        $kept = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $kept .= is_array($token) ? $token[1] : $token;
        }

        return $kept;
    }
}
