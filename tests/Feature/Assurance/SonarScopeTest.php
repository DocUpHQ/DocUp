<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;

/**
 * RM-379: SonarQube Cloud reads DocUp through Automatic Analysis, scoped by
 * `.sonarcloud.properties`, as a report and not a gate.
 *
 * The first analysis (2026-12-20) read the tests as product code, so a
 * fixture's `http://example.test` counted as clear-text traffic in the
 * product, and those findings outnumbered every real one. These hold the
 * scope that stops that, and that the analysis stays outside CI.
 */
final class SonarScopeTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    /** Tests are analysed as tests, and the product as the product. */
    public function test_tests_are_analysed_as_tests(): void
    {
        $scope = self::scope();
        $sources = explode(',', $scope['sonar.sources'] ?? '');

        $this->assertSame('tests', $scope['sonar.tests'] ?? null);
        $this->assertNotContains('tests', $sources);

        foreach (['app', 'config', 'database', 'resources', 'routes'] as $product) {
            $this->assertContains($product, $sources, "{$product}/ is not analysed");
        }
    }

    /** The vendored shadcn-vue kit's findings belong upstream, not here. */
    public function test_the_vendored_kit_is_left_out(): void
    {
        $exclusions = explode(',', self::scope()['sonar.exclusions'] ?? '');

        $this->assertContains('resources/js/Components/ui/**', $exclusions);
        $this->assertFileExists(self::ROOT.'/resources/js/Components/ui/LICENSE', 'the exclusion names vendored code; its licence says so');
    }

    /**
     * 🛑 No workflow runs a Sonar scan and no workflow reads a Sonar token.
     * Automatic Analysis needs neither, so the analysis can hold no merge up
     * and no secret reaches a fork's pull request. Moving to CI-based
     * analysis is a decision to make deliberately, here and in SPEC 9.4.
     */
    public function test_the_analysis_runs_outside_ci(): void
    {
        foreach (glob(self::ROOT.'/.github/workflows/*.yml') ?: [] as $workflow) {
            $text = (string) file_get_contents($workflow);

            $this->assertStringNotContainsStringIgnoringCase('sonarqube-scan-action', $text, basename($workflow));
            $this->assertStringNotContainsString('SONAR_TOKEN', $text, basename($workflow));
        }
    }

    /** RM-394: the README's badge is live, and opens the report it sums up. */
    public function test_the_readme_badge_opens_the_project_it_reports_on(): void
    {
        $this->assertStringContainsString(
            '[![Quality gate](https://sonarcloud.io/api/project_badges/measure?project=DocUpHQ_DocUp&metric=alert_status)]'
            .'(https://sonarcloud.io/project/overview?id=DocUpHQ_DocUp)',
            (string) file_get_contents(self::ROOT.'/README.md'),
        );
    }

    /** RM-394: one description everywhere, in the brand guide's words. */
    public function test_the_description_is_the_brand_guides(): void
    {
        $description = self::scope()['sonar.projectDescription'] ?? '';

        $this->assertNotSame('', $description);
        $this->assertStringContainsString("\"About\": *{$description}*", (string) file_get_contents(self::ROOT.'/BRAND.md'));
    }

    /** @return array<string, string> */
    private static function scope(): array
    {
        $scope = [];

        foreach (file(self::ROOT.'/.sonarcloud.properties', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $scope[trim($key)] = trim($value);
        }

        return $scope;
    }
}
