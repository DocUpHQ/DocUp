<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Artifacts\RejectionCode;
use App\Docs\DogfoodPlan;
use Tests\TestCase;

/**
 * 🛑 §8.8's ingest caps, where somebody who hits one can read them (ASVS
 * 5.0.0 V5.1.1).
 *
 * The ASVS matrix found this one by asking a question nobody inside the build
 * had: V5.1.1 wants the upload limits **documented** — formats, per-file
 * size, total size, file count. Every one of those caps was implemented,
 * tested, enforced before a byte is written, and named in a refusal
 * identifier. None of them appeared anywhere in `docs/`. An author who hit
 * `contract.file_count_exceeded` got a correct refusal and no way to learn
 * what the count was.
 *
 * The test that matters here is the second one: the figures on the page are
 * read back out of the configuration they document. A documentation page
 * stating a cap the application does not enforce is worse than no page,
 * because it is believed — and a cap stated in prose has nothing else keeping
 * it honest as the default moves.
 */
final class UploadLimitsPageTest extends TestCase
{
    private const string PAGE = 'docs/author/docs/uploads.md';

    /** Every cap §8.8 enforces is on the page, with the key that changes it. */
    public function test_the_page_states_every_ingest_cap(): void
    {
        $page = $this->page();

        foreach ([
            'DOCUP_ARTIFACT_MAX_FILES',
            'DOCUP_ARTIFACT_MAX_FILE_BYTES',
            'DOCUP_ARTIFACT_MAX_TOTAL_BYTES',
            'DOCUP_ARTIFACT_MAX_ARCHIVE_BYTES',
            'DOCUP_ARTIFACT_MAX_COMPRESSION_RATIO',
        ] as $key) {
            $this->assertStringContainsString($key, $page, $key.' is not documented');
        }

        // The formats, which V5.1.1 names first and which nothing else states.
        foreach (['zip', 'tar', 'gzipped tar'] as $format) {
            $this->assertStringContainsString($format, $page);
        }

        foreach (['html/', 'pdf/', 'epub/', 'htmlzip/', 'nav/'] as $directory) {
            $this->assertStringContainsString($directory, $page, $directory.' is not documented');
        }

        /*
         * 🛑 The two byte caps are different numbers and a reader who conflates
         * them will size their archive against the wrong one.
         */
        $this->assertStringContainsString('different numbers and both apply', $page);
    }

    /**
     * 🛑 Every figure on the page is the figure the application enforces.
     *
     * Read from `config/artifacts.php` rather than restated here, so this test
     * fails when a default moves and the page does not — which is the only
     * reason to have it.
     */
    public function test_every_documented_cap_matches_the_configured_one(): void
    {
        $page = $this->page();

        $this->assertSame(50_000, config('artifacts.caps.files'));
        $this->assertStringContainsString(
            number_format((int) config('artifacts.caps.files')),
            $page,
            'the file count on the page is not the configured one',
        );

        foreach ([
            'artifacts.caps.file_bytes' => 1,
            'artifacts.caps.total_bytes' => 5,
            'artifacts.caps.archive_bytes' => 1,
        ] as $key => $gigabytes) {
            $bytes = (int) config($key);

            /*
             * Exactly, not to the nearest whole GiB below: intdiv() read a
             * 5.5 GiB cap as "5 GB" and passed (RM-766, B57-5).
             */
            $this->assertSame(
                $gigabytes * 1024 ** 3,
                $bytes,
                $key.' is now '.$bytes.' bytes; the page says '.$gigabytes.' GB',
            );
            $this->assertStringContainsString($gigabytes.' GB', $page);
        }

        $ratio = (float) config('artifacts.caps.compression_ratio');
        $this->assertStringContainsString(
            ((int) $ratio).':1',
            $page,
            'the compression ratio on the page is not the configured one',
        );
    }

    /**
     * The refusal identifiers on the page are ones the application emits.
     *
     * An author reading a code from a failed build must be able to search for
     * it, so a page naming `contract.too_big` would be a dead end that looks
     * like a lead.
     */
    public function test_every_named_refusal_is_one_the_application_emits(): void
    {
        $page = $this->page();
        $emitted = array_map(
            static fn (RejectionCode $code): string => $code->value,
            RejectionCode::cases(),
        );

        $matched = preg_match_all('/`(contract\.[a-z_]+)`/', $page, $matches);

        $this->assertGreaterThan(
            10,
            $matched,
            'the page no longer names the refusal identifiers, which is how an author finds this page',
        );

        foreach (array_unique($matches[1]) as $named) {
            $this->assertContains(
                $named,
                $emitted,
                $named.' is on the page and the application cannot produce it',
            );
        }
    }

    /**
     * 🛑 Each limit's row names the refusal that limit produces. The site
     * limit's row named `contract.quota_exceeded`, which is the organisation's
     * storage quota and has another remedy, and the check above passed it,
     * because that code exists (RM-774, B11-20).
     */
    public function test_each_limits_row_names_its_own_refusal(): void
    {
        $page = $this->page();

        foreach ([
            'DOCUP_ARTIFACT_MAX_FILES' => RejectionCode::FileCountExceeded,
            'DOCUP_ARTIFACT_MAX_FILE_BYTES' => RejectionCode::FileSizeExceeded,
            'DOCUP_ARTIFACT_MAX_TOTAL_BYTES' => RejectionCode::TotalSizeExceeded,
            'DOCUP_ARTIFACT_MAX_COMPRESSION_RATIO' => RejectionCode::CompressionRatioExceeded,
        ] as $setting => $code) {
            $this->assertMatchesRegularExpression(
                '/^\|[^\n]*`'.$setting.'` \| `'.preg_quote($code->value, '/').'` \|$/m',
                $page,
                $setting.'\'s row does not name '.$code->value,
            );
        }
    }

    /**
     * 🛑 A larger archive needs PHP's limits raised too, and the shipped image
     * fixes them at 1 GB: the page said it set them together with the setting,
     * so raising the setting alone looked enough (RM-774, B73-7). The file it
     * gives must be read after the image's own.
     */
    public function test_the_page_says_how_to_raise_phps_limits_on_the_shipped_image(): void
    {
        $page = $this->page();
        $dockerfile = (string) file_get_contents(base_path('deploy/Dockerfile'));

        $this->assertStringContainsString('conf.d/30-docup-uploads.ini', $dockerfile);
        $this->assertStringContainsString('/usr/local/etc/php/conf.d/40-docup-uploads.ini', $page);
        $this->assertStringNotContainsString('sets all three together', $page);
    }

    /**
     * 🛑 The PHP limits, which are the part that fails with somebody else's
     * error message.
     *
     * This is recorded because it already happened: the image shipped PHP's
     * 2M `upload_max_filesize` default while the API documented 1 GB, and
     * nothing caught it because Laravel's test uploads bypass PHP's upload
     * machinery entirely.
     */
    public function test_the_page_names_the_php_limits(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('upload_max_filesize', $page);
        $this->assertStringContainsString('post_max_size', $page);
        $this->assertStringContainsString("PHP's error, not DocUp's", $page);
    }

    /** Registered in all four places a page has to be declared. */
    public function test_the_page_is_registered_everywhere(): void
    {
        $this->assertFileExists(base_path(self::PAGE));

        $this->assertStringContainsString(
            'uploads.html',
            (string) file_get_contents(base_path('docs/author/.docup.yaml')),
        );
        $this->assertStringContainsString(
            'uploads.md',
            (string) file_get_contents(base_path('docs/author/mkdocs.yml')),
        );
        $this->assertStringContainsString(
            'author/docs/uploads.md',
            (string) file_get_contents(base_path('mkdocs.yml')),
        );
        $this->assertContains(self::PAGE, DogfoodPlan::sourcePages());
    }

    private function page(): string
    {
        return (string) file_get_contents(base_path(self::PAGE));
    }
}
