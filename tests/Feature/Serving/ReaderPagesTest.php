<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Serving\NotFoundChain;
use App\Serving\ReaderPages;
use Illuminate\Support\Facades\Route;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §9.5.3 🛑 (RM-20 D1-06): DocUp's own reader-facing pages speak the
 * documentation's language; and §8.12.16 (RM-51 C-05): the edge's access log
 * holds no query string.
 */
final class ReaderPagesTest extends TestCase
{
    /** 🛑 §9.5.3: a French documentation's 404, 401 and 403 are French. */
    public function test_the_pages_use_the_documentation_language(): void
    {
        $french = [
            ReaderPages::notFound('fr'),
            ReaderPages::signIn('fr', '/fr/latest/'),
            ReaderPages::forbidden('fr'),
            ReaderPages::unavailable('fr', 'Annuaire'),
        ];

        foreach ($french as $html) {
            $this->assertStringContainsString('<html lang="fr">', $html);
        }

        $this->assertStringContainsString('Cette page n’existe pas ici', $french[0]);
        $this->assertStringContainsString('Se connecter', $french[1]);
        $this->assertStringContainsString('Annuaire', $french[3]);

        // RM-787 (B04-12): the administrators' link, in French too, to a route that exists.
        $this->assertStringContainsString('Pour les administrateurs', $french[3]);
        preg_match('/href="([^"]+)"/', $french[3], $link);
        $this->assertSame(ReaderPages::dashboardUrl(), $link[1] ?? null);
        $this->assertSame('/dashboard', parse_url(ReaderPages::dashboardUrl(), PHP_URL_PATH));
        $this->assertNotNull(Route::getRoutes()->getByName('dashboard'));
        $this->assertSame('dashboard', Route::getRoutes()->getByName('dashboard')->uri());

        $this->assertStringContainsString('<html lang="en">', ReaderPages::notFound('en'));
        $this->assertStringContainsString('That page is not here', NotFoundChain::builtIn());
    }

    /** A region falls back to its language; an unknown language to English. */
    public function test_the_locale_falls_back_by_subtag_then_to_english(): void
    {
        $this->assertSame('fr', ReaderPages::locale('fr-CA'));
        $this->assertSame('fr', ReaderPages::locale('fr_be'));
        $this->assertSame('en', ReaderPages::locale('xx'));
        $this->assertSame('en', ReaderPages::locale(null));
        $this->assertSame('en', ReaderPages::locale('../../etc/passwd'));
    }

    /**
     * 🛑 A concealed 404's language comes from the path alone, so it cannot
     * differ between a private project and an unknown slug (S2-08).
     */
    public function test_the_concealed_language_is_read_from_the_path_only(): void
    {
        $this->assertSame('fr', ReaderPages::languageOfPath('/fr/latest/missing.html'));
        $this->assertNull(ReaderPages::languageOfPath('/'));
        $this->assertNull(ReaderPages::languageOfPath('/not a language/'));
    }

    /** The flood's response stays the flood's response, in every language. */
    public function test_every_page_is_small_and_self_contained(): void
    {
        foreach (['en', 'fr'] as $language) {
            foreach ([
                ReaderPages::notFound($language),
                ReaderPages::signIn($language, '/a/b/'),
                ReaderPages::forbidden($language),
            ] as $html) {
                foreach (['<link', '<script', '<img', 'url(', 'src=', '<form'] as $reference) {
                    $this->assertStringNotContainsString($reference, $html);
                }

                $this->assertLessThan(2048, strlen($html));
            }
        }
    }

    /** The return path is encoded into the link, never interpolated raw. */
    public function test_the_sign_in_link_encodes_its_return_path(): void
    {
        $html = ReaderPages::signIn('en', '/en/latest/"><script>');

        $this->assertStringNotContainsString('"><script>', $html);
        $this->assertStringContainsString('/_/auth/start?return=%2Fen%2Flatest%2F%22%3E%3Cscript%3E', $html);
    }

    /**
     * RM-402: the 404 page offers sign-in, in the documentation's language,
     * with one link that carries no path, so the page is the same bytes
     * wherever it answers. A tenant's own 404 text keeps it.
     */
    public function test_the_not_found_page_offers_sign_in_with_no_path_in_it(): void
    {
        $this->assertStringContainsString(
            '<p class="s">Have access to this documentation? <a href="/_/auth/start" rel="nofollow">Sign in</a></p>',
            ReaderPages::notFound('en'),
        );
        $this->assertStringContainsString(
            'Vous avez accès à cette documentation ? <a href="/_/auth/start" rel="nofollow">Se connecter</a>',
            ReaderPages::notFound('fr'),
        );

        $custom = ReaderPages::notFound('en', ['heading' => 'Lost?', 'body' => 'Try the index.']);
        $this->assertStringContainsString('Lost?', $custom);
        $this->assertStringContainsString('<a href="/_/auth/start" rel="nofollow">Sign in</a>', $custom);
    }

    /** §8.12.24: interactive means `Sec-Fetch-Mode` and an HTML `Accept`. */
    public function test_interactive_needs_both_signals(): void
    {
        $this->assertTrue(ReaderPages::interactive('navigate', 'text/html,*/*'));
        $this->assertFalse(ReaderPages::interactive(null, 'text/html'));
        $this->assertFalse(ReaderPages::interactive('navigate', 'application/json'));
        $this->assertFalse(ReaderPages::interactive('cors', null));
    }

    /** ReaderPages' own promise: a translation that misses a key fails here. */
    public function test_every_translation_has_every_key(): void
    {
        $english = self::keys(require lang_path('en/reader.php'));

        foreach ((array) glob(lang_path('*/reader.php')) as $file) {
            if (! is_string($file)) {
                continue;
            }

            $this->assertSame($english, self::keys(require $file), $file.' must translate every key lang/en/reader.php has');
        }
    }

    /**
     * 🛑 §8.12.16: "appears in no log". nginx's default format logs the
     * request line with its query string and the Referer; the edge's format
     * logs neither.
     */
    public function test_the_nginx_access_log_holds_no_query_string(): void
    {
        $config = (string) file_get_contents(base_path('deploy/nginx.conf'));

        // 🛑 RM-726: and the error log, which writes the request line on an upstream failure, keeps only `crit`.
        $this->assertMatchesRegularExpression('/^\s*error_log\s+\S+\s+(crit|alert|emerg);/m', $config, 'the nginx error log would record a share link\'s query');
        $this->assertDoesNotMatchRegularExpression('/^\s*error_log\s+\S+\s*;/m', $config);

        $this->assertMatchesRegularExpression('/^\s*access_log\s+\S+\s+docup_redacted;/m', $config);
        $this->assertSame(1, preg_match('/log_format\\s+docup_redacted\\s+(.+?);/s', $config, $format));
        $logged = $format[1] ?? '';
        $this->assertNotSame('', $logged);

        // logging-003: the line carries the path and nothing after it.
        $this->assertSame('path_only', AbuseCorpus::expect('logging-003'));
        $this->assertStringContainsString('$docup_logged_path', $logged);
        $this->assertMatchesRegularExpression('/map\s+\$request_uri\s+\$docup_logged_path\s*\{\s*"~\^\(\?<docup_path_only>\[\^\?\]\*\)"/', $config);

        foreach (['$request ', '$request"', '$request_uri', '$args', '$query_string', '$http_referer', '$is_args'] as $leak) {
            $this->assertStringNotContainsString($leak, $logged, 'the access log must not record '.$leak);
        }
    }

    /**
     * @param  array<array-key, mixed>  $catalogue
     * @return list<string>
     */
    private static function keys(array $catalogue, string $prefix = ''): array
    {
        $keys = [];

        foreach ($catalogue as $key => $value) {
            $keys = is_array($value)
                ? [...$keys, ...self::keys($value, $prefix.$key.'.')]
                : [...$keys, $prefix.$key];
        }

        sort($keys);

        return $keys;
    }
}
