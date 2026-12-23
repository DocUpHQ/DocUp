<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\ApplicationKeyCheck;
use App\Console\Doctor\Checks\CompiledAssetsCheck;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Providers\AppServiceProvider;
use App\Support\Origins;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Phase 36's `firstrun` and `provenance` cases from the permanent abuse
 * corpus (§9.4).
 *
 * Driven from `corpus.json` so the case text and the assertion cannot drift
 * apart, and kept separate from {@see FirstRunTest} because the corpus is a
 * permanent commitment and that file is free to be reorganised.
 *
 * 🛑 `firstrun-001` is the one that was live: the shipped stack could not be
 * installed from a clean clone, because both of its build outputs are
 * gitignored and no document said to produce them.
 */
final class FirstRunCorpusTest extends TestCase
{
    /** `firstrun-001` — the README's steps work from a clone. */
    public function test_firstrun_001_a_clone_can_be_built_by_following_the_readme(): void
    {
        $case = $this->case('firstrun-001');
        $this->assertSame('8.1.9', $case['defends']);

        $readme = (string) file_get_contents(base_path('README.md'));

        // Both build outputs really are absent from the repository, so
        // something has to make them.
        $ignore = (string) file_get_contents(base_path('.gitignore'));
        $this->assertStringContainsString('/vendor', $ignore);
        $this->assertStringContainsString('/public/build', $ignore);

        /*
         * 🛑 The image does (RM-38): two README steps used to, and an
         * installation ran what they left in the checkout. Both commands, and
         * the build refusing to finish without what they make, in the stage
         * every image's code is copied from.
         */
        $dockerfile = (string) file_get_contents(base_path('deploy/Dockerfile'));
        $this->assertStringContainsString('composer install --no-dev', $dockerfile);
        $this->assertStringContainsString('npm run build', $dockerfile);
        $this->assertStringContainsString('test -s public/build/manifest.json', $dockerfile);
        $this->assertStringContainsString('test -s bootstrap/cache/packages.php', $dockerfile);

        // And the README starts those images before it runs anything in them.
        $this->assertLessThan(
            (int) strpos($readme, 'artisan docup:install'),
            (int) strpos($readme, 'docker compose up -d'),
        );
    }

    /** `firstrun-002` — a skipped asset build is diagnosed, not merely broken. */
    public function test_firstrun_002_doctor_fails_on_a_missing_vite_manifest(): void
    {
        $case = $this->case('firstrun-002');
        $this->assertStringContainsString('docup:doctor', $case['expect']);

        $check = $this->doctorCheck('Compiled dashboard assets');
        $this->assertNotNull($check, 'the corpus commits to this check existing');

        /*
         * 🛑 Run, against a public directory with no build in it, rather than
         * read from the source: the wording survived a check changed to pass
         * (RM-770, B60-1). The real public/ is never touched, so a parallel
         * run is safe.
         */
        $detail = $this->runInAnotherPublicDirectory(static function (): array {
            $report = new DoctorReport;
            (new CompiledAssetsCheck)->run($report);

            return $report->results()[0];
        });

        $this->assertSame('fail', $detail['status']);
        $this->assertStringContainsString('npm ci && npm run build', $detail['detail']);
        $this->assertStringContainsString('blank', $detail['detail']);

        /*
         * 🛑 And the detail says documentation serving is unaffected, because
         * that is the fact that makes this failure confusing: everything an
         * operator can see from outside is working.
         */
        $this->assertStringContainsString('Documentation serving is unaffected', $detail['detail']);
    }

    /** `firstrun-003` — no documented command expands an undefined host variable. */
    public function test_firstrun_003_the_manual_step_does_not_need_a_variable_the_host_lacks(): void
    {
        $case = $this->case('firstrun-003');
        $this->assertSame('8.22.1', $case['defends']);

        $env = (string) file_get_contents(base_path('.env.example'));

        /*
         * 🛑 Scan every documented command for a `$VAR` it expects the
         * operator's shell to hold. The failure this case records is not
         * "one command was wrong" — it is that a command can be wrong in a
         * way only a clean host reveals, so the whole class is checked.
         */
        foreach (['README.md', 'docs/operator/docs/installing.md', 'docs/operator/docs/backup.md'] as $file) {
            foreach (explode("\n", (string) file_get_contents(base_path($file))) as $number => $line) {
                preg_match_all('/-p"\$([A-Z_]+)"/', $line, $matches, PREG_OFFSET_CAPTURE);

                foreach ($matches[0] as [$found, $offset]) {
                    /*
                     * 🛑 Expanded inside a container, by a single-quoted
                     * `sh -c '...'`, where the compose file has put the value,
                     * and nowhere else. `.env.example` defining the name is no
                     * defence: it defines DB_ROOT_PASSWORD, and the operator's
                     * shell still does not hold it, so the defect this case
                     * records passed when it came back (RM-770, B60-2).
                     */
                    $before = substr($line, 0, $offset);
                    $inContainer = str_contains($before, "sh -c '") && substr_count($before, "'") % 2 === 1;

                    $this->assertTrue(
                        $inContainer,
                        "{$file}:".($number + 1)." expands {$found} in the operator's own shell, which a clean host does not have",
                    );
                }
            }
        }

        $this->assertStringContainsString('DB_ROOT_PASSWORD=', $env, 'the premise: .env.example names the variable, and that is no defence');
    }

    /** `firstrun-004` — a key the containers never picked up is diagnosed. */
    public function test_firstrun_004_doctor_reports_a_key_the_containers_predate(): void
    {
        $case = $this->case('firstrun-004');
        $this->assertSame('15.2', $case['defends']);

        $check = $this->doctorCheck('Application key');
        $this->assertNotNull($check, 'the corpus commits to this check existing');

        /*
         * Run, with no key in the process and one in a .env the containers
         * never read (RM-770, B60-1): the strings stayed in the source with
         * the fail() turned into a pass().
         */
        $predates = $this->runWithEnvFile('APP_KEY=base64:'.base64_encode(random_bytes(32))."\n");
        $nowhere = $this->runWithEnvFile("APP_NAME=DocUp\n");

        $this->assertSame('fail', $predates['status']);
        $this->assertSame('fail', $nowhere['status']);

        // The remedy, and 🛑 the anti-remedy, which is the whole point: an
        // operator told to restart would see no change and conclude the
        // product is broken.
        $this->assertStringContainsString('docker compose up -d', $predates['detail']);
        $this->assertStringContainsString('NOT `docker compose restart`', $predates['detail']);
        $this->assertNotSame($predates['detail'], $nowhere['detail'], 'the two failures are told apart');

        $source = $this->checkSource(ApplicationKeyCheck::class);

        /*
         * 🛑 And the detail distinguishes the two failures. "No key anywhere"
         * and "a key your containers predate" have completely different
         * remedies, and a single "APP_KEY missing" message would send the
         * second operator to run the installer again — which writes the same
         * key back to the same file and changes nothing.
         */
        $this->assertStringContainsString('these containers were created before', $source);
        $this->assertStringContainsString('no APP_KEY anywhere', $source);
    }

    /** `provenance-001` — the predicate type is asserted, not just signed over. */
    public function test_provenance_001_the_release_gate_checks_what_the_envelope_claims(): void
    {
        $case = $this->case('provenance-001');
        $this->assertSame('15.6', $case['defends']);

        $workflow = (string) file_get_contents(base_path('.github/workflows/release.yml'));

        /*
         * 🛑 Both halves. Attesting with a type and verifying without one
         * leaves the wrong-type mistake passing the gate, which is the exact
         * failure this case records — and the consequence shows up somewhere
         * else entirely, as a policy rule that silently matches nothing.
         */
        $this->assertStringContainsString('cosign attest-blob', $workflow);

        $verify = (string) strstr($workflow, 'cosign verify-blob-attestation');
        $this->assertNotSame('', $verify, 'the release gate must verify what it attested');
        $this->assertStringContainsString('--type', substr($verify, 0, 400));

        /*
         * The type is derived per file rather than fixed once, because one
         * type for two documents is the mistake that reads as working.
         */
        $this->assertStringContainsString('*.cdx.json)  type=cyclonedx', $workflow);
        $this->assertStringContainsString('*.spdx.json) type=spdx', $workflow);
    }

    /**
     * 🛑 `firstrun-005` (S2-03): the README copies `.env.example` and
     * edits only the hosts, so what that file ships is what a public
     * installation runs with. It shipped `APP_ENV=local` and `APP_DEBUG=true`,
     * and the doctor passed debug mode anywhere outside production.
     */
    public function test_firstrun_005_the_shipped_environment_is_not_a_debug_installation(): void
    {
        $case = $this->case('firstrun-005');
        $this->assertStringContainsString('refuses to boot', $case['expect']);

        $shipped = (string) file_get_contents(base_path('.env.example'));
        $this->assertSame(1, preg_match('/^APP_ENV=production$/m', $shipped), '🛑 .env.example must ship production');
        $this->assertSame(1, preg_match('/^APP_DEBUG=false$/m', $shipped), '🛑 .env.example must ship debug off');

        // The boot refusal: debug mode on a host another machine can reach.
        try {
            Origins::assertDebugIsLocal(true, ['docs-admin.example.com', null]);
            $this->fail('🛑 S2-03: debug mode was accepted on a public origin');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('docs-admin.example.com', $refused->getMessage());
        }

        // A .localhost installation may run it, and debug off is never refused.
        Origins::assertDebugIsLocal(true, ['docup.localhost', 'docup-docs.localhost', 'localhost', null]);
        Origins::assertDebugIsLocal(false, ['docs-admin.example.com']);

        // Wired at boot for HTTP, with debug switched off before the throw, so
        // the refusal is not itself rendered as the debug page.
        $this->assertBootRefusesDebugOnAReachableOrigin();

        // And the doctor fails the same state, outside production too.
        config()->set('app.debug', true);
        config()->set('docup.origins.app', 'docs-admin.example.com');

        $check = $this->doctorCheck('Debug mode');
        $this->assertNotNull($check);
        $this->assertSame('fail', $check['status'], '🛑 S2-03: the doctor passed debug mode on a public origin');
        $this->assertStringContainsString('docs-admin.example.com', $check['detail']);
    }

    /**
     * 🛑 S2-03's other half: production mode must not break the README's trial.
     *
     * `.env.example` ships production, and production forces https on every
     * generated URL. The README's trial is `http://docup.localhost:8080`, where
     * that would send every link and asset to TLS on a plain-HTTP port. So a
     * `.localhost` dashboard keeps the request's scheme and a public one is
     * forced, both in production.
     */
    public function test_firstrun_005_a_localhost_trial_keeps_working_in_production_mode(): void
    {
        $harden = new \ReflectionMethod(AppServiceProvider::class, 'hardenFrameworkDefaults');
        $this->app['env'] = 'production';

        config()->set('docup.origins.app', 'docup.localhost');
        $harden->invoke(new AppServiceProvider($this->app));
        $this->assertStringStartsWith('http://', url('/login'), '🛑 the README trial would link to TLS on a plain-HTTP port');

        config()->set('docup.origins.app', 'docs-admin.example.com');
        $harden->invoke(new AppServiceProvider($this->app));
        $this->assertStringStartsWith('https://', url('/login'), '🛑 a public dashboard must generate https URLs');
    }

    /**
     * The provider's boot step, run as an HTTP worker would run it.
     *
     * Through reflection because the suite runs in a console, where the step
     * deliberately does nothing, and the application caches that answer.
     */
    private function assertBootRefusesDebugOnAReachableOrigin(): void
    {
        config()->set('app.debug', true);
        config()->set('docup.origins.app', 'docs-admin.example.com');

        $console = new \ReflectionProperty(Application::class, 'isRunningInConsole');
        $wasConsole = $console->getValue($this->app);
        $step = new \ReflectionMethod(AppServiceProvider::class, 'refuseDebugOnAReachableOrigin');
        $provider = new AppServiceProvider($this->app);

        try {
            // In a console it stands aside, so the doctor can still run.
            $step->invoke($provider);
            $this->assertTrue(config('app.debug'));

            $console->setValue($this->app, false);

            try {
                $step->invoke($provider);
                $this->fail('🛑 S2-03: an HTTP boot accepted debug mode on a public origin');
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString('docs-admin.example.com', $refused->getMessage());
                $this->assertFalse(config('app.debug'), '🛑 the refusal would be rendered as the debug page');
            }
        } finally {
            $console->setValue($this->app, $wasConsole);
        }
    }

    /**
     * @return array{id: string, category: string, defends: string, input: string, expect: string, note: string}
     */
    private function case(string $id): array
    {
        /** @var array{cases: list<array<string, string>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/AbuseCorpus/corpus.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ($corpus['cases'] as $case) {
            if (($case['id'] ?? null) === $id) {
                /** @var array{id: string, category: string, defends: string, input: string, expect: string, note: string} $case */
                return $case;
            }
        }

        $this->fail('the corpus is append-only (§9.4) and case '.$id.' is missing');
    }

    /** @return array{status: string, check: string, detail: string, ref: string}|null */
    private function doctorCheck(string $name): ?array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $checks */
        $checks = (array) json_decode(Artisan::output(), true);

        foreach ($checks as $check) {
            if ($check['check'] === $name) {
                return $check;
            }
        }

        return null;
    }

    /**
     * The source of one doctor check's run() method.
     *
     * @param  class-string<DoctorCheck>  $check
     *
     * @throws \ReflectionException when the check has no run() method
     */
    /**
     * The key check's verdict with no key in the process and this as `.env`,
     * in a scratch base path so the real one is never touched.
     *
     * @return array{status: string, check: string, detail: string, ref: string}
     */
    private function runWithEnvFile(string $contents): array
    {
        $original = base_path();
        $scratch = sys_get_temp_dir().'/docup-firstrun-'.bin2hex(random_bytes(4));
        mkdir($scratch);
        file_put_contents($scratch.'/.env', $contents);

        config(['app.key' => '']);
        $this->app->setBasePath($scratch);

        try {
            $report = new DoctorReport;
            (new ApplicationKeyCheck)->run($report);

            return $report->results()[0];
        } finally {
            $this->app->setBasePath($original);
            @unlink($scratch.'/.env');
            @rmdir($scratch);
        }
    }

    /**
     * Run with an empty public directory in place of the real one.
     *
     * @template T
     *
     * @param  callable(): T  $run
     * @return T
     */
    private function runInAnotherPublicDirectory(callable $run): mixed
    {
        $original = public_path();
        $scratch = sys_get_temp_dir().'/docup-public-'.bin2hex(random_bytes(4));
        mkdir($scratch);
        $this->app->usePublicPath($scratch);

        try {
            return $run();
        } finally {
            $this->app->usePublicPath($original);
            @rmdir($scratch);
        }
    }

    private function checkSource(string $check): string
    {
        $reflected = new \ReflectionMethod($check, 'run');
        $file = (string) $reflected->getFileName();
        $lines = (array) file($file);

        return implode('', array_slice(
            $lines,
            $reflected->getStartLine() - 1,
            $reflected->getEndLine() - $reflected->getStartLine() + 1,
        ));
    }
}
