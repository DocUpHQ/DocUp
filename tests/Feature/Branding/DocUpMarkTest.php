<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Branding;

use App\Auth\OrganisationContext;
use App\Branding\CascadeLevel;
use App\Branding\DocUpMark;
use App\Branding\ThemeRevisions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * RM-313: DocUp's own mark on the installation's surfaces, and only while the
 * installation has not put its own there.
 */
final class DocUpMarkTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake('theme-assets');
        $this->withoutVite();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * The URIs carry the drawing and not the repository's licence comments,
     * and decode to the file they were built from.
     */
    public function test_each_mark_is_a_data_uri_of_its_svg(): void
    {
        foreach ([
            'docup-symbol-small.svg' => DocUpMark::favicon(),
            'docup-logo.svg' => DocUpMark::logo(),
            'docup-logo-dark.svg' => DocUpMark::logoDark(),
        ] as $file => $uri) {
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri, $file);

            $svg = (string) base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);

            $this->assertStringStartsWith('<svg ', $svg, "{$file}: the licence comment reached the page");
            $this->assertStringContainsString('<title id="t">DocUp</title>', $svg, $file);
            $this->assertStringContainsString(
                $svg,
                (string) file_get_contents(resource_path('brand/'.$file)),
                "{$file}: the URI is not the repository's drawing",
            );
        }
    }

    /** The default name stands for an unbranded installation; any other does not. */
    public function test_only_the_default_name_lets_docups_mark_stand_in(): void
    {
        $this->assertSame('DocUp', DocUpMark::NAME);
        $this->assertTrue(DocUpMark::standsIn('DocUp'));
        $this->assertFalse(DocUpMark::standsIn('Acme Docs'));
        $this->assertFalse(DocUpMark::standsIn('docup'), 'a near-match is an operator\'s own name');
    }

    /** Every dashboard page carries DocUp's favicon, so no tab is blank. */
    public function test_the_dashboard_shell_carries_docups_favicon(): void
    {
        $body = (string) $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString(
            '<link rel="icon" type="image/svg+xml" href="'.DocUpMark::favicon().'">',
            $body,
        );
    }

    /** An unbranded installation's index shows DocUp's logo as its heading. */
    public function test_an_unbranded_installation_index_shows_docups_logo(): void
    {
        $body = (string) $this->get('https://'.$this->apex().'/')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="icon" href="'.DocUpMark::favicon().'">', $body);
        $this->assertStringContainsString('src="'.DocUpMark::logo().'" alt="DocUp" data-docup-mark', $body);
        $this->assertStringContainsString('srcset="'.DocUpMark::logoDark().'"', $body);
    }

    /**
     * 🛑 An installation that has named itself keeps its own name as the
     * heading. DocUp's logo standing over "Acme Hosting" would be DocUp's
     * branding on a page the operator has branded.
     */
    public function test_a_named_installation_index_keeps_its_own_name(): void
    {
        $revisions = ThemeRevisions::make();
        $revisions->publish($revisions->draft(
            level: CascadeLevel::Installation,
            scopeId: null,
            organisationId: null,
            tokens: ['brand.name' => 'Acme Hosting'],
        ));
        Cache::flush();

        $body = (string) $this->get('https://'.$this->apex().'/')->assertOk()->getContent();

        $this->assertStringContainsString('<h1 class="docup-index__name">Acme Hosting</h1>', $body);
        $this->assertStringNotContainsString('data-docup-mark', $body);
        $this->assertStringNotContainsString(DocUpMark::logo(), $body);
    }

    /** `docup.origins.docs`, the host the installation index answers on. */
    private function apex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
