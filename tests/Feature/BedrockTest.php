<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The remaining Phase 01 exit criteria: the login page renders, it renders in a
 * second locale, and the framework landmines SPEC 9.3.8 names are closed.
 */
final class BedrockTest extends TestCase
{
    // The seeder test below inserts a row. Rolled back per test so the suite
    // is re-runnable: without this the second run fails on the unique email,
    // which looks like a broken seeder rather than a dirty database.
    use DatabaseTransactions;

    /**
     * §8.2.7 AMENDED this in Phase 36 (§1.1), and the superseded assertion is
     * recorded here rather than deleted, because the change is worth finding.
     *
     * ~~The root path redirects to the login page.~~ **SUPERSEDED (Phase 36,
     * 2026-12-09).** Phase 01 sent every visitor at the dashboard root to
     * `/login`, which told a stranger nothing about what the installation is
     * or publishes. §8.2.7 requires the visibility-filtered project index "at
     * the documentation apex **and at the dashboard root for anonymous
     * visitors**", so an anonymous visitor now gets that page.
     *
     * ~~A SIGNED-IN user keeps Phase 01's behaviour exactly.~~ **SUPERSEDED
     * (2026-12-11, RM-24).** Sending a signed-in user to `/login`
     * made a cycle: the guest guard on `/login` sends them back to `/`. They
     * now go to the landing page, and `Feature\Auth\SignInJourneyTest`
     * follows every hop. `Feature\Installation\ProjectIndexTest` owns the
     * filtering itself.
     */
    public function test_the_root_path_serves_the_public_index_and_sends_a_signed_in_user_to_the_landing_page(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex');

        // RM-24: never to `login`, whose guest guard sent them back here.
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertRedirectToRoute('dashboard');
    }

    public function test_the_login_page_renders(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Sign in')
            // Inertia serialises the component name into JSON, where the
            // slash is escaped as Auth\/Login. Assert on the escaped form.
            ->assertSee('Auth\/Login', escape: false);
    }

    /** SPEC 9.5.2 / Phase 01 exit criterion: the UI renders in a second locale. */
    public function test_the_login_page_renders_in_a_second_locale(): void
    {
        $response = $this->get('/login?locale=fr')->assertOk();

        $response->assertSee('Connexion');
        $response->assertSee('Se connecter');
        $response->assertSee('lang="fr"', escape: false);

        // ...and the English strings are genuinely gone, not merely joined by
        // the French ones, which is what a half-applied locale looks like.
        $response->assertDontSee('>Sign in<', escape: false);
    }

    public function test_an_unknown_locale_falls_back_rather_than_erroring(): void
    {
        $this->get('/login?locale=../../etc/passwd')->assertOk()->assertSee('Sign in');
        $this->get('/login?locale=zz')->assertOk()->assertSee('Sign in');
    }

    public function test_the_sign_in_strings_are_translated_not_copied(): void
    {
        // SPEC 9.5.2: all UI strings in message files from the first string.
        // This checks only that the French sign-in strings are translations
        // rather than copies of the English. That every template takes its copy
        // from a message file, and that every locale has every key, is
        // MessageFilesTest (RM-71). This test's old name claimed both.
        $en = require lang_path('en/auth.php');
        $fr = require lang_path('fr/auth.php');

        $this->assertSame(
            array_keys($en['login']),
            array_keys($fr['login']),
            'the locales have diverged: a key exists in one and not the other',
        );

        foreach ($en['login'] as $key => $value) {
            $this->assertNotSame(
                $value,
                $fr['login'][$key],
                "lang/fr/auth.php key [login.{$key}] is still the English string",
            );
        }
    }

    /**
     * 🛑 SPEC 8.12.16 / 9.3.8: Laravel's ArgonHasher defaults to m=1024 KiB,
     * roughly 19x below the OWASP password-storage floor of 19456 KiB. Phase 00
     * verified the weak default is still current, so this must be overridden and
     * must not regress.
     */
    public function test_argon2id_parameters_meet_the_owasp_floor(): void
    {
        $this->assertGreaterThanOrEqual(19456, (int) config('hashing.argon.memory'));
        $this->assertGreaterThanOrEqual(2, (int) config('hashing.argon.time'));
        $this->assertGreaterThanOrEqual(1, (int) config('hashing.argon.threads'));
    }

    public function test_the_unsafe_mode_registry_defaults_entirely_closed(): void
    {
        // 🛑 SPEC 8.22.11: no security control sits behind a flag that defaults
        // open. Every entry in the registry must be falsy out of the box.
        foreach ((array) config('docup.unsafe') as $flag => $value) {
            $this->assertFalse(
                (bool) $value,
                "unsafe mode [{$flag}] does not default closed (SPEC 8.22.11)",
            );
        }
    }

    public function test_the_data_class_annotation_register_exists(): void
    {
        // SPEC 8.22.7: created in Phase 01, before any domain model, so the
        // first table anyone adds is already covered by the coverage check.
        $this->assertTrue(
            Schema::hasTable('data_class_annotations'),
        );

        foreach (['table_name', 'column_name', 'classification', 'erasure', 'retention_class'] as $column) {
            $this->assertTrue(
                Schema::hasColumn('data_class_annotations', $column),
                "data_class_annotations is missing [{$column}]",
            );
        }
    }

    public function test_hashing_actually_uses_argon2id(): void
    {
        $hash = Hash::driver('argon2id')->make('correct horse battery staple');

        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertTrue(Hash::driver('argon2id')->check('correct horse battery staple', $hash));
    }

    /**
     * 🛑 The development seeder plants an account with a known password, so it
     * must refuse to run anywhere that is not local or testing. `db:seed
     * --force` is a command an operator genuinely reaches for on a real
     * installation, and nothing in the framework stops it.
     */
    public function test_the_development_seeder_refuses_to_run_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/refuses to run in "production"/');

            (new DatabaseSeeder)->run();
        } finally {
            // Restore it explicitly: a leaked environment would silently change
            // what every later test in this process is asserting about.
            $this->app->detectEnvironment(fn (): string => 'testing');
        }
    }

    public function test_the_development_seeder_does_run_in_testing(): void
    {
        // The other half of the pair. A test that only proved the refusal would
        // still pass if the seeder refused everywhere and seeded nothing.
        (new DatabaseSeeder)->run();

        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
    }
}
