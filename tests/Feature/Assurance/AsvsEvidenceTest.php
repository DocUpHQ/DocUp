<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use App\Operations\AsvsEvidence;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A cited test is evidence only if the gate ran it and it passed (RM-72).
 *
 * The review (D2-09) found that `docup:asvs --check` proves a citation exists
 * and nothing more. These tests hold the judgement AsvsEvidence makes over the
 * gate's JUnit reports, including the case that matters most: a test that
 * skips in one job and runs in another is evidence; one that only ever skips
 * is not.
 */
final class AsvsEvidenceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/asvs-evidence-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function a_method_matches_its_prettified_name_in_either_style(): void
    {
        $evidence = $this->evidence(self::report([
            ['Tests\Feature\Foo\BarTest', 'A push outside every subtree triggers nothing', 'passed'],
            ['Tests\Feature\Foo\BarTest', 'It refuses a v5 2 6 header', 'passed'],
        ]));

        $this->assertNull($evidence->verdict('tests/Feature/Foo/BarTest.php::test_a_push_outside_every_subtree_triggers_nothing'));
        $this->assertNull($evidence->verdict('tests/Feature/Foo/BarTest.php::testItRefusesAV526Header'));
        $this->assertNull($evidence->verdict('tests/Feature/Foo/BarTest.php::it_refuses_a_v5_2_6_header'));
    }

    #[Test]
    public function skipped_in_one_job_and_passed_in_another_is_evidence(): void
    {
        $evidence = $this->evidence(
            self::report([['Tests\Feature\Builds\SandboxTest', 'The container cannot reach the network', 'skipped']]),
            self::report([['Tests\Feature\Builds\SandboxTest', 'The container cannot reach the network', 'passed']]),
        );

        $this->assertNull($evidence->verdict('tests/Feature/Builds/SandboxTest.php::test_the_container_cannot_reach_the_network'));
    }

    #[Test]
    public function a_test_that_only_ever_skipped_is_not_evidence(): void
    {
        $evidence = $this->evidence(
            self::report([['Tests\Feature\Builds\SandboxTest', 'The container cannot reach the network', 'skipped']]),
            self::report([['Tests\Feature\Builds\SandboxTest', 'The container cannot reach the network', 'skipped']]),
        );

        $this->assertSame('only ever skipped', $evidence->verdict('tests/Feature/Builds/SandboxTest.php::test_the_container_cannot_reach_the_network'));
    }

    #[Test]
    public function a_test_no_job_ran_is_not_evidence(): void
    {
        $evidence = $this->evidence(self::report([['Tests\Feature\Foo\BarTest', 'Something else', 'passed']]));

        $this->assertSame('never ran in any job', $evidence->verdict('tests/Feature/Foo/BarTest.php::test_the_cited_one'));
        $this->assertSame('never ran in any job', $evidence->verdict('tests/Feature/Foo/OtherTest.php::test_something_else'));
    }

    #[Test]
    public function a_failure_in_any_job_outweighs_a_pass_in_another(): void
    {
        $evidence = $this->evidence(
            self::report([['Tests\Feature\Foo\BarTest', 'The thing holds', 'passed']]),
            self::report([['Tests\Feature\Foo\BarTest', 'The thing holds', 'failed']]),
        );

        $this->assertSame('failed', $evidence->verdict('tests/Feature/Foo/BarTest.php::test_the_thing_holds'));
    }

    #[Test]
    public function every_data_set_counts_under_its_method(): void
    {
        $evidence = $this->evidence(self::report([
            ['Tests\Feature\Foo\BarTest', 'The header is refused with data set "cr"', 'passed'],
            ['Tests\Feature\Foo\BarTest', 'The header is refused with data set "lf"', 'failed'],
        ]));

        $this->assertSame('failed', $evidence->verdict('tests/Feature/Foo/BarTest.php::test_the_header_is_refused'));
    }

    #[Test]
    public function a_whole_file_citation_is_judged_by_every_case_in_the_file(): void
    {
        $passing = $this->evidence(self::report([
            ['Tests\Arch\LayersTest', 'Controllers do not query', 'passed'],
            ['Tests\Arch\LayersTest', 'Models do not render', 'passed'],
        ]));

        $this->assertNull($passing->verdict('tests/Arch/LayersTest.php'));

        $skipping = $this->evidence(self::report([['Tests\Arch\LayersTest', 'Controllers do not query', 'skipped']]));

        $this->assertSame('only ever skipped', $skipping->verdict('tests/Arch/LayersTest.php'));
    }

    #[Test]
    public function only_test_rows_are_judged(): void
    {
        $evidence = $this->evidence(self::report([['Tests\Feature\Foo\BarTest', 'Something', 'passed']]));

        $this->assertSame(['V1.1.1 -> tests/Feature/Foo/BarTest.php::test_missing (never ran in any job)'], $evidence->unproven([
            'V1.1.1' => ['disposition' => 'test', 'tests' => ['tests/Feature/Foo/BarTest.php::test_missing']],
            'V1.1.2' => ['disposition' => 'compensating', 'tests' => ['tests/Feature/Foo/BarTest.php::test_also_missing']],
        ]));
    }

    #[Test]
    public function no_report_and_a_report_with_a_dtd_are_refused(): void
    {
        try {
            AsvsEvidence::fromDirectory($this->directory);
            $this->fail('an empty directory was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no JUnit report', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('declares a DTD');

        (new AsvsEvidence)->add('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><testsuites/>');
    }

    #[Test]
    public function the_command_fails_when_a_cited_test_did_not_pass(): void
    {
        // A report in which the matrix's tests did not run: every citation is
        // unproven, and --check must say so and exit non-zero.
        File::put($this->directory.'/nothing.xml', self::report([['Tests\Feature\Foo\BarTest', 'Unrelated', 'passed']]));

        /** @var PendingCommand $unproven */
        $unproven = $this->artisan('docup:asvs', ['--check' => true, '--evidence' => $this->directory]);
        $unproven->expectsOutputToContain('Cited tests that never passed in the gate')->assertFailed();

        /** @var PendingCommand $absent */
        $absent = $this->artisan('docup:asvs', ['--check' => true, '--evidence' => $this->directory.'/absent']);
        $absent->assertFailed();
    }

    /**
     * The format is PHPUnit's, through Pest, and a version that changes how a
     * name is written would silently turn every citation into "never ran". So
     * one real report is produced and read back.
     */
    #[Test]
    public function a_real_report_from_this_suite_is_read_back(): void
    {
        $report = $this->directory.'/real.xml';
        $cited = 'tests/Feature/Docs/OperatorCommandsTest.php';

        $result = Process::path(base_path())->timeout(240)
            ->run(['./vendor/bin/pest', $cited, '--colors=never', '--log-junit', $report]);

        $this->assertTrue($result->successful(), $result->output().$result->errorOutput());

        $evidence = AsvsEvidence::fromDirectory($this->directory);

        $this->assertNull($evidence->verdict($cited.'::the_upgrade_order_builds_the_release_rather_than_pulling_an_image'));
        $this->assertNull($evidence->verdict($cited));
        $this->assertSame('never ran in any job', $evidence->verdict($cited.'::a_method_this_file_does_not_have'));
    }

    private function evidence(string ...$reports): AsvsEvidence
    {
        $evidence = new AsvsEvidence;

        foreach ($reports as $report) {
            $evidence->add($report);
        }

        return $evidence;
    }

    /**
     * A JUnit document in the shape PHPUnit writes.
     *
     * @param  list<array{0: string, 1: string, 2: 'passed'|'skipped'|'failed'}>  $cases
     */
    private static function report(array $cases): string
    {
        $body = '';

        foreach ($cases as [$class, $name, $outcome]) {
            $inner = match ($outcome) {
                'skipped' => '<skipped/>',
                'failed' => '<failure type="x">no</failure>',
                'passed' => '',
            };
            $body .= sprintf('<testcase name="%s" class="%s" assertions="1">%s</testcase>', htmlspecialchars($name), htmlspecialchars($class), $inner);
        }

        return '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="x">'.$body.'</testsuite></testsuites>';
    }
}
