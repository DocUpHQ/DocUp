<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\File;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.9.5: both edges strip a client's copy of the headers an edge asserts
 * (RM-95, S2-05; RM-46, B-23).
 *
 * Until RM-95 the default edge, Caddy, stripped none of them. nginx blanked
 * seven names. The application read none of them either, so this was a
 * missing layer rather than an open door. But it is the layer §8.9.4 relies
 * on against the GHSA-mp38-vprc-7hf5 class, and the next reader of an
 * `X-DocUp-*` header would have read a client's copy.
 *
 * What this pins:
 * - `X-Accel-*`, `X-Forwarded-Host` and `X-Client-Cert` go on both edges.
 *   Caddy strips the `X-Accel-*` family; nginx, which cannot match a family,
 *   blanks each of the five it acts on.
 * - Every `X-DocUp-*` name in the product goes on both edges, by name,
 *   except the four §8.9.5 names, which are written by someone outside DocUp
 *   on purpose and verified by the application.
 *
 * Measured on a running Caddy from the app image, 2026-12-13. The old
 * Caddyfile passed `X-Accel-Redirect`, `X-DocUp-Project`, `X-Forwarded-Host`
 * and `X-Client-Cert` to PHP; this one passes only the four exempt names.
 */
final class InboundHeaderStripTest extends TestCase
{
    /**
     * The `X-DocUp-*` names allowed to reach PHP, and why. Lower case.
     *
     * @var array<string, string>
     */
    private const array EXEMPT = [
        'x-docup-signature' => 'the generic webhook\'s HMAC, written by the sender (§8.19.3)',
        'x-docup-delivery' => 'the generic webhook\'s delivery id, written by the sender (§8.19.3)',
        'x-docup-event' => 'the generic webhook\'s event, written by the sender (§8.19.3)',
        'x-docup-assertion' => 'config/docup.php\'s suggested name for a terminator\'s shared secret (§8.12.17)',
    ];

    /** The X-Accel-* headers nginx acts on, all of which a client could send. */
    private const array ACCEL = ['redirect', 'buffering', 'charset', 'expires', 'limit-rate'];

    public function test_caddy_strips_on_both_listeners_before_anything_handles_the_request(): void
    {
        // §9.4's `header-008`: the default edge, not only nginx.
        $this->assertSame('stripped-before-php', AbuseCorpus::expect('header-008'));

        $caddy = $this->file('deploy/Caddyfile');
        $snippet = $this->caddySnippet($caddy);

        foreach (['X-Accel-*', 'X-Forwarded-Host', 'X-Client-Cert'] as $name) {
            $this->assertMatchesRegularExpression('/^\s*request_header -'.preg_quote($name, '/').'$/m', $snippet, $name);
        }

        foreach ([':443 {', ':80 {'] as $listener) {
            $start = strpos($caddy, "\n".$listener."\n");
            $this->assertNotFalse($start, "no {$listener} listener");

            $import = strpos($caddy, 'import strip_inbound_trust_headers', $start);
            $this->assertNotFalse($import, "{$listener} does not import the strip");

            // Before the listener's first handler, so no handler sees a
            // client's copy. A later listener's import would not count.
            foreach (['intercept {', 'php_server', 'redir '] as $handler) {
                $at = strpos($caddy, $handler, $start);

                if ($at !== false) {
                    $this->assertLessThan($at, $import, "{$listener} handles `{$handler}` before it strips");
                }
            }
        }

        $this->assertSame(2, substr_count($caddy, 'import strip_inbound_trust_headers'));
    }

    public function test_nginx_blanks_the_accel_family_and_the_named_headers(): void
    {
        $blanked = $this->nginxBlanked();

        foreach (self::ACCEL as $suffix) {
            $this->assertContains('x-accel-'.$suffix, $blanked);
        }

        $this->assertContains('x-forwarded-host', $blanked);
        $this->assertContains('x-client-cert', $blanked);
    }

    /**
     * 🛑 The ratchet: a new `X-DocUp-*` name anywhere in the product fails
     * here until both edges strip it or it is exempted with its reason.
     */
    public function test_every_docup_header_is_stripped_by_both_edges_or_exempted(): void
    {
        $caddy = array_map(strtolower(...), $this->caddyStripped());
        $nginx = $this->nginxBlanked();
        $missing = [];

        foreach ($this->namesInTheProduct() as $name) {
            if (isset(self::EXEMPT[$name])) {
                continue;
            }

            if (! in_array($name, $caddy, true)) {
                $missing[] = "{$name}: not stripped by deploy/Caddyfile";
            }

            if (! in_array($name, $nginx, true)) {
                $missing[] = "{$name}: not blanked by deploy/nginx.conf";
            }
        }

        $this->assertSame([], $missing, implode("\n", $missing));
        $this->assertContains('x-docup-resolver', $this->namesInTheProduct(), 'the scan found nothing; it is broken');
    }

    /** An exempt name that an edge strips is a shipped feature broken. */
    public function test_no_exempt_name_is_stripped(): void
    {
        $stripped = array_merge(array_map(strtolower(...), $this->caddyStripped()), $this->nginxBlanked());

        foreach (array_keys(self::EXEMPT) as $name) {
            $this->assertNotContains($name, $stripped, $name.' is exempt: '.self::EXEMPT[$name]);
        }

        $this->assertNotContains('x-docup-*', $stripped, 'the family strip waits on the §8.9.5 amendment');
    }

    private function file(string $path): string
    {
        return (string) file_get_contents(base_path($path));
    }

    private function caddySnippet(string $caddy): string
    {
        if (preg_match('/^\(strip_inbound_trust_headers\) \{\n(.*?)\n\}$/ms', $caddy, $match) !== 1) {
            $this->fail('deploy/Caddyfile has no strip_inbound_trust_headers snippet');
        }

        return $match[1];
    }

    /** @return list<string> */
    private function caddyStripped(): array
    {
        preg_match_all('/^\s*request_header -(\S+)$/m', $this->caddySnippet($this->file('deploy/Caddyfile')), $names);

        return $names[1];
    }

    /**
     * 🛑 Every location that hands a request to PHP blanks the same headers.
     * The upload routes have a PHP handler of their own, for their body limit
     * (RM-778, B44-8), and a name added to one handler and not the other
     * would reach the application through the uploads.
     */
    public function test_every_php_handler_in_nginx_blanks_the_same_headers(): void
    {
        $conf = $this->file('deploy/nginx.conf');
        preg_match_all('/^\s*location [^{]+\{(?:[^{}]|\{[^{}]*\})*?fastcgi_pass[^}]*\}/ms', $conf, $blocks);

        $this->assertCount(2, $blocks[0], 'the PHP handler and the upload routes\' handler');

        $sets = array_map(static function (string $block): array {
            preg_match_all('/^\s*fastcgi_param HTTP_([A-Z0-9_]+)\s+"";$/m', $block, $params);
            sort($params[1]);

            return $params[1];
        }, $blocks[0]);

        $this->assertNotSame([], $sets[0]);
        $this->assertSame($sets[0], $sets[1]);
    }

    /** @return list<string> lower-case header names */
    private function nginxBlanked(): array
    {
        preg_match_all('/^\s*fastcgi_param HTTP_([A-Z0-9_]+)\s+"";$/m', $this->file('deploy/nginx.conf'), $params);

        return array_map(
            static fn (string $param): string => str_replace('_', '-', strtolower($param)),
            $params[1],
        );
    }

    /**
     * Every `X-DocUp-*` name the product's code and configuration mention.
     *
     * @return list<string>
     */
    private function namesInTheProduct(): array
    {
        $names = [];

        foreach (['app', 'bootstrap', 'config', 'routes', 'resources'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                preg_match_all('/x-docup-[a-z0-9-]*[a-z0-9]/i', $file->getContents(), $found);

                foreach ($found[0] as $name) {
                    $names[strtolower($name)] = true;
                }
            }
        }

        $names = array_keys($names);
        sort($names);

        return $names;
    }
}
