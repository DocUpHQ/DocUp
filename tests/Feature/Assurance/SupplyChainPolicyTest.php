<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 §9.3.6's package-manager items, as committed configuration
 * (CI-13).
 *
 * §9.3.6 lists `composer audit --locked --abandoned=fail`, a release-age
 * cooldown of 1440 minutes, and Composer's `config.policy` malware blocking
 * and release cooldown. The 2026-12-10 review found none of them: the gate
 * audited with `--abandoned=report`, nothing configured a cooldown, and
 * `config.policy` was absent, so malware blocking was whatever the installed
 * Composer defaulted to. Nor was any of it amended or carried as owed.
 *
 * What each item is, measured against the tools in use rather than assumed:
 *
 * - Composer 2.10 added `config.policy`: `malware` blocks a version flagged
 *   as malware on install and update, and fails `composer audit` on one.
 *   It is on by default; it is stated here so that a global config or a
 *   future default cannot switch it off unseen.
 * - Composer 2.11 added `policy.cooldown`: `update` and `require` withhold a
 *   version published within the `period`. 2.10 has no cooldown and reads
 *   the block as a custom policy with no sources, which matches nothing. CI
 *   and the images take Composer 2.11, so the lock's content hash below
 *   follows 2.11, which hashes `policy` into it.
 * - npm 11.10.0 added `min-release-age`, in days, which is the npm
 *   equivalent of the pnpm setting §9.3.6 names. DocUp uses npm.
 *
 * Neither cooldown applies to `composer install` or `npm ci`, which install a
 * lock as written. They bind when a lock is written: by a person, or by
 * Dependabot.
 */
final class SupplyChainPolicyTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    /** §9.3.6's figure for the cooldown: 1440 minutes. */
    private const int COOLDOWN_SECONDS = 1440 * 60;

    /** npm's window, in days: Dependabot's cooldown, so a proposal and its lock agree. */
    private const int NPM_RELEASE_AGE_DAYS = 7;

    /**
     * 🛑 The gate's audit fails on an abandoned package, as §9.3.6 says, and
     * so does `composer gate`, which is the same gate run by hand.
     */
    public function test_the_gate_audit_fails_on_an_abandoned_package(): void
    {
        $audit = null;

        foreach (self::gateSteps('baseline') as $step) {
            if (($step['name'] ?? null) === 'Dependency audit') {
                $audit = $step['run'] ?? null;
            }
        }

        $this->assertSame('composer audit --locked --abandoned=fail', $audit, 'the gate does not audit as §9.3.6 says');

        /** @var array{scripts: array{gate: list<string>}} $composer */
        $composer = self::json('composer.json');

        $this->assertContains('@php composer audit --locked --abandoned=fail', $composer['scripts']['gate']);

        foreach (self::policedSources() as $name => $source) {
            $this->assertDoesNotMatchRegularExpression('/--abandoned[= ](report|ignore)\b/', $source, "{$name} audits without failing on an abandoned package");
        }
    }

    /**
     * 🛑 Composer refuses a version flagged as malware, at install and at
     * update alike, and will not resolve an update to a version with an
     * active advisory. Advisory blocking has no install scope in Composer:
     * a locked version that gains an advisory still installs, and the audit
     * step is what fails on it. The audit fails on either. No ignore list
     * exempts a package or an advisory: an exemption is a decision to record
     * in this file with its reason, not a quiet edit beside it.
     */
    public function test_composer_blocks_malware_and_advisories(): void
    {
        $policy = self::policy();

        $this->assertSame(['block' => true, 'audit' => 'fail'], $policy['advisories'] ?? null, 'advisory blocking is not stated');
        $this->assertSame(['block' => true, 'block-scope' => 'all', 'audit' => 'fail'], $policy['malware'] ?? null, 'malware blocking is not stated for install and update alike');
        $this->assertSame(['audit' => 'fail'], $policy['abandoned'] ?? null, 'an abandoned package does not fail the audit');
    }

    /**
     * 🛑 §9.3.6's 1440 minutes, for Composer: `update` and `require` do not
     * pick a version published less than a day ago. The one way past it is
     * the exemption the next test holds to its terms.
     */
    public function test_composer_withholds_a_release_for_a_day(): void
    {
        $period = self::policy()['cooldown']['period'] ?? null;

        $this->assertNotNull($period, 'composer.json sets no cooldown');
        $this->assertGreaterThanOrEqual(self::COOLDOWN_SECONDS, self::seconds($period), 'the Composer cooldown is shorter than §9.3.6\'s 1440 minutes');
    }

    /**
     * 🛑 §9.3.6 (as amended, 2026-12-21): a release that fixes an advisory
     * failing the audit need not wait out the cooldown. Without this the two
     * rules contradict each other: the audit fails every pull request until
     * the fix is locked, and the cooldown refuses the fix for a day.
     *
     * The exemption is for one version of one package and says why, so that
     * it covers the release somebody reviewed and not the next one. A
     * wildcard, a range or a bare package name would switch the cooldown off
     * for releases nobody has looked at, which is what it is there to stop.
     */
    public function test_only_a_reviewed_security_fix_skips_the_cooldown(): void
    {
        $this->assertSame([], self::exemptionFaults(self::policy()['cooldown']['ignore'] ?? []));
    }

    /** 🛑 Each way of writing a wider exemption is refused. */
    #[DataProvider('widerExemptions')]
    public function test_a_wider_exemption_is_refused(mixed $ignore): void
    {
        $this->assertNotSame([], self::exemptionFaults($ignore));
    }

    /** @return array<string, array{mixed}> */
    public static function widerExemptions(): array
    {
        $reason = 'Fixes GHSA-h5jj-mmf9-4f37. Runtime changes reviewed on 2026-12-21.';

        return [
            'a list of names' => [['acme/package']],
            'a name with only a reason' => [['acme/package' => $reason]],
            'a name with nothing' => [['acme/package' => null]],
            'a wildcard' => [['acme/*' => ['constraint' => '1.2.3', 'reason' => $reason]]],
            'no version' => [['acme/package' => ['reason' => $reason]]],
            'a range' => [['acme/package' => ['constraint' => '^1.2.3', 'reason' => $reason]]],
            'two versions' => [['acme/package' => ['constraint' => '1.2.3 || 1.2.4', 'reason' => $reason]]],
            'no reason' => [['acme/package' => ['constraint' => '1.2.3']]],
            'a reason naming no advisory' => [['acme/package' => ['constraint' => '1.2.3', 'reason' => 'Needed today. Runtime changes reviewed on 2026-12-21.']]],
            'a reason naming no review' => [['acme/package' => ['constraint' => '1.2.3', 'reason' => 'Fixes GHSA-h5jj-mmf9-4f37.']]],
            'one good rule beside a wide one' => [['acme/package' => [['constraint' => '1.2.3', 'reason' => $reason], ['constraint' => '*', 'reason' => $reason]]]],
        ];
    }

    /**
     * 🛑 The lock records the policy. Composer 2.11 hashes `config.policy`
     * into the lock's content hash, so a lock written before a policy change
     * makes every `composer install` print that the lock is out of date, and
     * a warning on every run is one nobody reads when it is real.
     *
     * This is Composer's own algorithm (`Locker::getContentHash()` at 2.11.4).
     * Composer 2.10 hashes without the policy, so a lock written by 2.10 fails
     * here: refresh it with `composer update --lock` on 2.11 or later.
     */
    public function test_the_lock_records_the_policy(): void
    {
        /** @var array<string, mixed> $composer */
        $composer = self::json('composer.json');

        $relevant = array_intersect_key($composer, array_flip([
            'name', 'version', 'require', 'require-dev', 'conflict', 'replace',
            'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra',
        ]));

        /** @var array{platform?: mixed, policy?: mixed} $config */
        $config = $composer['config'] ?? [];
        $hashed = array_filter(['platform' => $config['platform'] ?? null, 'policy' => $config['policy'] ?? null], static fn (mixed $value): bool => $value !== null);

        if ($hashed !== []) {
            $relevant['config'] = $hashed;
        }

        ksort($relevant);

        /** @var array{content-hash: string} $lock */
        $lock = self::json('composer.lock');

        $this->assertSame(
            md5((string) json_encode($relevant)),
            $lock['content-hash'],
            'composer.lock was not written from this composer.json by Composer 2.11 or later; run `composer update --lock`',
        );
    }

    /**
     * 🛑 §9.3.6 (as amended, CI-13): seven days for npm, where
     * `min-release-age` counts days. Seven, so that the lock Dependabot writes
     * and the proposal it makes after its own seven-day cooldown agree.
     *
     * Beside every npm lock, because npm reads a project's `.npmrc` from the
     * package root and from nowhere above it: the root's file does not reach
     * the node image's lock in deploy/node (CI-10).
     *
     * `before` is refused because npm lets it win over `min-release-age` in
     * the same file, and `min-release-age-exclude` because it lists packages
     * the cooldown does not cover.
     */
    public function test_npm_withholds_a_release_for_a_week(): void
    {
        $roots = self::npmRoots();

        $this->assertContains('', $roots, "the application's own lock was not found, so this reads the wrong place");

        foreach ($roots as $root) {
            $npmrc = ltrim($root.'/.npmrc', '/');
            $settings = self::npmrc($npmrc);

            $this->assertArrayHasKey('min-release-age', $settings, "{$npmrc} sets no release-age cooldown");
            $this->assertMatchesRegularExpression('/^\d+$/', $settings['min-release-age']);
            $this->assertGreaterThanOrEqual(self::NPM_RELEASE_AGE_DAYS, (int) $settings['min-release-age'], "{$npmrc} withholds a release for less than a week");

            foreach (array_keys($settings) as $key) {
                $this->assertDoesNotMatchRegularExpression('/^(before|min-release-age-exclude)\b/', $key, "{$npmrc} sets `{$key}`, which undoes the cooldown");
            }
        }
    }

    /**
     * 🛑 Nothing switches the policy off for a run. Each of these is an
     * override that the files above would not show: Composer's
     * `COMPOSER_POLICY=0` and its per-policy variables, `--no-blocking` and
     * the deprecated `--no-security-blocking` with their variables,
     * `--no-cooldown`, `COMPOSER_AUDIT_ABANDONED`, and npm's flag and
     * environment forms. The blocking opt-outs were read from Composer
     * 2.10.3's own source.
     */
    public function test_no_workflow_or_script_overrides_the_policy(): void
    {
        foreach (self::policedSources() as $name => $source) {
            foreach ([
                '/\bCOMPOSER_POLICY\w*/',
                '/\bCOMPOSER_AUDIT_ABANDONED\b/',
                '/\bCOMPOSER_(?:NO_(?:SECURITY_)?BLOCKING|SECURITY_BLOCKING_\w+)\b/',
                '/--no-(?:security-)?blocking\b/',
                '/--no-cooldown\b/',
                '/--min-release-age\b/',
                '/\bnpm_config_(min_release_age|before)\b/i',
            ] as $override) {
                $this->assertDoesNotMatchRegularExpression($override, $source, "{$name} overrides the package-manager policy");
            }
        }
    }

    /**
     * 🛑 Every image the gate pulls in a script is pinned by digest, as its
     * services are (CI-10). `busybox:stable` was pulled by tag, and
     * the sandbox suite runs it: a moved tag changed what the build sandbox's
     * exit criteria were proven against.
     *
     * The runner names the image `busybox:stable`, so the pinned image must
     * be tagged with that name, or `docker run` would pull the tag anyway.
     */
    public function test_every_image_the_gate_pulls_is_pinned_by_digest(): void
    {
        /** @var array{jobs: array<string, array{steps?: list<array{run?: string}>}>} $workflow */
        $workflow = Yaml::parseFile(self::ROOT.'/.github/workflows/gate.yml');

        $pulled = [];

        foreach ($workflow['jobs'] as $job => $definition) {
            foreach ($definition['steps'] ?? [] as $step) {
                $script = $step['run'] ?? '';

                preg_match_all('/\bdocker\s+pull\s+(?:-\S+\s+)*"?(\$\{?\w+\}?|[^\s"]+)/', $script, $pulls);

                foreach ($pulls[1] as $reference) {
                    $image = $reference;

                    if (preg_match('/^\$\{?(\w+)\}?$/', $reference, $variable) === 1) {
                        preg_match('/\b'.$variable[1].'=([\'"]?)(\S+?)\1(?:\s|$)/', $script, $assigned);
                        $image = $assigned[2] ?? $reference;
                    }

                    $this->assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/', $image, "job `{$job}` pulls `{$image}` by tag");
                    $pulled[] = $image;

                    if (str_starts_with($image, 'busybox@')) {
                        $this->assertMatchesRegularExpression(
                            '/\bdocker\s+tag\s+"?'.preg_quote($reference, '/').'"?\s+busybox:stable(\s|$)/',
                            $script,
                            'the pinned busybox is not tagged as the `busybox:stable` the runner runs',
                        );
                    }
                }
            }
        }

        $this->assertNotEmpty(array_filter($pulled, static fn (string $image): bool => str_starts_with($image, 'busybox@')), 'the sandbox job no longer pulls busybox, so this test reads nothing');
    }

    /**
     * What is wrong with `policy.cooldown.ignore`, in the forms Composer's
     * schema (`policy-ignore`) allows: a list of names, or a map from a name
     * to a reason, to a rule, or to a list of rules.
     *
     * @return list<string>
     */
    private static function exemptionFaults(mixed $ignore): array
    {
        if (! is_array($ignore)) {
            return ['the exemptions are not a map'];
        }

        $faults = [];

        foreach ($ignore as $package => $rules) {
            if (! is_string($package) || preg_match('#^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$#D', $package) !== 1) {
                $faults[] = "`{$package}` is not one package";

                continue;
            }

            if (! is_array($rules)) {
                $faults[] = "{$package} is exempt at every version";

                continue;
            }

            foreach (array_is_list($rules) ? $rules : [$rules] as $rule) {
                $constraint = is_array($rule) ? ($rule['constraint'] ?? null) : null;
                $reason = is_array($rule) ? ($rule['reason'] ?? null) : null;

                if (! is_string($constraint) || preg_match('/^v?\d+(\.\d+){1,3}$/D', $constraint) !== 1) {
                    $faults[] = "{$package}'s exemption does not name one version";
                }

                if (! is_string($reason) || preg_match('/\b(GHSA(-[0-9a-z]{4}){3}|CVE-\d{4}-\d{4,}|PKSA(-[0-9a-z]{4}){3})\b/', $reason) !== 1) {
                    $faults[] = "{$package}'s exemption names no advisory";
                }

                if (! is_string($reason) || preg_match('/\breviewed on \d{4}-\d{2}-\d{2}\b/', $reason) !== 1) {
                    $faults[] = "{$package}'s exemption does not say when its changes were reviewed";
                }
            }
        }

        return $faults;
    }

    /**
     * Composer's `policy.cooldown.period`, in seconds: an integer, or a count
     * and a unit, as `CooldownPolicyConfig::parseDuration()` reads it.
     */
    private static function seconds(mixed $period): int
    {
        if (is_int($period)) {
            return $period;
        }

        $units = ['second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800];

        if (is_string($period) && preg_match('/^(\d+)\s*(second|minute|hour|day|week)s?$/D', $period, $match) === 1) {
            return (int) $match[1] * $units[$match[2]];
        }

        self::fail('the cooldown period '.json_encode($period).' is not a duration Composer reads');
    }

    /** @return array<string, array<string, mixed>> */
    private static function policy(): array
    {
        /** @var array{config?: array{policy?: array<string, array<string, mixed>>|bool}} $composer */
        $composer = self::json('composer.json');

        $policy = $composer['config']['policy'] ?? null;

        self::assertIsArray($policy, 'composer.json has no `config.policy`, or switches it off');

        return $policy;
    }

    /**
     * Every directory holding an npm lock, from the repository root: the
     * application's, at the root itself, and each build image's, in deploy/.
     *
     * @return list<string>
     */
    private static function npmRoots(): array
    {
        $locks = [...(glob(self::ROOT.'/package-lock.json') ?: []), ...(glob(self::ROOT.'/deploy/*/package-lock.json') ?: [])];

        return array_map(
            static fn (string $lock): string => ltrim(substr(dirname($lock), strlen(self::ROOT)), '/'),
            $locks,
        );
    }

    /** @return array<string, string> the settings in an `.npmrc`, without its comments */
    private static function npmrc(string $file): array
    {
        $settings = [];

        foreach (file(self::ROOT.'/'.$file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }

            [$key, $value] = array_map(trim(...), explode('=', $line, 2) + [1 => '']);
            $settings[$key] = $value;
        }

        return $settings;
    }

    /** @return array<string, string> every workflow, and composer.json for its scripts */
    private static function policedSources(): array
    {
        $sources = ['composer.json' => (string) file_get_contents(self::ROOT.'/composer.json')];

        foreach ([...glob(self::ROOT.'/.github/workflows/*.yml') ?: [], ...glob(self::ROOT.'/.github/workflows/*.yaml') ?: []] as $file) {
            $sources[basename($file)] = (string) file_get_contents($file);
        }

        return $sources;
    }

    /** @return list<array{name?: string, run?: string}> */
    private static function gateSteps(string $job): array
    {
        /** @var array{jobs: array<string, array{steps: list<array{name?: string, run?: string}>}>} $workflow */
        $workflow = Yaml::parseFile(self::ROOT.'/.github/workflows/gate.yml');

        return $workflow['jobs'][$job]['steps'];
    }

    private static function json(string $file): mixed
    {
        return json_decode((string) file_get_contents(self::ROOT.'/'.$file), true, 512, JSON_THROW_ON_ERROR);
    }
}
