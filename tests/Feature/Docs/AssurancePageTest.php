<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\DogfoodPlan;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * `docs/operator/docs/asvs.md` - the published matrix (§17 Phase 37, §9.3.1).
 *
 * 🛑 Phase 37's exit criterion says **published**, and publishing is where a
 * conformance claim usually goes wrong: a page written beside the data it
 * describes is a second source of truth, and the published one is both the one
 * a buyer reads and the one nobody regenerates. So the page is GENERATED from
 * `resources/assurance/asvs-matrix.yaml`, and this test asserts that the
 * committed page is byte-identical to what the generator produces.
 *
 * The consequence is the point: the only way to change the published matrix is
 * to change the matrix. Editing the page fails here, and changing the matrix
 * without regenerating fails here too.
 */
final class AssurancePageTest extends TestCase
{
    private const string PAGE = __DIR__.'/../../../docs/operator/docs/asvs.md';

    /**
     * 🛑 The committed page is exactly what the generator produces.
     *
     * The remedy is in the failure message, because a developer who has just
     * changed a matrix row should not have to go and find out how to republish.
     */
    public function test_the_published_page_is_the_generated_one(): void
    {
        $before = (string) file_get_contents(self::PAGE);

        Artisan::call('docup:asvs', ['--publish' => true], new BufferedOutput);

        $after = (string) file_get_contents(self::PAGE);

        // Put it back before asserting, so a failing run leaves no diff behind.
        file_put_contents(self::PAGE, $before);

        $this->assertSame(
            $after,
            $before,
            'docs/operator/docs/asvs.md is not what the matrix generates. Either the page was '
            .'edited by hand - it is generated, so do not - or a matrix row changed without '
            ."republishing. Run:\n\n    php artisan docup:asvs --publish\n",
        );
    }

    /**
     * 🛑 The page carries the warning, and it is not softened.
     *
     * A conformance matrix published by the people who wrote the software is
     * worth something only if it says so. The paragraph stating that these are
     * a maintainer's attestations rather than an independent review is the
     * single most important thing on the page, and the easiest thing to quietly
     * delete during a tidy-up before a release.
     */
    public function test_the_page_does_not_overstate_what_it_is(): void
    {
        /*
         * Whitespace-normalised, because the page's prose is hard-wrapped and
         * a wrap point is an artefact of a line width rather than of meaning.
         * Asserting on the wrapped form would make a reflow a test failure,
         * which teaches people to change the test instead of the page.
         */
        $page = (string) preg_replace('/\s+/', ' ', $this->page());

        foreach ([
            'not an independent review',
            "maintainer's attestation",
            'does not confer it',
            'decide whether *you* accept it',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $page, 'the page no longer says: '.$phrase);
        }

        // And it does not reproduce the standard, which would be a licence
        // question as well as a staleness one.
        $this->assertStringNotContainsString('Verify that', $page);
        $this->assertStringContainsString('Requirement text is not reproduced here', $page);
    }

    /**
     * Every row reaches the page, and the totals are the matrix's own.
     *
     * Asserted against the command's JSON rather than against figures typed
     * here, so the page and the check cannot disagree about coverage.
     */
    public function test_every_row_reaches_the_page(): void
    {
        $output = new BufferedOutput;

        Artisan::call('docup:asvs', ['--json' => true], $output);

        /** @var array{target: int, rows: int, counts: array<string, array<string, int>>} $report */
        $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

        $page = $this->page();

        $this->assertSame(
            $report['rows'],
            preg_match_all('/^### V\d+\.\d+\.\d+$/m', $page),
            'the page does not carry one section per matrix row',
        );

        $this->assertStringContainsString(
            '| **Total** | **'.$report['rows'].'** |',
            str_replace(['** | **'], ['** | **'], $page),
            'the page total does not match the matrix row count',
        );

        // 🛑 Every chapter of the standard appears, including the ones that are
        // wholly not applicable - an omitted chapter is how a matrix looks
        // complete while covering less than it claims.
        $this->assertCount(17, $report['counts']);

        foreach (array_keys($report['counts']) as $chapter) {
            $this->assertMatchesRegularExpression(
                '/^## '.preg_quote($chapter, '/').' /m',
                $page,
                'chapter '.$chapter.' has no section on the page',
            );
        }
    }

    /** The page is registered in the plan and in both navs. */
    public function test_the_page_is_registered_everywhere(): void
    {
        $operator = collect(DogfoodPlan::guides())->firstWhere('key', 'docup-operator');

        $this->assertNotNull($operator);
        $this->assertContains('asvs', $operator['pages']);

        foreach ([
            __DIR__.'/../../../docs/operator/.docup.yaml' => 'asvs.html',
            __DIR__.'/../../../docs/operator/mkdocs.yml' => 'asvs.md',
            __DIR__.'/../../../mkdocs.yml' => 'operator/docs/asvs.md',
        ] as $path => $needle) {
            $this->assertStringContainsString(
                $needle,
                (string) file_get_contents($path),
                basename($path).' does not list the page',
            );
        }
    }

    private function page(): string
    {
        return (string) file_get_contents(self::PAGE);
    }
}
