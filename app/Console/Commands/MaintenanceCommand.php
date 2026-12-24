<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\KeepsJsonOutputClean;
use App\Operations\MaintenanceMode;
use App\Operations\OperatorAudit;
use Illuminate\Console\Command;

/**
 * `docup:maintenance` — §15.3's docs-keep-serving maintenance mode.
 *
 * 🛑 Not `php artisan down`. The framework's command 503s every route,
 * documentation included, which is the behaviour §15.3 forbids; this one takes
 * the dashboard and the API down and leaves the documentation origins serving.
 * {@see MaintenanceMode} carries the argument.
 */
final class MaintenanceCommand extends Command
{
    use KeepsJsonOutputClean;

    protected $signature = 'docup:maintenance
        {state? : on, off, or omitted for status}
        {--reason= : Shown to anyone who reaches the dashboard}
        {--retry-after= : Seconds, sent as the Retry-After header}
        {--json : Machine-readable output}';

    protected $description = 'Take the dashboard down while documentation keeps serving';

    /** Take the dashboard down while documentation keeps serving (§15.3). */
    public function handle(MaintenanceMode $maintenance): int
    {
        $state = $this->argument('state');

        return match (is_string($state) ? strtolower($state) : 'status') {
            'on' => $this->enable($maintenance),
            'off' => $this->disable($maintenance),
            'status', '' => $this->status($maintenance),
            default => $this->unknown(is_string($state) ? $state : ''),
        };
    }

    private function enable(MaintenanceMode $maintenance): int
    {
        $reason = $this->option('reason');
        $retryAfter = $this->option('retry-after');

        $applied = $maintenance->enable(
            is_string($reason) ? $reason : '',
            is_numeric($retryAfter) ? (int) $retryAfter : MaintenanceMode::DEFAULT_RETRY_AFTER,
        );

        $this->audit('installation.maintenance.entered');

        if ($this->render($applied, true)) {
            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('  <fg=yellow;options=bold>The dashboard is down.</>');
        $this->line('    '.$applied['reason']);
        $this->line('    Retry-After: '.$applied['retry_after'].'s, since '.$applied['started_at']);
        $this->newLine();
        $this->line('  <fg=green>Documentation, the ACME challenge path and the theme stylesheet are');
        $this->line('  unaffected — they are served by route files outside the dashboard');
        $this->line('  middleware group (§8.1.4, §15.3).</>');
        $this->newLine();
        $this->line('  Bring it back with: docup:maintenance off');
        $this->newLine();

        return self::SUCCESS;
    }

    private function disable(MaintenanceMode $maintenance): int
    {
        $wasDown = $maintenance->disable();

        if ($wasDown) {
            $this->audit('installation.maintenance.left');
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'active' => false,
                'changed' => $wasDown,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line($wasDown
            ? '  <fg=green>The dashboard is back up.</>'
            : '  The dashboard was already up; nothing to do.');
        $this->newLine();

        return self::SUCCESS;
    }

    private function status(MaintenanceMode $maintenance): int
    {
        $state = $maintenance->state();

        if ($this->render($state, $state !== null)) {
            return self::SUCCESS;
        }

        $this->newLine();

        if ($state === null) {
            $this->line('  <fg=green>The dashboard is up.</>');
            $this->newLine();

            return self::SUCCESS;
        }

        $this->line('  <fg=yellow;options=bold>The dashboard is down.</>');
        $this->line('    '.$state['reason']);
        $this->line('    Retry-After: '.$state['retry_after'].'s, since '.$state['started_at']);
        $this->line('    Flag file: '.MaintenanceMode::path());
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * 🛑 An unrecognised argument is an ERROR, not a status report.
     *
     * `docup:maintenance of` — one missing letter — must not quietly print
     * "the dashboard is up" and exit zero. An operator typing that is trying to
     * bring the dashboard back, and a successful-looking no-op is how it stays
     * down for another hour.
     */
    private function unknown(string $state): int
    {
        $this->error('unknown state "'.$state.'": expected "on", "off", or no argument for status');

        return self::FAILURE;
    }

    /**
     * Emit JSON when asked. True when it did, so callers can return early.
     *
     * @param  array{reason: string, retry_after: int, started_at: string}|null  $state
     */
    private function render(?array $state, bool $active): bool
    {
        if ($this->option('json') !== true) {
            return false;
        }

        $this->line((string) json_encode([
            'active' => $active,
            'flag_file' => MaintenanceMode::path(),
            ...($state ?? []),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return true;
    }

    /**
     * Record the switch, and warn rather than fail when the audit log cannot take it.
     *
     * 🛑 The one place §8.22.4 gives way. Maintenance mode is how an operator
     * takes a broken installation offline, often because the database is the
     * broken part, and a switch that refused to turn when the audit write
     * failed would fail exactly when it is needed. The flag is already set or
     * cleared by now; the warning says the audit log does not know.
     */
    private function audit(string $action): void
    {
        try {
            OperatorAudit::record($action, 'installation');
        } catch (\Throwable $failure) {
            $this->warnAside('The audit event '.$action.' was not written: '.$failure->getMessage());
        }
    }
}
