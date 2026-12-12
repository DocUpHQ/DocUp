<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Telemetry\Telemetry;
use App\Telemetry\TelemetryOutcome;
use App\Telemetry\TelemetryPayload;
use Illuminate\Console\Command;

/**
 * `docup:telemetry` — §8.22.12's payload, inspectable before it is sent.
 *
 * 🛑 The default is to PRINT the payload and send nothing. "One documented
 * payload" is a promise about contents, and the only way an operator can check
 * a promise about contents is to see them: a page in the documentation
 * describes what DocUp sends, and this prints what it would actually send from
 * THIS installation, which is the one an operator has to decide about.
 *
 * `--send` sends it, and refuses unless the flag is on. `--advisories` runs
 * §8.22.12's separately toggleable security-advisory check, which sends no
 * payload and reveals an IP and a version.
 *
 * Read-first, so it carries `--json` per §8.19.7.
 */
final class TelemetryCommand extends Command
{
    protected $signature = 'docup:telemetry
        {--send : Send the payload (requires DOCUP_TELEMETRY=true)}
        {--advisories : Run the security-advisory check instead}
        {--json : Machine-readable output}';

    protected $description = 'Show, or send, the SPEC 8.22.12 telemetry payload';

    /** Show, or send, the §8.22.12 telemetry payload. */
    public function handle(Telemetry $telemetry): int
    {
        if ($this->option('advisories') === true) {
            return $this->advisories($telemetry);
        }

        if ($this->option('send') !== true) {
            return $this->preview($telemetry);
        }

        $result = $telemetry->send();

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'outcome' => $result['outcome']->value,
                'endpoint' => $result['endpoint'],
                'payload' => $result['payload'],
                'detail' => $result['detail'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $this->outcome($result['outcome']);
        }

        $this->newLine();

        match ($result['outcome']) {
            TelemetryOutcome::Sent => $this->line('  <fg=green>sent</>  to '.($result['endpoint'] ?? '')),
            TelemetryOutcome::Disabled => $this->line('  <fg=yellow>off</>   '.($result['detail'] ?? '')),
            TelemetryOutcome::NoEndpoint => $this->line('  <fg=red>error</> '.($result['detail'] ?? '')),
            TelemetryOutcome::Refused, TelemetryOutcome::Rejected => $this->line(
                '  <fg=red>error</> '.($result['detail'] ?? '')
            ),
        };

        $this->newLine();

        return $this->outcome($result['outcome']);
    }

    private function preview(Telemetry $telemetry): int
    {
        $payload = $telemetry->preview();

        if ($this->option('json') === true) {
            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('  <options=bold>What `--send` would send (§8.22.12)</>');
        $this->newLine();

        $rows = [];

        foreach ($payload as $key => $value) {
            $rows[] = [$key, is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES) : (string) $value];
        }

        $this->table(['Key', 'Value'], $rows);

        $this->newLine();
        $this->line('  Nothing is sent without --send, and --send does nothing unless');
        $this->line('  DOCUP_TELEMETRY is true. Counts are bucketed and there is no');
        $this->line('  installation identifier, so two reports cannot be correlated.');
        $this->line('  The documented key set is: '.implode(', ', TelemetryPayload::KEYS).'.');
        $this->newLine();

        return self::SUCCESS;
    }

    private function advisories(Telemetry $telemetry): int
    {
        $result = $telemetry->advisories();

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'outcome' => $result['outcome']->value,
                'endpoint' => $result['endpoint'],
                'advisories' => $result['advisories'],
                'detail' => $result['detail'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $this->outcome($result['outcome']);
        }

        $this->newLine();

        if ($result['outcome'] !== TelemetryOutcome::Sent) {
            $this->line('  <fg=yellow>'.$result['outcome']->value.'</>  '.($result['detail'] ?? ''));
            $this->newLine();

            return $this->outcome($result['outcome']);
        }

        if ($result['advisories'] === []) {
            $this->line('  <fg=green>ok</>    no advisories affect this installation.');
            $this->newLine();

            return self::SUCCESS;
        }

        foreach ($result['advisories'] as $advisory) {
            $this->line('  <fg=red>advisory</> '.(is_string($advisory['id'] ?? null) ? $advisory['id'] : '?')
                .' '.(is_string($advisory['summary'] ?? null) ? $advisory['summary'] : ''));
        }

        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * 🛑 A disabled send is SUCCESS.
     *
     * The scheduler runs this, and §8.22.12's default is off. Exiting non-zero
     * because a privacy default is working would make every default
     * installation report a failed scheduled task every week.
     */
    private function outcome(TelemetryOutcome $outcome): int
    {
        return match ($outcome) {
            TelemetryOutcome::Sent, TelemetryOutcome::Disabled => self::SUCCESS,
            TelemetryOutcome::Rejected, TelemetryOutcome::Refused, TelemetryOutcome::NoEndpoint => self::FAILURE,
        };
    }
}
