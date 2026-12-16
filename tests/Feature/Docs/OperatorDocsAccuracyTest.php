<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Addons\ReadTheDocsMapping;
use App\Branding\TokenRegistry;
use App\Http\Controllers\Serving\DocumentController;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 Operator documentation says what the code does, not what it did (RM-142, RM-159).
 *
 * The drift tests check that each token and each mapping is *present* in the
 * manual. These check that five texts the review found wrong are *accurate*,
 * by reading the fact from the code that decides it rather than restating it.
 */
final class OperatorDocsAccuracyTest extends TestCase
{
    /**
     * `security.frame-ancestors` said "not yet enforced … protects nothing"
     * for nine phases after the documentation CSP began carrying it.
     */
    #[Test]
    public function the_frame_ancestors_token_says_it_is_enforced_because_it_is(): void
    {
        $controller = (string) file_get_contents((string) (new \ReflectionClass(DocumentController::class))->getFileName());

        // The fact: the serving controller puts the project's value into the documentation policy.
        $this->assertStringContainsString('DocumentationPolicy::for($frameAncestors)', $controller);
        $this->assertStringContainsString('frameAncestors: $mount->project->frameAncestors', $controller);

        $purpose = TokenRegistry::get('security.frame-ancestors')->purpose;

        $this->assertStringContainsString('**Enforced**', $purpose);
        $this->assertStringNotContainsString('not yet enforced', $purpose);
        $this->assertStringNotContainsString('protects nothing', $purpose);

        $branding = (string) file_get_contents(base_path('docs/operator/docs/branding.md'));
        $this->assertStringNotContainsString('not yet enforced', $branding, 'regenerate with docup:docs:render');
    }

    /**
     * The addons mapping listed a `success` tone that `banner.tone` does not offer.
     */
    #[Test]
    public function the_banner_tone_mapping_names_exactly_the_tones_the_token_offers(): void
    {
        $row = null;

        foreach (ReadTheDocsMapping::all() as $candidate) {
            if ($candidate['token'] === 'banner.tone') {
                $row = $candidate;
            }
        }

        $this->assertNotNull($row, 'the banner.tone mapping row is missing');
        $this->assertSame(1, preg_match('/\*\*tone\*\* — (.+?) — which/u', $row['note'], $match), 'the note no longer lists the tones');

        preg_match_all('/`([a-z]+)`/', $match[1] ?? '', $named);
        $offered = TokenRegistry::get('banner.tone')->options;

        $this->assertSame($offered, $named[1]);
        $this->assertStringNotContainsString('success tone', $row['note']);
        $this->assertStringNotContainsString('success tone', (string) file_get_contents(base_path('docs/operator/docs/addons.md')));
    }

    /**
     * The README promised "the full list of exclusions" and linked a section
     * holding three of its own four. Every exclusion the README states is in
     * the guide it points to, and the README no longer promises a full list.
     */
    #[Test]
    public function every_exclusion_the_readme_states_is_in_the_guide_it_links(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));
        $guide = (string) file_get_contents(base_path('docs/operator/docs/index.md'));

        $this->assertSame(1, preg_match('/## What it deliberately does not do\n(.+?)\n---/s', $readme, $section));
        preg_match_all('/^- \*\*(.+?)\*\*/m', $section[1] ?? '', $stated);

        $this->assertGreaterThanOrEqual(4, count($stated[1]));

        foreach ($stated[1] as $exclusion) {
            $this->assertStringContainsString('**'.$exclusion.'**', $guide, 'the operator guide does not state: '.$exclusion);
        }

        $this->assertStringNotContainsString('full list of exclusions', $readme);
    }

    /**
     * access.md said a denied reader "is sent to" `/_/auth/start`. Since
     * §8.12.23's 401 page they get a page with a link there, and the
     * difference matters to anyone scripting against a private project.
     */
    #[Test]
    public function the_access_guide_describes_the_401_page_a_denied_reader_gets(): void
    {
        $pages = (string) file_get_contents(app_path('Serving/ReaderPages.php'));
        $this->assertStringContainsString("'/_/auth/start?'", $pages, 'the sign-in page no longer links to /_/auth/start');

        $guide = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(base_path('docs/operator/docs/access.md')));

        $this->assertStringContainsString('gets a **401 page with a link to sign in** (§8.12.23), not a redirect', $guide);
        $this->assertStringNotContainsString('may not read and is sent to', $guide);
    }

    /**
     * The search page and `docup:doctor` quote the same measurement of the
     * default driver at §9.2's scale. They once quoted different ones, which
     * said opposite things about whether it is fast enough there.
     */
    #[Test]
    public function the_search_page_quotes_the_measurement_doctor_quotes(): void
    {
        $check = (string) file_get_contents(app_path('Console/Doctor/Checks/SearchCheck.php'));
        $page = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(base_path('docs/operator/docs/search.md')));

        foreach (['500,000 sections', '118 ms', '1.2 s', '10,000 sections'] as $figure) {
            $this->assertStringContainsString($figure, $check, 'the doctor no longer quotes '.$figure.': update search.md to match');
            $this->assertStringContainsString($figure, $page, 'search.md does not quote '.$figure);
        }
    }
}
