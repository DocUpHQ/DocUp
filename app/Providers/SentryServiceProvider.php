<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Providers;

use App\Egress\SentryTransport;
use Illuminate\Support\ServiceProvider;
use Sentry\ClientBuilder;
use Sentry\Laravel\Version;

/**
 * Sends Sentry's events through {@see SentryTransport} (SPEC 15.1, RM-375).
 *
 * 🛑 The SDK ships its own curl client, which no architecture test can see
 * because it lives in `vendor/`. Replacing it here keeps §8.3.9's rule whole:
 * every HTTP request DocUp makes is written in `App\Egress`, where a reviewer
 * looking for outbound paths finds it, and it carries that namespace's
 * controls (no redirects, one short clock, a response cap).
 *
 * The package registers its `ClientBuilder` binding before this provider
 * runs (package providers come first), so this extends it rather than
 * replacing it, and keeps everything else the package configures.
 */
final class SentryServiceProvider extends ServiceProvider
{
    /**
     * Put DocUp's transport on every client the SDK builds, and take away
     * the log channels the package adds.
     */
    public function register(): void
    {
        /*
         * 🛑 The package registers `sentry` and `sentry_logs` log channels.
         * Either would forward log lines to Sentry, which DocUp does not do
         * (errors only, SPEC 15.1), and neither carries §8.5.21's redaction
         * tap that `ArchitectureTest` requires of every channel. Nothing
         * names them, so removing them changes no logging.
         */
        $channels = config('logging.channels');

        if (is_array($channels)) {
            $channels = array_diff_key($channels, ['sentry' => true, 'sentry_logs' => true]);
            config(['logging.channels' => $channels]);
        }

        $this->app->extend(
            ClientBuilder::class,
            static fn (ClientBuilder $builder): ClientBuilder => $builder->setHttpClient(
                new SentryTransport(Version::SDK_IDENTIFIER, Version::SDK_VERSION),
            ),
        );
    }
}
