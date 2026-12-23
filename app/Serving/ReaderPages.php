<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

/**
 * The pages DocUp itself shows a reader on a documentation host: not found,
 * sign in, forbidden and unavailable (RM-25 O-04, RM-20 D1-06).
 *
 * 🛑 **In the documentation's language** (§9.5.3), chosen by
 * {@see self::locale()} from the language segment of the URL the reader
 * asked for. Never `Accept-Language`, which §8.6.13 keeps out of
 * documentation responses because varying on it would destroy edge
 * cacheability, and never the dashboard's locale, which is the operator's.
 *
 * 🛑 **Static, tiny and self-contained**, for {@see NotFoundChain::builtIn()}'s
 * reasons: no stylesheet, script, font or image, so a flood of these costs one
 * cheap response each and the page cannot itself depend on a path.
 *
 * 🛑 **Nothing of the project in any of them.** The not-found page answers
 * concealed refusals too, so it must be byte-identical whether or not the
 * project exists (S2-08); and the sign-in page is not a credential page
 * (§8.14.12) — it only links to one on the dashboard host.
 */
final class ReaderPages
{
    /** The language a page falls back to when the documentation's has no catalogue. */
    public const string FALLBACK = 'en';

    /** @var array<string, bool> which catalogues exist, per process */
    private static array $shipped = [];

    /**
     * The catalogue to use for a documentation language, or the fallback.
     *
     * `pt-br` uses `pt-br` if it ships, else `pt`, else English. The tag is
     * matched against directories under `lang/`, so adding a translation is
     * adding a file and nothing else.
     */
    public static function locale(?string $language): string
    {
        if ($language === null || $language === '') {
            return self::FALLBACK;
        }

        $language = strtolower(str_replace('_', '-', $language));

        if (preg_match('/^[a-z]{2,3}(-[a-z0-9]{1,8})*$/', $language) !== 1) {
            return self::FALLBACK;
        }

        foreach ([$language, explode('-', $language)[0]] as $candidate) {
            if (self::ships($candidate)) {
                return $candidate;
            }
        }

        return self::FALLBACK;
    }

    /**
     * The language a raw request path names, from the path alone.
     *
     * 🛑 **Request-only, never resolution.** A concealed 404 must not differ
     * between a private project and an unknown slug, so its language cannot
     * come from what the resolver found; the first path segment is what the
     * reader typed either way.
     */
    public static function languageOfPath(string $rawPath): ?string
    {
        $first = explode('/', ltrim($rawPath, '/'), 2)[0];

        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{1,8})*$/i', $first) === 1 ? $first : null;
    }

    /**
     * §8.11.5's last link: DocUp's own 404, in the documentation's language.
     *
     * 🛑 With a way to sign in (RM-402). A private project answers a reader
     * who is not signed in exactly as an address that does not exist, so a
     * reader who has access and followed a link saw "not found" and nothing
     * else. Every 404 page therefore links to `/_/auth/start`, unknown hosts'
     * included, and the link is the same on every one: no path in it, so the
     * page stays the same bytes for a private project and for nothing at all,
     * and for one missing path and another. `/_/auth/start` reads where the
     * reader was from the same-origin `Referer` the click sends, and it is the
     * exception §8.12.23 already accepts, because sign-in runs before anybody
     * is known. On an unknown host it answers 404, as it always has.
     *
     * @param  array{heading: string, body: string}|null  $custom  §8.14.7's
     *                                                             tenant 404 content, plain text, used only where
     *                                                             the project's existence is public (D1-05)
     */
    public static function notFound(?string $language, ?array $custom = null): string
    {
        $locale = self::locale($language);
        $signIn = '<p class="s">'.self::e(self::string($locale, 'not_found.sign_in_prompt'))
            .' <a href="/_/auth/start" rel="nofollow">'.self::e(self::string($locale, 'sign_in.action')).'</a></p>';

        if ($custom === null || $custom['heading'] === '') {
            return self::page($locale, 'not_found', $signIn);
        }

        return self::page($locale, 'not_found', $signIn, heading: $custom['heading'], body: $custom['body']);
    }

    /**
     * §8.12.23's 401 for an interactive reader: a link to sign in, and no
     * form. The credential page is on the dashboard host (§8.14.12).
     *
     * @param  string  $returnPath  the path the reader asked for, on this origin
     */
    public static function signIn(?string $language, string $returnPath): string
    {
        $locale = self::locale($language);
        $action = self::e(self::string($locale, 'sign_in.action'));

        return self::page(
            $locale,
            'sign_in',
            '<p class="a"><a href="'.self::signInHref($returnPath).'" rel="nofollow">'.$action.'</a></p>',
        );
    }

    /**
     * The password page of a share link that has one (RM-505): one field,
     * posted to itself, and the reader's own return path carried in a hidden
     * field.
     *
     * @param  bool  $failed  whether the last password was wrong
     */
    public static function sharePassword(?string $language, string $returnPath, bool $failed): string
    {
        $locale = self::locale($language);
        $error = $failed ? '<p class="s" role="alert">'.self::e(self::string($locale, 'share_password.failed')).'</p>' : '';

        return self::page(
            $locale,
            'share_password',
            $error.'<form class="a" method="post" action="/_/auth/share">'
            .'<input type="hidden" name="return" value="'.self::e($returnPath).'">'
            .'<p><label for="p">'.self::e(self::string($locale, 'share_password.label')).'</label><br>'
            .'<input id="p" name="password" type="password" autocomplete="current-password" required autofocus></p>'
            .'<p class="s"><button type="submit">'.self::e(self::string($locale, 'share_password.action')).'</button></p>'
            .'</form>',
        );
    }

    /**
     * The page after a share link's password was right (RM-505): a link on to
     * the reader's page. A page and not a redirect, because a redirect to a
     * path the reader posted is a flow Psalm's taint analysis cannot clear,
     * however the path was checked.
     */
    public static function sharePasswordAccepted(?string $language, string $returnPath): string
    {
        $locale = self::locale($language);

        return self::page(
            $locale,
            'share_password_accepted',
            // A literal `/` first, so the reader's part can only ever be the path (and Psalm can see so).
            '<p class="a"><a href="/'.self::e(ltrim($returnPath, '/')).'">'.self::e(self::string($locale, 'share_password_accepted.action')).'</a></p>',
        );
    }

    /** §8.12.23's 403, for an authenticated principal on a `deny_status='403'` project. */
    public static function forbidden(?string $language): string
    {
        return self::page(self::locale($language), 'forbidden');
    }

    /**
     * §8.12.19's 503 while a binding's provider is down.
     *
     * @param  string  $provider  the binding's installation-visible name
     */
    public static function unavailable(?string $language, string $provider): string
    {
        $locale = self::locale($language);
        $link = '<p class="s"><a href="'.self::e(self::dashboardUrl()).'">'.self::e(self::string($locale, 'unavailable.administrators')).'</a></p>';

        return self::page($locale, 'unavailable', $link, ['provider' => $provider]);
    }

    /**
     * Where an administrator sees a binding's state: the dashboard, whose
     * project Access page shows it. The outage pages linked to `/providers`,
     * which does not exist, at the moment the link was needed (RM-787, B04-12).
     */
    public static function dashboardUrl(): string
    {
        $host = config('docup.origins.app');

        return 'https://'.(is_string($host) ? $host : '').'/dashboard';
    }

    /**
     * §8.12.24's machine-readable problem document (RFC 9457) for a
     * non-interactive client.
     *
     * 🛑 English, deliberately: a problem document is read by a program,
     * and `type` plus `status` are what it acts on.
     *
     * @param  string  $returnPath  the path the client asked for, on this origin
     */
    public static function problem(int $status, string $returnPath): string
    {
        $document = [
            'type' => 'about:blank',
            'title' => match ($status) {
                401 => 'Unauthorized',
                403 => 'Forbidden',
                503 => 'Service Unavailable',
                default => 'Not Found',
            },
            'status' => $status,
        ];

        if ($status === 401) {
            $document['detail'] = 'This page needs a credential: sign in through sign_in, or present a reader token as Authorization: Bearer.';
            $document['sign_in'] = '/_/auth/start?'.http_build_query(['return' => $returnPath], '', '&', PHP_QUERY_RFC3986);
        }

        return (string) json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Whether a client is interactive under §8.12.24: it sent
     * `Sec-Fetch-Mode` and it accepts HTML.
     *
     * 🛑 This chooses a **representation** and nothing else. The status and
     * `WWW-Authenticate` were decided before this is asked (§8.12.23), and
     * `DogfoodServedTest` fails if either ever varies by header.
     */
    public static function interactive(?string $secFetchMode, ?string $accept): bool
    {
        if ($secFetchMode === null || $secFetchMode === '') {
            return false;
        }

        return $accept !== null && (str_contains($accept, 'text/html') || str_contains($accept, 'application/xhtml+xml'));
    }

    /** @param  array<string, string>  $replace */
    private static function page(
        string $locale,
        string $key,
        string $extra = '',
        array $replace = [],
        ?string $heading = null,
        ?string $body = null,
    ): string {
        $title = self::e(self::string($locale, $key.'.title'));
        // A tenant's heading and body are text, escaped like DocUp's own (§8.14.3).
        $heading = self::e($heading ?? self::string($locale, $key.'.heading'));
        $body = self::e($body ?? self::string($locale, $key.'.body', $replace));
        $lang = self::e($locale);

        return <<<HTML
            <!doctype html>
            <html lang="{$lang}"><head><meta charset="utf-8">
            <meta name="viewport" content="width=device-width,initial-scale=1">
            <meta name="robots" content="noindex">
            <title>{$title}</title>
            <style>
            :root{color-scheme:light dark}
            body{font:16px/1.6 system-ui,sans-serif;margin:0;display:grid;place-items:center;min-height:100vh}
            main{max-width:34rem;padding:2rem;text-align:center}
            h1{font-size:1.4rem;margin:0 0 .5rem}
            p{margin:0;opacity:.75}
            .a{margin-top:1.25rem;opacity:1}
            .a a{display:inline-block;padding:.5rem 1.25rem;border-radius:.375rem;background:#111827;color:#fff;text-decoration:none}
            .s{margin-top:1.25rem}
            </style></head>
            <body><main>
            <h1>{$heading}</h1>
            <p>{$body}</p>{$extra}
            </main></body></html>
            HTML;
    }

    /**
     * `/_/auth/start` for a path on this origin, escaped for an attribute.
     *
     * The path is the reader's own input, so it is encoded as a query value
     * and then escaped as HTML: it can neither leave the query nor the
     * attribute. `/_/auth/start` normalises it again before it is stored.
     */
    private static function signInHref(string $returnPath): string
    {
        return self::e('/_/auth/start?'.http_build_query(['return' => $returnPath], '', '&', PHP_QUERY_RFC3986));
    }

    /** @param  array<string, string>  $replace */
    private static function string(string $locale, string $key, array $replace = []): string
    {
        $value = trans('reader.'.$key, $replace, $locale);

        return is_string($value) ? $value : '';
    }

    private static function ships(string $locale): bool
    {
        return self::$shipped[$locale] ??= is_file(lang_path($locale.'/reader.php'));
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
