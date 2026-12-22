<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Governance;

use PHPUnit\Framework\TestCase;

/**
 * The README's badges (RM-394, RM-405), held to BRAND.md section 8.
 *
 * A badge is a public claim. Each one opens the evidence behind it, and there
 * are few enough to be read.
 */
final class ReadmeBadgesTest extends TestCase
{
    /** BRAND.md section 8: "at most three badges". */
    private const int LIMIT = 3;

    /** The brand guide's limit holds, and this test and the guide agree on it. */
    public function test_the_readme_keeps_to_the_brand_guides_badge_limit(): void
    {
        $this->assertStringContainsString('at most three badges', self::read('BRAND.md'));
        $this->assertLessThanOrEqual(self::LIMIT, count(self::badges()));
    }

    /** Every badge reports on DocUp and opens DocUp's own results. */
    public function test_every_badge_is_about_this_project_and_opens_its_evidence(): void
    {
        $badges = self::badges();
        $this->assertNotSame([], $badges, 'no badge was found, so this test would prove nothing');

        foreach ($badges as $badge) {
            $this->assertMatchesRegularExpression('#DocUpHQ[/_]DocUp#', $badge['image'], $badge['alt']);
            $this->assertMatchesRegularExpression('#DocUpHQ[/_]DocUp#', $badge['link'], $badge['alt']);
        }
    }

    /** RM-405: CodeRabbit's count opens the pull requests it counts. */
    public function test_the_coderabbit_badge_opens_the_pull_requests_it_reviewed(): void
    {
        $badge = array_column(self::badges(), null, 'alt')['CodeRabbit reviews'] ?? null;

        $this->assertNotNull($badge);
        $this->assertStringStartsWith('https://img.shields.io/coderabbit/prs/github/DocUpHQ/DocUp', $badge['image']);
        $this->assertStringContainsString('reviewed-by:coderabbitai[bot]', urldecode($badge['link']));
    }

    /** @return list<array{alt: string, image: string, link: string}> */
    private static function badges(): array
    {
        preg_match_all('/^\[!\[([^\]]+)\]\(([^)]+)\)\]\(([^)]+)\)$/m', self::read('README.md'), $found, PREG_SET_ORDER);

        return array_map(
            static fn (array $badge): array => ['alt' => $badge[1], 'image' => $badge[2], 'link' => $badge[3]],
            $found,
        );
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(__DIR__.'/../../../'.$file);
    }
}
