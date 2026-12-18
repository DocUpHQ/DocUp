<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use App\Serving\CanonicalPath;
use App\Serving\RejectionReason;
use Tests\TestCase;

/**
 * 🛑 §8.9.6: the Caddy edge refuses an escaped `.` or `/` itself, naming
 * DocUp's own rule, before FrankenPHP's unnamed guard can (RM-290).
 *
 * FrankenPHP 1.14.2 answers such a path 400 before PHP runs and says nothing
 * about why, so deploy/verify-edge.sh could no longer tell the refusal from a
 * later one. The Caddyfile's `refuse_encoded_separators` answers first. CI's
 * edge job proves it on the wire; this keeps the configuration in place and
 * holds it to the application's own rules, so the edge never refuses a path
 * the application would serve, and never names a rule the application lacks.
 */
final class EncodedSeparatorEdgeTest extends TestCase
{
    private const string CADDYFILE = __DIR__.'/../../../deploy/Caddyfile';

    /** Both listeners import the refusal, ahead of php_server. */
    public function test_both_listeners_refuse_before_php(): void
    {
        $caddyfile = (string) file_get_contents(self::CADDYFILE);

        foreach ([':443 {', ':80 {'] as $listener) {
            $start = strpos($caddyfile, "\n{$listener}\n");
            $this->assertNotFalse($start, "no {$listener} block");
            $end = (int) strpos($caddyfile, "\n}\n", $start);
            // Up to and including the newline before the closing brace.
            $block = substr($caddyfile, $start, $end - $start + 1);

            $import = strpos($block, "\timport refuse_encoded_separators\n");
            $php = strpos($block, "\tphp_server\n");

            $this->assertNotFalse($import, "{$listener} does not refuse escaped separators");
            $this->assertNotFalse($php, "{$listener} has no php_server");
            $this->assertLessThan($php, $import, "{$listener} imports the refusal after php_server");
        }
    }

    /**
     * Every path the edge refuses, the application refuses too, under the
     * rule the edge names. Read from the snippet's own patterns, so a
     * pattern that widened would be tried here.
     */
    public function test_the_edge_refuses_only_what_the_application_does_and_names_its_rule(): void
    {
        $rules = $this->rules();

        $this->assertSame([RejectionReason::PathNonCanonicalEscape->value, RejectionReason::PathIllegalByte->value], array_values($rules));

        $refused = [
            '/en/latest/%2e%2e/%2e%2e/etc/passwd' => RejectionReason::PathNonCanonicalEscape,
            '/en/latest/%2E%2E/etc/passwd' => RejectionReason::PathNonCanonicalEscape,
            '/en/latest/..%2f..%2fetc/passwd' => RejectionReason::PathNonCanonicalEscape,
            '/en/latest/..%2F..%2Fetc/passwd' => RejectionReason::PathIllegalByte,
            '/en/latest/file%2ehtml' => RejectionReason::PathNonCanonicalEscape,
        ];

        foreach ($refused as $uri => $reason) {
            $named = $this->edge($rules, $uri);
            $this->assertSame($reason->value, $named, "the edge names the wrong rule, or none, for {$uri}");
            $this->assertSame($reason, CanonicalPath::reject($uri), "the application refuses {$uri} differently, or serves it");
        }

        foreach (['/en/latest/', '/en/latest/caf%C3%A9.html', '/en/latest/%252e%252e/x', '/en/latest/?q=%2e%2f%2F', '/en/latest/a%20b.html'] as $uri) {
            $this->assertNull($this->edge($rules, $uri), "the edge refuses {$uri}");
        }
    }

    /**
     * The snippet's patterns and the rule each names, in order.
     *
     * @return array<string, string> pattern => rule
     */
    private function rules(): array
    {
        $caddyfile = (string) file_get_contents(self::CADDYFILE);
        $start = (int) strpos($caddyfile, "(refuse_encoded_separators) {\n");
        $snippet = substr($caddyfile, $start, (int) strpos($caddyfile, "\n}\n", $start) - $start);

        preg_match_all('/^\t@(\w+) expression `\{http\.request\.orig_uri\}\.matches\("([^"]+)"\)`$/m', $snippet, $matchers, PREG_SET_ORDER);
        preg_match_all('/^\thandle @(\w+) \{\n\t\theader X-DocUp-Resolver ([a-z_.]+)\n\t\trespond 400\n\t\}$/m', $snippet, $handlers, PREG_SET_ORDER);

        $this->assertCount(2, $matchers, 'the snippet does not hold the two matchers this test reads');
        $this->assertSame(array_column($matchers, 1), array_column($handlers, 1), 'a matcher and its handler disagree');

        $rules = [];

        foreach ($matchers as $index => $matcher) {
            $rules[$matcher[2]] = $handlers[$index][2];
        }

        return $rules;
    }

    /**
     * What the edge answers for a raw request URI: the rule it names, or null when it passes the request on.
     *
     * @param  array<string, string>  $rules
     */
    private function edge(array $rules, string $uri): ?string
    {
        foreach ($rules as $pattern => $rule) {
            // Caddy's CEL `matches` is RE2, whose syntax these patterns share with PCRE.
            if (preg_match('#'.$pattern.'#', $uri) === 1) {
                return $rule;
            }
        }

        return null;
    }
}
