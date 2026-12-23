<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\MfaPostureCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 RM-686 (§8.13.4, §8.11.4, §8.17.1): four switches read every common
 * spelling as the operator meant it.
 *
 * env() types only `true` and `false`. `DOCUP_MFA_REQUIRED=1` arrived as the
 * string "1" and two-step sign-in was not required; `DOCUP_REDIRECT_REGEX=off`
 * left the regex kill switch open; `DOCUP_ANALYTICS_ENABLED=off` turned
 * analytics on. Each is read here through its real config file.
 */
final class StrictBooleanSettingsTest extends TestCase
{
    /** @return array<string, array{string, string, string, list<string>, bool}> */
    public static function spellings(): array
    {
        $cases = [];

        foreach (['1', 'yes', 'on', 'true'] as $on) {
            $cases['mfa '.$on] = ['DOCUP_MFA_REQUIRED', $on, 'docup.php', ['mfa', 'required'], true];
            $cases['analytics '.$on] = ['DOCUP_ANALYTICS_ENABLED', $on, 'analytics.php', ['enabled'], true];
            $cases['csp '.$on] = ['DOCUP_CSP_DOCUMENTATION_STRICT', $on, 'docup.php', ['csp', 'documentation_strict'], true];
        }

        foreach (['0', 'no', 'off', 'false', ''] as $off) {
            $label = $off === '' ? 'blank' : $off;
            $cases['analytics '.$label] = ['DOCUP_ANALYTICS_ENABLED', $off, 'analytics.php', ['enabled'], false];
            $cases['regex '.$label] = ['DOCUP_REDIRECT_REGEX', $off, 'redirects.php', ['regex_enabled'], false];
        }

        return $cases;
    }

    /** @param  list<string>  $path */
    #[DataProvider('spellings')]
    public function test_each_spelling_is_read_as_meant(string $variable, string $spelling, string $file, array $path, bool $expected): void
    {
        $this->assertSame($expected, $this->read($variable, $spelling, $file, $path));
    }

    /**
     * 🛑 RM-687 (§8.8.10): a blank quota is unlimited, as .env.example says.
     * `(int) ''` is 0, so blanking a quota refused every upload and creation.
     */
    public function test_a_blank_quota_is_unlimited(): void
    {
        foreach ([
            'DOCUP_QUOTA_ORG_ARTIFACT_BYTES' => 'organisation_artifact_bytes',
            'DOCUP_QUOTA_VERSIONS_PER_PROJECT' => 'versions_per_project',
            'DOCUP_QUOTA_DOMAINS_PER_PROJECT' => 'domains_per_project',
            'DOCUP_QUOTA_PROJECTS_PER_ORGANISATION' => 'projects_per_organisation',
        ] as $variable => $key) {
            $this->assertNull($this->read($variable, '', 'artifacts.php', ['quotas', $key]), '🛑 a blank '.$variable.' is a limit of zero');
            $this->assertSame(25, $this->read($variable, '25', 'artifacts.php', ['quotas', $key]));
        }
    }

    /**
     * 🛑 RM-689 (§8.18.3): the `log` mailer writes to a channel that keeps a
     * `debug` record under the shipped LOG_LEVEL=info. Every other channel
     * dropped it, so mail on an installation with no SMTP vanished.
     */
    public function test_the_log_mailer_is_not_dropped_at_the_shipped_log_level(): void
    {
        config()->set('logging.channels.stderr.level', 'info');

        $this->assertSame('mail', config('mail.mailers.log.channel'));

        /** @var Logger $channel */
        $channel = Log::channel('mail');
        $logger = $channel->getLogger();
        $this->assertInstanceOf(MonologLogger::class, $logger);
        $this->assertTrue($logger->isHandling(Level::Debug), '🛑 a debug record, which the log mailer writes, is dropped');
    }

    /**
     * RM-688 (§15.2): .env.example says that Compose fixes the backup path,
     * so nobody sets it there expecting a second disk.
     */
    public function test_the_example_says_compose_fixes_the_backup_path(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));
        $block = substr($example, 0, (int) strpos($example, 'DOCUP_BACKUP_ROOT='));

        $this->assertStringContainsString('compose.yaml fixes it', substr($block, -1200));
    }

    /** And a value nobody can read leaves MFA off, so doctor fails rather than letting it pass as off. */
    public function test_doctor_fails_on_an_mfa_setting_it_cannot_read(): void
    {
        config()->set('docup.mfa.required', false);
        config()->set('docup.mfa.setting', 'required-please');

        $report = new DoctorReport;
        app(MfaPostureCheck::class)->run($report);

        $this->assertSame('fail', $report->results()[0]['status'] ?? null);
    }

    /**
     * The value a config file gives a key with the variable spelled so.
     *
     * @param  list<string>  $path
     */
    private function read(string $variable, string $spelling, string $file, array $path): mixed
    {
        $previous = getenv($variable);

        putenv($variable.'='.$spelling);
        $_ENV[$variable] = $spelling;
        $_SERVER[$variable] = $spelling;

        try {
            $config = require base_path('config/'.$file);
        } finally {
            if ($previous === false) {
                putenv($variable);
                unset($_ENV[$variable], $_SERVER[$variable]);
            } else {
                putenv($variable.'='.$previous);
                $_ENV[$variable] = $previous;
                $_SERVER[$variable] = $previous;
            }
        }

        foreach ($path as $key) {
            $config = is_array($config) ? ($config[$key] ?? null) : null;
        }

        return $config;
    }
}
