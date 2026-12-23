<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Process\Factory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 §15.6, §9.4 (CI-03, CI-08, CI-09): a release waits for the
 * gate, the job that can sign does nothing else, and what it signs verifies
 * only as this workflow's.
 *
 * Until CI-03 a `v*` tag started `gate`, `scanners` and `release` as three
 * independent workflows, and `release` published a signed, non-draft release
 * in about forty seconds, long before the gate's thirteen minutes or the image
 * scan could fail. One job held `contents: write` and `id-token: write`, ran
 * `composer install` with its plugins active, and interpolated the dispatch
 * input into shell. These assertions are the shape that replaced it.
 */
final class ReleaseWorkflowTest extends TestCase
{
    private const string RELEASE = __DIR__.'/../../../.github/workflows/release.yml';

    /** 🛑 CI-03: nothing is published until the gate, the restore drill and the image scan pass. */
    public function test_publishing_needs_the_gate_and_the_image_scan(): void
    {
        $jobs = self::jobs();

        $this->assertSame('./.github/workflows/gate.yml', $jobs['gate']['uses'] ?? null, 'the release does not run the gate');

        // The image scan is the release's own job rather than a call into
        // scanners.yml: that workflow uploads SARIF, which needs
        // `security-events: write`, and here only `publish` may write.
        /** @var array{include: list<array{dockerfile: string}>} $matrix */
        $matrix = $jobs['images']['strategy']['matrix'];
        $scanned = array_column($matrix['include'], 'dockerfile');

        // Both application images at least. Every other image an installation
        // runs is scanned too since CI-10, and ImageSupplyChainTest holds the
        // whole list to the Dockerfiles in deploy/.
        foreach (['deploy/Dockerfile', 'deploy/Dockerfile.fpm'] as $application) {
            $this->assertContains($application, $scanned, 'the release does not scan both application images');
        }

        /** @var list<array{uses?: string, with?: array<string, string>}> $steps */
        $steps = $jobs['images']['steps'];
        $blocking = array_values(array_filter(
            $steps,
            static fn (array $s): bool => str_starts_with($s['uses'] ?? '', 'aquasecurity/trivy-action@')
                && ($s['with']['exit-code'] ?? '') === '1'
                && ($s['with']['severity'] ?? '') === 'CRITICAL',
        ));
        $this->assertCount(1, $blocking, 'no image scan fails the release on a CRITICAL finding');

        /*
         * 🛑 RM-740: and nothing switches the scan off. A step `if: false` or
         * `continue-on-error` kept the step in the file and the release green
         * on a CRITICAL finding.
         */
        $this->assertArrayNotHasKey('if', $blocking[0], 'the blocking image scan can be skipped');
        $this->assertArrayNotHasKey('continue-on-error', $blocking[0], 'the blocking image scan cannot fail the release');

        $needs = (array) ($jobs['publish']['needs'] ?? []);

        foreach (['gate', 'images', 'build'] as $required) {
            $this->assertContains($required, $needs, "publishing does not wait for {$required}");
        }

        /*
         * 🛑 RM-740: `needs` binds only while publish runs on its needs'
         * success. `if: !cancelled()` or `always()` publishes after a failed
         * gate or scan, so the condition is pinned, and no job publishing
         * waits on may be allowed to fail.
         */
        $this->assertSame("github.event_name == 'push'", $jobs['publish']['if'] ?? null, 'publishing runs on something other than its needs succeeding');

        foreach (['gate', 'images', 'build', 'publish'] as $name) {
            $this->assertArrayNotHasKey('continue-on-error', $jobs[$name], "job `{$name}` may fail without stopping the release");
            $this->assertContains($jobs[$name]['if'] ?? null, [null, "github.event_name == 'push'"], "job `{$name}` runs on a condition that can skip or outlive a failure");
        }
    }

    /**
     * 🛑 RM-732: both SBOMs come from one cataloguer over one tree, and each
     * must name a package from each lock file. The CycloneDX document was
     * made from composer.lock alone, so every npm package compiled into the
     * shipped assets was missing from a signed inventory.
     */
    public function test_both_sboms_inventory_both_lock_files(): void
    {
        /** @var list<array{uses?: string, with?: array<string, string>, run?: string}> $steps */
        $steps = self::jobs()['build']['steps'];
        $formats = [];

        foreach ($steps as $step) {
            if (str_starts_with($step['uses'] ?? '', 'anchore/sbom-action@')) {
                $formats[] = $step['with']['format'] ?? '';
                $this->assertSame('.', $step['with']['path'] ?? null, 'an SBOM is read from another tree');
            }

            $this->assertStringNotContainsString('CycloneDX:make-sbom', $step['run'] ?? '', 'the composer-only generator is back');
        }

        sort($formats);
        $this->assertSame(['cyclonedx-json', 'spdx-json'], $formats);

        $check = self::script('build');
        $this->assertStringContainsString("'pkg:composer/laravel/framework@'", $check);
        $this->assertStringContainsString("'pkg:npm/vue@'", $check);
    }

    /** 🛑 CI-07, CI-09: only the publishing job can write or sign. */
    public function test_only_the_publishing_job_holds_write_or_signing_permission(): void
    {
        /*
         * 🛑 RM-740: the workflow's own block is what a job that declares none
         * inherits, and `write-all` is a string, which the map below read as
         * no write at all.
         */
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::RELEASE);
        $this->assertSame(['contents' => 'read'], $workflow['permissions'] ?? null, 'the release workflow grants more than read by default');

        foreach (self::jobs() as $name => $job) {
            $this->assertIsArray($job['permissions'] ?? null, "job `{$name}` declares no permissions of its own, or a shorthand such as write-all");

            /** @var array<string, string> $permissions */
            $permissions = $job['permissions'];

            $writes = array_keys(array_filter($permissions, static fn (string $level): bool => $level === 'write'));

            if ($name === 'publish') {
                sort($writes);
                $this->assertSame(['contents', 'id-token', 'packages'], $writes, 'the publishing job holds more than it needs');

                continue;
            }

            $this->assertSame([], $writes, "job `{$name}` holds a write permission");
        }
    }

    /** 🛑 CI-03: the release is created as a draft and promoted only once its assets are attached. */
    public function test_the_release_is_a_draft_until_promoted(): void
    {
        $script = self::script('publish');

        /*
         * The create command on its own, with its continuation lines: the
         * later `--draft=false` contains `--draft`, so a check on the whole
         * script passed with the flag gone from the create (RM-761, B52-1).
         */
        [, $afterCreate] = explode('gh release create', $script, 2) + [1 => ''];
        $create = self::command($afterCreate);

        $this->assertMatchesRegularExpression('/--draft(?!=)/', $create, 'the release is created already public');
        $this->assertMatchesRegularExpression('/gh release edit [^\n]*--draft=false/', $afterCreate, 'the draft is never promoted after it is created');
    }

    /**
     * 🛑 CI-09: no expression is expanded into a privileged shell script, and a
     * dispatch builds only an existing tag that matches the version pattern.
     */
    public function test_no_expression_reaches_a_privileged_shell(): void
    {
        $this->assertStringNotContainsString('${{', self::script('publish'), 'an expression is expanded into the publishing shell');
        $this->assertStringNotContainsString('${{', self::script('build'), 'an expression is expanded into the build shell');

        $build = self::script('build');
        $this->assertStringContainsString("release_tag='^v[0-9]+\\.[0-9]+\\.[0-9]+\$'", $build, 'the tag is not validated before use');
    }

    /**
     * 🛑 CI-09: the tag check refuses anything that is not exactly a release
     * tag, run as the runner runs it. Its first version used `grep`, which
     * matches line by line: `v1.2.3`, a newline and anything at all passed,
     * and the rest was written into `$GITHUB_OUTPUT` as further outputs. A
     * ref name cannot hold a newline; a dispatch input can.
     */
    public function test_the_tag_check_refuses_anything_but_a_release_tag(): void
    {
        $script = '';

        /** @var list<array{id?: string, run?: string}> $steps */
        $steps = self::jobs()['build']['steps'];

        foreach ($steps as $step) {
            if (($step['id'] ?? null) === 'version') {
                $script = $step['run'] ?? '';
            }
        }

        $this->assertNotSame('', $script, 'the build job has no version step');

        // RM-374: `v#.#.#` exactly, the maintainer's form for a release.
        foreach (['v0.0.1' => '0.0.1', 'v10.20.30' => '10.20.30'] as $tag => $version) {
            [$exit, $outputs] = self::runVersionStep($script, $tag);

            $this->assertSame(0, $exit, 'the tag check refused '.json_encode($tag));
            $this->assertSame("tag={$tag}\nversion={$version}", trim($outputs));
        }

        $refused = ['main', 'v1.2', 'v1.2.3-rc.1', '1.2.3', 'refs/heads/v1.2.3', 'v1.2.3;id', 'v1.2.3$(id)', "v1.2.3\nversion=0.0.0", "v1.2.3\r::warning::forged"];

        foreach ($refused as $tag) {
            [$exit, $outputs] = self::runVersionStep($script, $tag);

            $this->assertSame(1, $exit, 'the tag check accepted '.json_encode($tag));
            $this->assertSame('', $outputs, 'a refused tag still wrote outputs: '.json_encode($outputs));
        }
    }

    /** 🛑 CI-09: a dispatch checks out a tag, never an arbitrary ref such as a fork's pull request. */
    public function test_a_dispatch_checks_out_only_a_tag(): void
    {
        /** @var list<array{uses?: string, with?: array<string, string>}> $steps */
        $steps = self::jobs()['build']['steps'];

        $checkout = array_values(array_filter($steps, static fn (array $s): bool => str_starts_with($s['uses'] ?? '', 'actions/checkout@')));

        $this->assertCount(1, $checkout);
        $this->assertStringStartsWith('refs/tags/', $checkout[0]['with']['ref'] ?? '', 'the build checks out something other than a tag');
    }

    /**
     * 🛑 CI-18: nothing is built from a tag that is not signed by an allowed
     * key, and the allowed keys come from `main`, not from the tag's own tree.
     *
     * Run by hand against a throwaway repository with RM-141's fix: a tag
     * signed by the allowed key passed; one signed by another key, an
     * unsigned annotated tag, a lightweight tag, and a tag whose own tree
     * added its signer's key were each refused. This test pins the
     * properties that made that true.
     */
    public function test_the_tag_signature_is_checked_before_anything_is_built(): void
    {
        /** @var list<array{name?: string, uses?: string, run?: string}> $steps */
        $steps = self::jobs()['build']['steps'];

        $at = static function (callable $match) use ($steps): int {
            foreach ($steps as $i => $step) {
                if ($match($step)) {
                    return $i;
                }
            }

            return -1;
        };

        $checkout = $at(static fn (array $s): bool => str_starts_with($s['uses'] ?? '', 'actions/checkout@'));
        $verify = $at(static fn (array $s): bool => str_contains($s['run'] ?? '', 'verify-tag'));
        $archive = $at(static fn (array $s): bool => ($s['id'] ?? null) === 'archive');

        $this->assertGreaterThan(-1, $verify, '🛑 the release builds from a tag nobody checked the signature of');
        $this->assertGreaterThan($checkout, $verify);
        $this->assertLessThan($archive, $verify, '🛑 the archive is made before the signature is checked');

        $script = $steps[$verify]['run'] ?? '';
        $this->assertStringContainsString('gpg.format=ssh', $script);
        $this->assertStringContainsString('refs/remotes/origin/main:.github/allowed_signers', $script, '🛑 the signers must come from main');
        $this->assertStringNotContainsString('allowedSignersFile=.github', $script, '🛑 a signers file from the tagged tree lets a tag vouch for itself');

        // 🛑 RM-374: a release is a tag on `main` (SPEC 15.6, as amended), so
        // a tag anywhere else builds nothing. The ancestry needs history, and
        // the checkout fetched one commit.
        $this->assertStringContainsString('git fetch --unshallow ', $script);
        $this->assertStringContainsString('if ! git merge-base --is-ancestor "refs/tags/${TAG}^{commit}" refs/remotes/origin/main; then', $script, '🛑 a tag that is not on main can be released');

        // 🛑 On a push, the tag, the checkout and the run's commit are one commit (RM-777, B46-3).
        $this->assertStringContainsString('tagged="$(git rev-parse "refs/tags/${TAG}^{commit}")"', $script);
        $this->assertStringContainsString('if [ "$tagged" != "$(git rev-parse HEAD)" ] || [ "$tagged" != "$GITHUB_SHA" ]; then', $script);

        $signers = array_values(array_filter(
            (array) file(dirname(self::RELEASE, 2).'/allowed_signers', FILE_IGNORE_NEW_LINES),
            static fn (mixed $line): bool => is_string($line) && $line !== '' && ! str_starts_with($line, '#'),
        ));

        $this->assertNotEmpty($signers, 'no key is allowed to sign a release');

        foreach ($signers as $line) {
            $this->assertMatchesRegularExpression('/^\* namespaces="git" ssh-ed25519 AAAA[0-9A-Za-z+\/=]+$/', (string) $line);
        }
    }

    /**
     * 🛑 Every kind of file the release signs is named in VERIFYING.md, with
     * its own command: `build-images.env` was signed and never mentioned, and
     * it goes straight into an operator's `.env` (RM-777, B46-9).
     */
    public function test_every_signed_file_is_named_in_verifying(): void
    {
        $workflow = (string) file_get_contents(self::RELEASE);
        $this->assertSame(1, preg_match('/for f in (build\/release\/[^;]+); do\s*\n\s*cosign sign-blob/', $workflow, $signed), 'the signing loop');
        $start = strpos($workflow, "cat > build/release/VERIFYING.md <<'DOC'");
        $this->assertNotFalse($start);
        $verifying = substr($workflow, $start, (int) strpos($workflow, "\n          DOC\n", $start) - $start);

        foreach (['*.tar.gz' => 'docup-@VERSION@.tar.gz.cosign.bundle', '*.json' => 'SBOM', '*.env' => '--bundle build-images.env.cosign.bundle'] as $glob => $named) {
            $this->assertStringContainsString('build/release/'.$glob, $signed[1] ?? '', "the release no longer signs {$glob}");
            $this->assertStringContainsString($named, $verifying, "VERIFYING.md does not tell an operator how to check {$glob}");
        }

        // Nothing else is signed that the list above does not know about.
        $this->assertSame(3, preg_match_all('/build\/release\/\*\.\w+(?:\.\w+)?/', $signed[1] ?? ''));
    }

    /**
     * 🛑 CI-08: every verification names one signer, this workflow on a tag
     * pushed to it. Until then a pattern over the repository accepted a
     * certificate from any workflow on any ref, a feature branch included,
     * and `VERIFYING.md` told operators to use the same pattern.
     */
    public function test_verification_names_exactly_one_signer(): void
    {
        $this->assertStringNotContainsString(
            '--certificate-identity-regexp',
            (string) file_get_contents(self::RELEASE),
            'a pattern accepts more than one signer',
        );

        $publish = self::script('publish');
        $this->assertStringContainsString('identity="https://github.com/${GITHUB_WORKFLOW_REF}"', $publish);

        // The run's own verifications and the ones VERIFYING.md hands to an
        // operator, every one of them.
        $commands = array_slice(explode('cosign verify-blob', $publish), 1);
        $this->assertGreaterThanOrEqual(4, count($commands));

        foreach ($commands as $segment) {
            $command = self::command($segment);

            $this->assertStringContainsString('--certificate-identity ', $command);
            $this->assertStringContainsString('--certificate-github-workflow-trigger push', $command);
        }
    }

    /**
     * 🛑 CI-08: each SBOM is attested against the source archive, which the
     * build job makes before any dependency's code runs there, and which the
     * publishing job refuses to sign if its bytes changed on the way.
     */
    public function test_the_attestations_are_about_an_archive_nothing_could_alter(): void
    {
        $publish = self::script('publish');

        $attestations = array_slice(explode('cosign attest-blob', $publish), 1);
        $this->assertCount(1, $attestations, 'one attest-blob command, in a loop over both SBOMs');
        $this->assertStringEndsWith('"$archive"', trim(self::command($attestations[0])), 'an attestation is about something other than the source archive');

        /** @var list<array{uses?: string, run?: string}> $steps */
        $steps = self::jobs()['build']['steps'];

        $archivedAt = null;
        $dependencyCodeAt = null;

        foreach ($steps as $index => $step) {
            $run = $step['run'] ?? '';

            if ($archivedAt === null && str_contains($run, 'git archive')) {
                $archivedAt = $index;
            }

            if ($dependencyCodeAt === null && (str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php@') || str_contains($run, 'composer '))) {
                $dependencyCodeAt = $index;
            }
        }

        $this->assertNotNull($archivedAt, 'the build job makes no source archive');
        $this->assertNotNull($dependencyCodeAt);
        $this->assertLessThan($dependencyCodeAt, $archivedAt, 'the archive is made after dependency code has run beside it');

        /** @var array<string, string> $env */
        $env = self::jobs()['publish']['env'] ?? [];
        $this->assertSame('${{ needs.build.outputs.archive-sha256 }}', $env['ARCHIVE_SHA256'] ?? null);

        $checkedAt = strpos($publish, '"$ARCHIVE_SHA256"');
        $this->assertNotFalse($checkedAt, 'the publishing job signs an archive it never compared');
        $this->assertLessThan((int) strpos($publish, 'cosign sign-blob'), $checkedAt, 'the archive is compared after it is signed');
    }

    /**
     * 🛑 RM-38: what is published is what was scanned. The scan job saves the
     * image and gives its digest as an output; the publishing job compares it
     * before it pushes, and builds nothing.
     */
    public function test_the_images_published_are_the_ones_scanned(): void
    {
        $jobs = self::jobs();

        /** @var array{include: list<array{publish?: string}>} $matrix */
        $matrix = $jobs['images']['strategy']['matrix'];
        $published = array_values(array_filter(array_column($matrix['include'], 'publish')));
        $this->assertGreaterThanOrEqual(9, count($published));

        $outputs = array_map(static fn (string $name): string => '${{ steps.keep.outputs.'.$name.' }}', $published);
        $this->assertEqualsCanonicalizing(array_combine($published, $outputs), $jobs['images']['outputs'] ?? null, 'an image is scanned and its digest never reaches the publishing job');

        /** @var list<array{id?: string, name?: string, uses?: string, with?: array<string, string>}> $steps */
        $steps = $jobs['images']['steps'];
        $scan = $keep = -1;

        foreach ($steps as $i => $step) {
            $scan = ($step['with']['exit-code'] ?? '') === '1' ? $i : $scan;
            $keep = ($step['id'] ?? '') === 'keep' ? $i : $keep;
        }

        $this->assertGreaterThan(-1, $scan);
        $this->assertGreaterThan($scan, $keep, 'an image is handed on before it is scanned');

        $publish = self::script('publish');
        $this->assertStringNotContainsString('docker build', $publish, 'the publishing job builds an image nothing scanned');

        $compared = strpos($publish, '"$actual" != "$expected"');
        $this->assertNotFalse($compared);
        $this->assertLessThan((int) strpos($publish, 'docker push'), $compared, 'an image is pushed before it is compared');
    }

    /**
     * 🛑 RM-38: an image is signed, attested and verified by its digest, and
     * verified by somebody with no account, before the release is public.
     */
    public function test_every_image_is_signed_and_verified_by_digest(): void
    {
        $publish = self::script('publish');

        foreach (['cosign sign --yes', 'cosign attest --yes'] as $signing) {
            $this->assertStringContainsString('"${REGISTRY}/${name}@${digest}"', self::command(explode($signing, $publish, 2)[1] ?? ''), "{$signing} names something other than a digest");
        }

        $loggedOut = strpos($publish, 'docker logout ghcr.io');
        $this->assertNotFalse($loggedOut, 'the images are only ever read by the account that pushed them');

        foreach (['cosign verify \\', 'cosign verify-attestation \\'] as $verifying) {
            $at = strpos($publish, $verifying);
            $this->assertNotFalse($at);
            $this->assertGreaterThan($loggedOut, $at);

            $command = self::command(substr($publish, $at));
            $this->assertStringContainsString('--certificate-identity "$identity"', $command);
            $this->assertStringContainsString('--certificate-github-workflow-trigger push', $command);
            $this->assertStringContainsString('"$image"', $command);
            $this->assertLessThan((int) strpos($publish, 'gh release create'), $at, 'the release is public before its images are verified');
        }

        $this->assertStringNotContainsString(':latest', $publish, 'a name that moves upgrades a host nobody was looking at');
    }

    /**
     * Runs the version step with `$tag` as the requested ref.
     *
     * @return array{0: int, 1: string} the exit code, and what the step wrote to `$GITHUB_OUTPUT`
     */
    private static function runVersionStep(string $script, string $tag): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'docup-output-');

        try {
            $result = (new Factory)
                ->env(['REQUESTED' => $tag, 'GITHUB_OUTPUT' => $file])
                ->run(['bash', '-c', $script]);

            return [(int) $result->exitCode(), (string) file_get_contents($file)];
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** One shell command with its continuation lines, from the text after its name. */
    private static function command(string $segment): string
    {
        $lines = [];

        foreach (explode("\n", $segment) as $line) {
            $lines[] = $line;

            if (! str_ends_with(rtrim($line), '\\')) {
                break;
            }
        }

        return implode("\n", $lines);
    }

    /** @return array<string, array<string, mixed>> */
    private static function jobs(): array
    {
        /** @var array{jobs: array<string, array<string, mixed>>} $workflow */
        $workflow = Yaml::parseFile(self::RELEASE);

        return $workflow['jobs'];
    }

    private static function script(string $job): string
    {
        /** @var list<array{run?: string}> $steps */
        $steps = self::jobs()[$job]['steps'] ?? [];

        return implode("\n", array_map(static fn (array $step): string => $step['run'] ?? '', $steps));
    }
}
