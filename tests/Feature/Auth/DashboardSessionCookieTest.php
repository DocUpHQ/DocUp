<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Middleware\EnforceSessionLifetime;
use App\Readers\ReaderCookies;
use Dotenv\Dotenv;
use Tests\TestCase;

/**
 * 🛑 §12.4's dashboard row, held against the two files that can move it.
 *
 * > `__Host-docup_session` | dashboard host | idle 15 m / abs 12 h | dashboard
 * > session
 *
 * Both had moved, and neither far enough to break a login, which is why nothing
 * noticed: `config/session.php` derived the name from `APP_NAME` and produced
 * `__Host-docup-session`, and `.env.example` — the file most installations'
 * `.env` starts as — set a two-hour lifetime and turned encryption at rest off.
 */
final class DashboardSessionCookieTest extends TestCase
{
    /**
     * The only `SESSION_*` variables `.env.example` may set: where the session
     * is stored, which is a deployment's choice and not §12.4's.
     */
    private const array PLUMBING = ['SESSION_DRIVER', 'SESSION_CONNECTION', 'SESSION_TABLE', 'SESSION_STORE'];

    /** 🛑 The name is §12.4's, and nothing in the environment can change it. */
    public function test_the_session_cookie_has_section_12_4_s_name(): void
    {
        /*
         * Written out rather than read from {@see ReaderCookies::DASHBOARD}:
         * the constant is half of what is being checked, and a test that asked
         * it would agree with any value it was given.
         */
        $this->assertSame('__Host-docup_session', config('session.cookie'), '🛑 §12.4 names the dashboard session cookie');
        $this->assertSame(ReaderCookies::DASHBOARD, config('session.cookie'), 'one table, so one name');

        /*
         * 🛑 Neither variable that used to decide the name decides it now. A
         * `SESSION_COOKIE` without the prefix would have dropped `__Host-` —
         * and with it the guarantee that no sibling host can plant this cookie.
         */
        $this->assertSame(
            '__Host-docup_session',
            self::shippedSessionConfig(['SESSION_COOKIE' => 'laravel_session', 'APP_NAME' => 'Acme Docs'])['cookie'],
            '🛑 §12.4: the environment cannot rename the dashboard session cookie',
        );
    }

    /**
     * 🛑 The rest of the row, and §8.13.3's attributes, as `config/session.php`
     * ships them.
     *
     * Read with every `SESSION_*` variable absent, so what is asserted is the
     * file's own defaults rather than the `.env` of whichever machine runs the
     * suite — which may well be a copy of the old `.env.example`.
     */
    public function test_config_session_ships_section_12_4_s_attributes(): void
    {
        $config = self::shippedSessionConfig();

        $this->assertTrue($config['secure'], '🛑 __Host- requires Secure');
        $this->assertTrue($config['http_only'], '🛑 §12.4: HttpOnly');
        $this->assertSame('lax', $config['same_site'], '🛑 §12.4: SameSite=Lax');
        $this->assertSame('/', $config['path'], '🛑 __Host- requires Path=/');
        $this->assertNull($config['domain'], '🛑 __Host- forbids a Domain attribute');

        /*
         * §12.4's TTL column, "idle 15 m / abs 12 h". The store's lifetime is
         * the absolute ceiling, in the minutes Laravel counts; the idle limit
         * is {@see EnforceSessionLifetime}'s, because Laravel's one `lifetime`
         * is renewed by every request.
         */
        $this->assertSame(12 * 60, $config['lifetime'], '🛑 §12.4: abs 12 h');

        /*
         * And the middleware's two numbers, read by reflection: the analyser
         * types a final class's constant as its literal and calls a direct
         * comparison always true, when the point is to fail the day somebody
         * edits the literal. `SessionSecurityTest` proves the middleware
         * enforces whatever these say; this proves they say what §12.4 says.
         */
        $this->assertSame(
            15,
            (new \ReflectionClassConstant(EnforceSessionLifetime::class, 'IDLE_MINUTES'))->getValue(),
            '🛑 §12.4: idle 15 m',
        );
        $this->assertSame(
            12,
            (new \ReflectionClassConstant(EnforceSessionLifetime::class, 'ABSOLUTE_HOURS'))->getValue(),
            '🛑 §12.4: abs 12 h',
        );

        $this->assertTrue($config['encrypt'], '🛑 §8.22.7: the payload is personal data, encrypted at rest');
    }

    /**
     * 🛑 RM-160 (O-17): the environment cannot weaken the cookie.
     *
     * Each attribute is presented with the value that would weaken it, and
     * the file still ships §12.4's. They had been `env()` reads, a second way
     * to unset Secure or widen the Domain outside the unsafe-modes registry.
     */
    public function test_the_environment_cannot_weaken_the_cookie(): void
    {
        $config = self::shippedSessionConfig([
            'SESSION_SECURE_COOKIE' => 'false',
            'SESSION_HTTP_ONLY' => 'false',
            'SESSION_SAME_SITE' => 'none',
            'SESSION_DOMAIN' => '.example.com',
            'SESSION_PATH' => '/docs',
            'SESSION_PARTITIONED_COOKIE' => 'true',
        ]);

        $this->assertTrue($config['secure']);
        $this->assertTrue($config['http_only']);
        $this->assertSame('lax', $config['same_site']);
        $this->assertNull($config['domain']);
        $this->assertSame('/', $config['path']);
        $this->assertFalse($config['partitioned']);
    }

    /**
     * 🛑 And `.env.example` restates none of it.
     *
     * A value in `.env` silently overrides `config/session.php`, so any copy
     * here is a second source — and this is the copy that drifted. Asserted as
     * "absent" rather than "equal", because an equal copy is still the one that
     * goes stale when the configuration next changes.
     */
    public function test_the_example_environment_sets_nothing_section_12_4_governs(): void
    {
        $example = Dotenv::parse((string) file_get_contents(base_path('.env.example')));

        $restated = array_values(array_filter(
            array_keys($example),
            static fn (string $name): bool => str_starts_with($name, 'SESSION_') && ! in_array($name, self::PLUMBING, true),
        ));

        $this->assertSame(
            [],
            $restated,
            '🛑 §12.4 / §8.13.3: .env.example overrides config/session.php with '.implode(', ', $restated),
        );
    }

    /**
     * `config/session.php` evaluated as it ships.
     *
     * Every `SESSION_*` variable is removed from the three places `env()` reads
     * for the duration, plus any variable in `$present`, which is then set to
     * the given value; everything is restored afterwards.
     *
     * @param  array<string, string>  $present  variables to present, to prove they change nothing
     * @return array<string, mixed>
     */
    private static function shippedSessionConfig(array $present = []): array
    {
        $names = [];

        foreach ([array_keys($_SERVER), array_keys($_ENV), array_keys(getenv()), array_keys($present)] as $keys) {
            foreach ($keys as $name) {
                if (is_string($name) && (str_starts_with($name, 'SESSION_') || array_key_exists($name, $present))) {
                    $names[$name] = true;
                }
            }
        }

        /** @var array<string, array{0: mixed, 1: mixed, 2: string|false}> $saved */
        $saved = [];

        foreach (array_keys($names) as $name) {
            $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];

            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        }

        foreach ($present as $name => $value) {
            $_SERVER[$name] = $value;
            $_ENV[$name] = $value;
            putenv($name.'='.$value);
        }

        try {
            /** @var array<string, mixed> $config */
            $config = require base_path('config/session.php');

            return $config;
        } finally {
            foreach ($saved as $name => [$server, $env, $process]) {
                unset($_SERVER[$name], $_ENV[$name]);
                putenv($name);

                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }

                if ($env !== null) {
                    $_ENV[$name] = $env;
                }

                if ($process !== false) {
                    putenv($name.'='.$process);
                }
            }
        }
    }
}
