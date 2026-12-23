<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\DogfoodPlan;
use Tests\TestCase;

/**
 * 🛑 §8.10's operator page, and the figures in it.
 *
 * TLS automation once shipped with no operator page. The README's "before
 * you let anyone in" list linked "TLS" at `providers.md`, which is about
 * identity providers — a wrong link that reads as a right one, in the one
 * list an operator follows before going live.
 *
 * Prose has no other gate on it, so the figures and the two silent failures
 * get assertions, for the reason {@see RunbookTest} gives. Substance, not
 * wording: a test that pinned sentences would be rewritten by whoever improved
 * the page and would then guard nothing.
 */
final class TlsPageTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/tls.md';

    /** 🛑 The two failures that are silent from inside the application. */
    public function test_the_page_names_both_silent_failures(): void
    {
        $page = $this->page();

        // Port 80, and what going without it actually looks like.
        $this->assertStringContainsString('http-01', $page);
        $this->assertStringContainsString('nothing logged on this side', $page);

        // The startup deadlock, which is a boot refusal rather than a warning.
        $this->assertStringContainsString('deadlock', $page);
        $this->assertStringContainsString('refuses to boot', $page);
    }

    /**
     * The rate budget's figures, which must match the runbook's.
     *
     * 🛑 Two pages stating the same budget differently is worse than one
     * stating it, because an operator mid-incident believes whichever they
     * opened — and this budget is the one whose exhaustion takes a working
     * installation offline a certificate at a time.
     */
    public function test_the_rate_budget_matches_the_runbook(): void
    {
        $page = $this->page();
        $runbook = (string) file_get_contents(base_path('docs/operator/docs/incidents.md'));

        foreach (['50 permits', '202 minutes'] as $figure) {
            $this->assertStringContainsString($figure, $page, "the TLS page must state {$figure}");
            $this->assertStringContainsString($figure, $runbook, "the runbook must state {$figure}");
        }

        // And the Public Suffix List reasoning, which is why the grouping is
        // wrong in the safe direction rather than simply wrong.
        $this->assertStringContainsString('Public Suffix List', $page);
        $this->assertStringContainsString('safe direction', $page);
    }

    /** All three certificate sources, so nobody concludes ACME is the only way. */
    public function test_the_page_covers_every_certificate_source(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('DOCUP_ACME_DIRECTORY', $page);
        $this->assertStringContainsString('docup:tls:certificate', $page);
        $this->assertStringContainsString('docup:tls:probe', $page);

        /*
         * 🛑 And that terminating in front of DocUp moves the trusted-proxy
         * settings onto the critical path. An operator who passes through
         * without setting those gets every reader's IP wrong, which is a
         * rate-limiting and an audit problem at once.
         */
        $this->assertStringContainsString('trusted-proxy', $page);
    }

    /**
     * RM-381: where the installation's own certificates go, and every setting
     * whose name needs one.
     *
     * The page said they were the operator's to provide and gave a command
     * with no arguments, which refuses to run.
     */
    public function test_the_page_says_where_the_installations_certificates_go(): void
    {
        $page = $this->page();

        foreach (['DOCUP_APP_HOST', 'DOCUP_DOCS_APEX', 'DOCUP_ASSET_HOST', 'DOCUP_PREVIEW_APEX'] as $setting) {
            $this->assertStringContainsString('`'.$setting.'`', $page, "{$setting} names a host that needs a certificate");
        }

        preg_match_all('/docup:tls:certificate +(.*)$/m', $page, $calls);
        $this->assertCount(2, $calls[1], 'the import is shown for the installation and for a custom domain');

        foreach ($calls[1] as $call) {
            $this->assertMatchesRegularExpression('/^\S+ --source=upload --chain=\S+ --key=\S+/', $call);
        }
    }

    /** Registered in all four places a page has to be declared. */
    public function test_the_page_is_registered_everywhere(): void
    {
        $this->assertFileExists(base_path(self::PAGE));

        $this->assertStringContainsString(
            'tls.html',
            (string) file_get_contents(base_path('docs/operator/.docup.yaml')),
        );
        $this->assertStringContainsString(
            'tls.md',
            (string) file_get_contents(base_path('docs/operator/mkdocs.yml')),
        );
        $this->assertStringContainsString(
            'operator/docs/tls.md',
            (string) file_get_contents(base_path('mkdocs.yml')),
        );
        $this->assertContains('docs/operator/docs/tls.md', DogfoodPlan::sourcePages());
    }

    /**
     * 🛑 The README's pre-launch list points at this page, not at the identity
     * providers page it used to.
     */
    public function test_the_readme_links_the_right_page(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));

        $this->assertStringContainsString('docs/operator/docs/tls.md', $readme);
        $this->assertStringNotContainsString(
            '**[TLS](docs/operator/docs/providers.md)**',
            $readme,
            'providers.md is about identity providers, not TLS',
        );
    }

    /**
     * 🛑 The README does not tell an operator the installation's own names
     * are covered on demand. It did, so an installation followed it, set its
     * hostnames, and served its dashboard with no certificate on the shipped
     * 8080 and 8443 (RM-774, B75-1).
     */
    public function test_the_readme_says_the_installations_names_need_a_certificate(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));
        $start = strpos($readme, '**[TLS and certificates]');
        $this->assertNotFalse($start, 'the README lists TLS before going live');
        $item = substr($readme, $start, (int) strpos($readme, "\n3. ", $start) - $start);

        $this->assertStringNotContainsString('configure nothing', $item);
        $this->assertStringContainsString('DOCUP_APP_HOST', $item);
        $this->assertStringContainsString('import a certificate', $item);
        $this->assertStringContainsString('DOCUP_HTTPS_PORT=443', $item);
    }

    private function page(): string
    {
        $path = base_path(self::PAGE);

        $this->assertFileExists($path, '§8.10 needs an operator page; TLS is mandatory on every serving host');

        return (string) file_get_contents($path);
    }
}
