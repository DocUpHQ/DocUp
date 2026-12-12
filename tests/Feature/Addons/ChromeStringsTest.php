<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Addons;

use App\Addons\ChromeStrings;
use Tests\TestCase;

/**
 * 🛑 §9.5.3: the chrome's own strings follow the DOCUMENTATION's language
 * (Phase 43, RM-20 D1-06), through the same resolver as the reader pages.
 *
 * The runtime half — that docup.js renders what it is given, as text, and
 * that its English defaults match lang/en/reader.php — is in
 * tests/js/chrome-runtime.test.mjs.
 */
final class ChromeStringsTest extends TestCase
{
    public function test_a_french_version_gets_french_chrome(): void
    {
        $strings = ChromeStrings::for('fr');

        $this->assertSame('Rechercher', $strings['search']);
        $this->assertSame('Cette page vous a-t-elle été utile ?', $strings['feedback_question']);
    }

    public function test_a_regional_tag_falls_back_to_its_language(): void
    {
        $this->assertSame(ChromeStrings::for('fr'), ChromeStrings::for('fr-CA'));
    }

    public function test_a_language_without_a_catalogue_is_english(): void
    {
        $english = ChromeStrings::for('en');

        $this->assertSame('Search', $english['search']);
        $this->assertSame($english, ChromeStrings::for('de'));
        $this->assertSame($english, ChromeStrings::for(null));
        $this->assertSame($english, ChromeStrings::for('../../etc'), 'never a path');
    }

    /**
     * The placeholders survive to the runtime, which fills them: a payload
     * carrying a finished sentence could not be re-rendered by an `api_only`
     * consumer (§8.14.3).
     */
    public function test_templates_keep_their_placeholders(): void
    {
        $this->assertStringContainsString(':version', ChromeStrings::for('en')['banner_old_version']);
        $this->assertStringContainsString(':version', ChromeStrings::for('fr')['banner_old_version']);
        $this->assertStringContainsString(':count', ChromeStrings::for('fr')['search_results']);
    }

    public function test_every_language_offers_every_key(): void
    {
        $keys = array_keys(ChromeStrings::for('en'));
        sort($keys);

        $french = array_keys(ChromeStrings::for('fr'));
        sort($french);

        $this->assertSame($keys, $french);
    }
}
