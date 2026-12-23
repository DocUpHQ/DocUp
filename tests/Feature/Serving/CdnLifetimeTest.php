<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Serving\CachePolicy;
use Tests\TestCase;

/**
 * 🛑 RM-526 (§9.3.2): how long a CDN may keep a public page.
 *
 * It was a day, and DocUp purges no CDN, so a project made private stayed
 * public there for up to 24 hours after DocUp began refusing it. The default
 * is now the browser's 60 seconds; an operator who purges by tag may raise it.
 */
final class CdnLifetimeTest extends TestCase
{
    public function test_by_default_a_cdn_keeps_a_page_no_longer_than_a_browser(): void
    {
        config(['docup.cache.cdn_max_age' => null]);

        $directives = CachePolicy::decide(true, true, true, ['p-x']);

        $this->assertTrue($directives->public);
        $this->assertStringContainsString('max-age=60', $directives->cacheControl);
        $this->assertStringContainsString('max-age=60', $directives->cdnCacheControl, '🛑 a CDN keeps a page longer than the browser');
        $this->assertStringNotContainsString('86400', $directives->cdnCacheControl);
    }

    public function test_an_operator_who_purges_may_raise_it_within_bounds(): void
    {
        $lifetimes = ['3600' => 3600, '999999' => 86_400, '5' => 60, 'a day' => 60];

        foreach ($lifetimes as $configured => $expected) {
            config(['docup.cache.cdn_max_age' => (string) $configured]);

            $this->assertSame($expected, CachePolicy::cdnMaxAge(), (string) $configured);
            $this->assertStringContainsString('max-age='.$expected, CachePolicy::decide(true, true, true)->cdnCacheControl);
        }
    }
}
