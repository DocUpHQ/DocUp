<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Commands\DoctorCommand;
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

        // Both gitignored build outputs have a documented command.
        $this->assertStringContainsString('composer install', $readme);
        $this->assertStringContainsString('npm run build', $readme);

        /*
         * 🛑 And both really are absent from the repository, which is what
         * makes the documented steps load-bearing rather than belt-and-braces.
         * If someone later commits them, this assertion is what tells them to
         * revisit the README rather than leaving two now-pointless steps in
         * front of every new operator.
         */
        $ignore = (string) file_get_contents(base_path('.gitignore'));
        $this->assertStringContainsString('/vendor', $ignore);
        $this->assertStringContainsString('/public/build', $ignore);

        // The ordering, which is the only possible guard for the autoloader.
        $this->assertLessThan(
            (int) strpos($readme, 'artisan docup:install'),
            (int) strpos($readme, 'composer install'),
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
         * 🛑 The remedy is in the detail. This checkout is built, so the live
         * detail is the passing one — the failing path's wording is asserted
         * from the method's source, which is the only way to see it without
         * deleting the manifest out from under a parallel suite run.
         */
        $source = $this->methodSource('checkCompiledAssets');
        $this->assertStringContainsString('npm ci && npm run build', $source);
        $this->assertStringContainsString('blank', $source);

        /*
         * 🛑 And the detail says documentation serving is unaffected, because
         * that is the fact that makes this failure confusing: everything an
         * operator can see from outside is working.
         */
        $this->assertStringContainsString('Documentation serving is unaffected', $source);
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
            $text = (string) file_get_contents(base_path($file));

            preg_match_all('/-p"\$([A-Z_]+)"/', $text, $matches);

            foreach ($matches[1] as $variable) {
                /*
                 * Either `.env.example` defines it — so `cp .env.example .env`
                 * plus a shell that sources it gives the operator a value — or
                 * it is read from inside a container, where the compose file
                 * has already put it.
                 */
                $this->assertTrue(
                    str_contains($env, $variable.'=') || $variable === 'MYSQL_ROOT_PASSWORD',
                    "{$file} expands \${$variable}, which a clean host does not define",
                );
            }
        }
    }

    /** `firstrun-004` — a key the containers never picked up is diagnosed. */
    public function test_firstrun_004_doctor_reports_a_key_the_containers_predate(): void
    {
        $case = $this->case('firstrun-004');
        $this->assertSame('15.2', $case['defends']);

        $check = $this->doctorCheck('Application key');
        $this->assertNotNull($check, 'the corpus commits to this check existing');

        $source = $this->methodSource('checkApplicationKey');

        // The remedy, and 🛑 the anti-remedy, which is the whole point: an
        // operator told to restart would see no change and conclude the
        // product is broken.
        $this->assertStringContainsString('docker compose up -d', $source);
        $this->assertStringContainsString('NOT `docker compose restart`', $source);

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

    private function methodSource(string $method): string
    {
        $reflected = new \ReflectionMethod(DoctorCommand::class, $method);
        $file = (string) $reflected->getFileName();
        $lines = (array) file($file);

        return implode('', array_slice(
            $lines,
            $reflected->getStartLine() - 1,
            $reflected->getEndLine() - $reflected->getStartLine() + 1,
        ));
    }
}
