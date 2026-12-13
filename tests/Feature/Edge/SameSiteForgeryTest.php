<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Tests\TestCase;

/**
 * 🛑 §8.9.5: `PreventRequestForgery` with `allowSameSite: false` (RM-46, B-23).
 *
 * A documentation host is same-site to the dashboard (§8.9.2), and its pages
 * run their author's script. Laravel accepts a POST with no token when the
 * browser says `Sec-Fetch-Site: same-origin`, and also `same-site` if allowed.
 * Allowing it would let a documentation page POST to the dashboard.
 *
 * Laravel skips the check while unit tests run, so each test binds a copy
 * that enforces. Without that, every case here would pass with the check off.
 */
final class SameSiteForgeryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(PreventRequestForgery::class, static fn ($app): PreventRequestForgery => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }

    public function test_a_same_site_post_without_a_token_is_refused(): void
    {
        $this->post(route('reader.password.store'), [], ['Sec-Fetch-Site' => 'same-site'])->assertStatus(419);
        $this->post(route('reader.password.store'), [], ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(419);
    }

    /** The control: the browser's same-origin statement is still honoured. */
    public function test_a_same_origin_post_passes_the_forgery_check(): void
    {
        $response = $this->post(route('reader.password.store'), [], ['Sec-Fetch-Site' => 'same-origin']);

        $this->assertNotSame(419, $response->getStatusCode());
    }

    /** Stated in configuration, so an upgrade that moves the default does not move it. */
    public function test_the_setting_is_stated_not_defaulted(): void
    {
        $this->assertStringContainsString(
            '$middleware->preventRequestForgery(originOnly: false, allowSameSite: false);',
            (string) file_get_contents(base_path('bootstrap/app.php')),
        );
    }
}
