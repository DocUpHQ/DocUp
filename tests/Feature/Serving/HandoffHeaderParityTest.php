<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Serving\ArtifactHandoff;
use App\Serving\CachePolicy;
use App\Serving\CaddyInterceptHandoff;
use App\Serving\NginxAccelHandoff;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §18.18's permanent integration test, in the form this repository can run.
 *
 * §18.18's pre-decided mitigation: "Each header is re-emitted explicitly inside
 * the handoff block, guarded by a **permanent** integration test — because the
 * failure mode here is silent security degradation, not a visible error."
 *
 * §8.9.8 adds where it must run: "A permanent integration test MUST assert, **on
 * every driver in the CI matrix**, that each header is present and not
 * duplicated — allowing multiple `Vary` headers with **distinct** values."
 *
 * **What this file can and cannot prove.** It proves two things statically, and
 * both are the things that actually drift: that each driver sets every preserved
 * header exactly once, and that `deploy/nginx.conf`'s re-emission list matches
 * {@see ArtifactHandoff::PRESERVED_HEADERS} exactly. What it cannot prove is
 * that a running nginx then emits them — that needs the nginx CI matrix leg
 * against a real server, which is recorded as owed.
 *
 * The static half is not a consolation prize. The failure §18.18 fears is
 * somebody adding a security header to the serving path and it reaching readers
 * on Caddy and not on nginx, with nothing failing. That is a list-drift bug, and
 * list drift is exactly what a static assertion catches.
 */
final class HandoffHeaderParityTest extends TestCase
{
    /** @return \Generator<string, array{0: ArtifactHandoff}> */
    public static function drivers(): \Generator
    {
        yield 'caddy-intercept' => [new CaddyInterceptHandoff];
        yield 'nginx-accel' => [new NginxAccelHandoff];
    }

    /**
     * Every preserved header, present exactly once, on every driver.
     */
    #[DataProvider('drivers')]
    public function test_each_driver_sets_every_preserved_header_exactly_once(ArtifactHandoff $handoff): void
    {
        $response = $handoff->respond('builds/abc/html/index.html', $this->privateHeaders());

        foreach (ArtifactHandoff::PRESERVED_HEADERS as $name) {
            if ($name === 'Cache-Tag') {
                // A private response never carries one (§9.3.2). Asserted as
                // absent below rather than skipped silently here.
                continue;
            }

            $values = $response->headers->all(strtolower($name));

            $this->assertCount(
                1,
                $values,
                "[{$handoff->driver()}] must set [{$name}] exactly once, found ".count($values),
            );
        }
    }

    /**
     * 🛑 §9.3.2: a private response carries `private, no-store` on **both**
     * axes, `Vary: Cookie`, and **never** a cache tag.
     */
    #[DataProvider('drivers')]
    public function test_a_private_response_is_private_on_both_axes(ArtifactHandoff $handoff): void
    {
        // §9.4's `header-005`: ADR 0001 - the edge drops the application's
        // headers unless they are re-emitted, so this is the guard that the
        // private directives and Vary: Cookie survive the internal redirect.
        $this->assertStringContainsString('Vary: Cookie', AbuseCorpus::expect('header-005'));

        $response = $handoff->respond('builds/abc/html/index.html', $this->privateHeaders());

        /*
         * Asserted as a set of directives, not as a string. Symfony's
         * ResponseHeaderBag canonicalises `Cache-Control` and emits its
         * directives in alphabetical order — `no-store, private` — which is
         * semantically identical and not ours to dictate. Asserting the exact
         * string would be asserting the framework's internals, and it would
         * break on a Symfony release for no reason that matters.
         *
         * 🛑 What DOES matter is that both directives are present on both axes.
         * `no-store` without `private`, or either on only one axis, is §9.3.2's
         * failure.
         */
        foreach (['Cache-Control', 'CDN-Cache-Control'] as $axis) {
            $value = (string) $response->headers->get($axis);

            $this->assertStringContainsString('private', $value, "[{$axis}] must be private");
            $this->assertStringContainsString('no-store', $value, "[{$axis}] must be no-store");
            $this->assertStringNotContainsString('public', $value, "[{$axis}] must not be public");
        }

        $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));

        // Never a tag. A tag is a purge handle, and a private response carrying
        // one has told the CDN it is cacheable content worth tracking.
        $this->assertFalse($response->headers->has('Cache-Tag'), 'a private response must carry no cache tag');
    }

    #[DataProvider('drivers')]
    public function test_the_handoff_points_into_the_internal_prefix(ArtifactHandoff $handoff): void
    {
        // A file with no sidecar: an encoded one has a location of its own on nginx.
        $response = $handoff->respond('builds/abc/html/index.html', array_diff_key($this->privateHeaders(), ['Content-Encoding' => true]));

        $this->assertSame(
            '/_internal/builds/abc/html/index.html',
            $response->headers->get('X-Accel-Redirect'),
        );
    }

    /**
     * 🛑 The application has not read the bytes, so it must not claim their
     * length.
     *
     * A stale or guessed `Content-Length` either truncates the response or hangs
     * the connection — and §8.9.8's whole point is that PHP never saw the file.
     */
    #[DataProvider('drivers')]
    public function test_no_driver_claims_a_content_length(ArtifactHandoff $handoff): void
    {
        $response = $handoff->respond('builds/abc/html/index.html', $this->privateHeaders());

        $this->assertFalse($response->headers->has('Content-Length'));
        $this->assertSame('', $response->getContent() === false ? '' : $response->getContent());
    }

    /**
     * 🛑 The re-emission list in `deploy/nginx.conf` matches
     * {@see ArtifactHandoff::NGINX_REEMITTED_HEADERS}, exactly and in both
     * directions.
     *
     * This is the drift SPEC 18.18 is about. A header added to the constant and
     * not to the config reaches readers on Caddy and not on nginx; one added to
     * the config and not to the constant is dead configuration that reads as
     * protection. Both directions are asserted, because checking only one is how
     * a list rots from the other end.
     */
    public function test_the_nginx_config_re_emits_exactly_the_measured_headers(): void
    {
        $reEmitted = $this->reEmittedHeaders();
        sort($reEmitted, SORT_STRING);

        $expected = ArtifactHandoff::NGINX_REEMITTED_HEADERS;
        sort($expected, SORT_STRING);

        $this->assertSame(
            $expected,
            $reEmitted,
            "deploy/nginx.conf's re-emission list has drifted from "
            .'ArtifactHandoff::NGINX_REEMITTED_HEADERS. A header in one and not the other is '
            .'SPEC 18.18 happening: present on Caddy, absent on nginx, with nothing failing.',
        );
    }

    /**
     * 🛑 Every preserved header is CLASSIFIED for nginx: re-emitted, or left to
     * nginx, and never both and never neither.
     *
     * This is the assertion that keeps the measurement honest over time. The
     * re-emission list is a measured subset, so the natural failure mode is no
     * longer a short config — it is a header added to PRESERVED_HEADERS that
     * nobody decided about, which then silently defaults to "not re-emitted"
     * and goes missing on one driver only. Partitioning the set makes that a
     * build failure instead of a reader-visible difference between two drivers
     * SPEC 11.3 calls equal.
     *
     * An overlap is asserted too: a header in both lists would be re-emitted on
     * top of one nginx already sent, which is the duplicate SPEC 8.9.8 forbids.
     */
    public function test_every_preserved_header_is_classified_for_nginx(): void
    {
        $reEmitted = ArtifactHandoff::NGINX_REEMITTED_HEADERS;
        $native = ArtifactHandoff::NGINX_NATIVE_HEADERS;

        $this->assertSame(
            [],
            array_values(array_intersect($reEmitted, $native)),
            'a header cannot be both re-emitted and left to nginx: re-emitting one nginx '
            .'already sent is the duplicate SPEC 8.9.8 forbids.',
        );

        $classified = array_merge($reEmitted, $native);
        sort($classified, SORT_STRING);

        $preserved = ArtifactHandoff::PRESERVED_HEADERS;
        sort($preserved, SORT_STRING);

        $this->assertSame(
            $preserved,
            $classified,
            'every header in PRESERVED_HEADERS must be classified for nginx-accel, as '
            .'re-emitted or as left to nginx. Unclassified means nobody decided, and the '
            .'default is silence on one driver only.',
        );
    }

    /**
     * 🛑 The headers nginx is trusted to keep are not merely absent from the
     * config — the config must not set them at all.
     *
     * Asserted separately from the list comparison because the two fail for
     * different reasons: the comparison above catches a missing re-emission,
     * this catches a re-emission that was measured as harmful being added back
     * by someone reading SPEC 18.18 literally and reasonably.
     */
    public function test_the_nginx_config_does_not_re_emit_what_nginx_keeps(): void
    {
        $reEmitted = $this->reEmittedHeaders();

        foreach (ArtifactHandoff::NGINX_NATIVE_HEADERS as $header) {
            $this->assertNotContains(
                $header,
                $reEmitted,
                "deploy/nginx.conf re-emits {$header}, which nginx already supplies. "
                .'add_header APPENDS, so this sends two of them and SPEC 8.9.8 requires one.',
            );
        }
    }

    /**
     * 🛑 `gzip_vary` is off inside the internal location.
     *
     * nginx's gzip filter sets its own `Vary: Accept-Encoding`, which does two
     * things wrong at once: it is a second Vary overlapping the re-emitted one
     * (SPEC 8.9.8 allows multiple Vary only with DISTINCT values), and without
     * the re-emission it REPLACES the application's `Vary: Cookie,
     * Accept-Encoding`, dropping the Cookie axis SPEC 9.3.2 requires on a
     * private response. Both were measured.
     */
    public function test_the_internal_location_disables_gzip_vary(): void
    {
        $this->assertMatchesRegularExpression(
            '/^\s*gzip_vary\s+off\s*;/m',
            $this->internalLocation(),
            'the internal location must set gzip_vary off: nginx would otherwise add a '
            .'second, overlapping Vary, and replace the application\'s when it is not '
            .'re-emitted.',
        );
    }

    /**
     * The `add_header` directives inside the internal handoff location.
     *
     * Only that block counts: a header set elsewhere in the file is not a
     * re-emission and must not be credited as one. §8.10.22's per-domain
     * block is left out too: those headers are an operator's, not the serving
     * path's, and `HeaderAllowlistTest` holds that block to its own list.
     *
     * @return list<string>
     */
    private function reEmittedHeaders(): array
    {
        preg_match_all(
            '/^\s*add_header\s+(\S+)\s+\$upstream_http_\S+\s+always;/m',
            (string) preg_replace('/# BEGIN SPEC 8\.10\.22.*?# END SPEC 8\.10\.22/s', '', $this->internalLocation()),
            $matches,
        );

        return $matches[1];
    }

    /**
     * The text of the `location ^~ /_internal/` block, or of another handoff
     * location's.
     */
    private function internalLocation(string $prefix = '/_internal/'): string
    {
        $config = (string) file_get_contents(base_path('deploy/nginx.conf'));

        // `^~`, so no regex location (the dotfile rule, the upload routes) can
        // take a handoff path from it (RM-779, B44-7).
        $start = strpos($config, 'location ^~ '.$prefix.' {');
        $this->assertNotFalse($start, "deploy/nginx.conf must declare the handoff location {$prefix} with ^~");

        $block = substr($config, $start);
        $end = strpos($block, "\n    }\n");

        return $end === false ? $block : substr($block, 0, $end);
    }

    /**
     * 🛑 A precompressed sidecar is handed to its own location, with gzip
     * off: in the shared one nginx compressed it again and sent two
     * Content-Encoding headers (RM-779, B44-5). The two blocks are the same
     * otherwise, so a header added to one is added to both.
     */
    public function test_an_encoded_sidecar_has_its_own_location_with_gzip_off(): void
    {
        $plain = $this->internalLocation('/_internal/');
        $encoded = $this->internalLocation('/_encoded/');

        $this->assertMatchesRegularExpression('/^\s*gzip\s+off\s*;/m', $encoded);
        $this->assertDoesNotMatchRegularExpression('/^\s*gzip\s+off\s*;/m', $plain, 'on-the-fly compression stays on for a file with no sidecar (SPEC 8.9.13)');
        $this->assertMatchesRegularExpression('/^\s*internal\s*;/m', $encoded);

        $body = static fn (string $block): string => (string) preg_replace(['/^.*\{\n/', '/^\s*gzip\s+off\s*;\n/m'], '', $block, 1);
        $this->assertSame($body($plain), $body($encoded));

        $response = (new NginxAccelHandoff)->respond('builds/abc/html/sitemap.xml.gz', ['Content-Encoding' => 'gzip'] + $this->privateHeaders());
        $this->assertSame('/_encoded/builds/abc/html/sitemap.xml.gz', $response->headers->get('X-Accel-Redirect'));
    }

    /**
     * 🛑 Every re-emitted header carries `always`.
     *
     * Without it nginx omits the header on a 304 and on an error — and a 304
     * for a private document with no `private, no-store` is the same leak as a
     * 200 with none. §8.9.9 makes 304 the common case for a repeat reader, so
     * this is the path most responses take.
     */
    public function test_every_re_emitted_header_is_unconditional(): void
    {
        $config = (string) file_get_contents(base_path('deploy/nginx.conf'));

        preg_match_all('/^\s*add_header\s+(\S+)\s+(\S+)\s*(.*);/m', $config, $matches, PREG_SET_ORDER);

        $conditional = [];

        foreach ($matches as $match) {
            if (! str_starts_with($match[2], '$upstream_http_')) {
                continue;
            }

            if (trim($match[3]) !== 'always') {
                $conditional[] = $match[1];
            }
        }

        $this->assertSame([], $conditional, 'these re-emitted headers are omitted on a 304: '
            .implode(', ', $conditional));
    }

    /**
     * 🛑 §8.9.8: the internal location must ignore `X-Accel-*` from the storage
     * upstream.
     *
     * "nginx honours `X-Accel-*` from **any** upstream" — and an artifact tree
     * is attacker-supplied content (§8.8.2). An artifact served with its own
     * `X-Accel-Redirect` could redirect the handoff a second time, to any path
     * nginx can reach.
     */
    public function test_the_internal_location_ignores_upstream_accel_headers(): void
    {
        // §9.4's `header-003`: nginx honours X-Accel-* from ANY upstream, so
        // the storage hop is where that has to be switched off.
        $this->assertSame('ignored', AbuseCorpus::expect('header-003'));

        $config = (string) file_get_contents(base_path('deploy/nginx.conf'));

        foreach (['X-Accel-Redirect', 'X-Accel-Buffering', 'X-Accel-Charset', 'X-Accel-Expires'] as $header) {
            $this->assertMatchesRegularExpression(
                '/proxy_hide_header\s+'.preg_quote($header, '/').'\s*;/',
                $config,
                "deploy/nginx.conf must hide [{$header}] from the storage upstream (§8.9.8)",
            );
        }
    }

    /**
     * 🛑 §8.9.8: the handoff location is externally unreachable, and under
     * `nginx-accel` that rests on one directive (RM-102 L-12).
     *
     * Without `internal;` every artifact is served to anyone who can name a
     * build id and a path, with no access decision at all — and until Phase
     * 45 this file pinned the location's other directives and not this one,
     * so deleting it left CI green. `verify-edge.sh` probes the same thing
     * through the running edge.
     */
    public function test_the_nginx_handoff_location_is_internal(): void
    {
        $this->assertMatchesRegularExpression(
            '/^\s*internal\s*;/m',
            $this->internalLocation(),
            'the internal handoff location must be `internal;`: without it /_internal/ is a public file server',
        );
    }

    /**
     * 🛑 §8.9.8, abuse corpus `header-011` (RM-426): the not-found location
     * must be `internal`, and must never answer a **404** of its own from the
     * artifact tree.
     *
     * `internal` refuses an outside request by raising a 404 inside the
     * location nginx has already chosen, so an `error_page 404` there catches
     * the refusal. It once re-entered /_internal/ with it, and served any
     * stored artifact to anyone who could name a build. The location raises a
     * status an outside request cannot raise instead, and maps only that.
     *
     * `verify-edge.sh` asks a running edge for a private artifact and reads
     * the body. This is the half every pull request runs.
     */
    public function test_the_nginx_not_found_location_cannot_answer_its_own_refusal(): void
    {
        $this->assertSame('reject', AbuseCorpus::expect('header-011'));

        $config = (string) file_get_contents(base_path('deploy/nginx.conf'));

        $this->assertSame(
            1,
            preg_match('/^    location [^{\n]*\/_notfound[^\n]*\{\n(.*?)^    \}/ms', $config, $matches),
            'deploy/nginx.conf must declare exactly one not-found handoff location',
        );

        $directives = array_values(array_filter(
            array_map(trim(...), explode("\n", $matches[1] ?? '')),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));

        $this->assertSame(
            [
                'internal;',
                'error_page 418 =404 /_internal$docup_notfound_key;',
                'return 418;',
            ],
            $directives,
            '🛑 the not-found location must be internal and must map only the status it raises itself',
        );

        /*
         * An `error_page` set on the server is inherited by a location that
         * sets none, /_internal/ among them, so a 404 one there would open
         * the same hole from outside the block above.
         */
        $this->assertSame(
            1,
            preg_match_all('/^\s*error_page\s/m', $config),
            '🛑 deploy/nginx.conf must hold no error_page but the not-found location\'s own',
        );
    }

    /** 🛑 §9.3.8 and §8.9.8: nginx defaults `disable_symlinks` to off. */
    public function test_the_nginx_config_disables_symlink_resolution(): void
    {
        // Both handoff locations: the sidecar's is the same tree (RM-779, B44-5).
        foreach (['/_internal/', '/_encoded/'] as $prefix) {
            $this->assertMatchesRegularExpression(
                '/^\s*disable_symlinks\s+on\s*;/m',
                $this->internalLocation($prefix),
                "the handoff location {$prefix} must set disable_symlinks on",
            );
        }
    }

    /**
     * 🛑 §8.9.5: the edge strips inbound `X-Accel-*`, `X-DocUp-*`,
     * `X-Forwarded-Host` and `X-Client-Cert` unconditionally.
     *
     * Corpus cases `header-001` and `header-002`. `X-DocUp-Project` arriving
     * from a reader and acting as a selector is the GHSA-mp38-vprc-7hf5 class
     * §8.9.4 names; the resolver cannot read a header at all, and this is the
     * second line in front of it.
     */
    public function test_the_edge_strips_the_inbound_headers(): void
    {
        $this->assertSame('ignored', AbuseCorpus::expect('header-001'), 'RM-738: the corpus case this test proves');
        $this->assertSame('stripped', AbuseCorpus::expect('header-002'), 'RM-738: the corpus case this test proves');

        $config = (string) file_get_contents(base_path('deploy/nginx.conf'));

        foreach ([
            'HTTP_X_ACCEL_REDIRECT',
            'HTTP_X_DOCUP_PROJECT',
            'HTTP_X_DOCUP_VERSION',
            'HTTP_X_FORWARDED_HOST',
            'HTTP_X_CLIENT_CERT',
        ] as $param) {
            $this->assertMatchesRegularExpression(
                '/fastcgi_param\s+'.preg_quote($param, '/').'\s+""\s*;/',
                $config,
                "deploy/nginx.conf must blank [{$param}] toward the application (§8.9.5)",
            );
        }
    }

    /**
     * A public response carries §9.3.3's tags, and the tags are identifiers.
     *
     * 🛑 Never a slug. A tag reaches the CDN, which is a third party for most
     * installations — and a slug there both leaks project names and strands the
     * tag on a rename, so a purge after a rename would miss exactly the content
     * the rename made wrong.
     */
    #[DataProvider('drivers')]
    public function test_a_public_response_carries_identifier_scoped_cache_tags(ArtifactHandoff $handoff): void
    {
        $directives = CachePolicy::decide(
            projectIsPublic: true,
            versionIsPublic: true,
            rulePubliclyCacheable: true,
            cacheTags: CachePolicy::tagsFor('mount-1', 'project-1', 'version-1', 'build-1'),
        );

        $response = $handoff->respond('builds/abc/html/index.html', $directives->headers());

        $tag = (string) $response->headers->get('Cache-Tag');

        $this->assertStringContainsString('m-mount-1', $tag);
        $this->assertStringContainsString('p-project-1', $tag);
        $this->assertStringContainsString('v-version-1', $tag);
        $this->assertStringContainsString('b-build-1', $tag);
        $this->assertStringStartsWith('public,', (string) $response->headers->get('CDN-Cache-Control'));
    }

    /**
     * 🛑 `config('docup.edge.internal_prefix')` and
     * {@see ArtifactHandoff::INTERNAL_PREFIX} must agree.
     *
     * The prefix is a configuration value and a constant on the interface. The
     * constant exists because the two edge configurations — deploy/Caddyfile
     * and deploy/nginx.conf — hardcode it, and an operator changing the config
     * value alone would break every handoff with no error anywhere. Rather than
     * delete either, they are asserted equal: the constant is what the code
     * uses, and the config value is what an operator reads, so a drift between
     * them is a documentation lie about a security boundary.
     */
    public function test_the_configured_internal_prefix_matches_the_constant(): void
    {
        $this->assertSame(
            ArtifactHandoff::INTERNAL_PREFIX,
            config('docup.edge.internal_prefix'),
            'the configured internal prefix has drifted from the one the handoff uses',
        );
    }

    /**
     * And both edge configurations use that prefix.
     *
     * A handoff pointing at `/_internal/...` while the edge intercepts
     * something else 404s on every document, with nothing in any log saying
     * why — ADR 0001 records exactly that failure from the Caddy side.
     */
    public function test_both_edge_configurations_use_the_internal_prefix(): void
    {
        $prefix = ArtifactHandoff::INTERNAL_PREFIX;

        foreach (['deploy/Caddyfile', 'deploy/nginx.conf'] as $config) {
            $this->assertStringContainsString(
                $prefix,
                (string) file_get_contents(base_path($config)),
                "{$config} must intercept {$prefix}",
            );
        }
    }

    /**
     * 🛑 The configured artifact root is the path the edge actually serves.
     *
     * This test exists because the two disagreed. `deploy/Caddyfile` served
     * `/var/lib/docup/artifacts` while the store's default root was
     * `storage/app/artifacts`, and nothing set the environment variable that
     * reconciles them — so **every** documentation request would have been a
     * 404 from the edge while the application returned a correct 200 with a
     * correct `X-Accel-Redirect`.
     *
     * Nothing would have been logged as wrong, because nothing in the
     * application WAS wrong. That is the whole reason this is asserted rather
     * than documented: the failure has no symptom an application-level test
     * could see.
     */
    public function test_the_configured_artifact_root_is_what_the_edge_serves(): void
    {
        $root = config('artifacts.root');

        $this->assertIsString($root);
        $this->assertSame($root, config('filesystems.disks.artifacts.root'),
            'the store and the declared root must be the same path');

        foreach (['deploy/Caddyfile', 'deploy/nginx.conf'] as $config) {
            $this->assertStringContainsString(
                (string) $root,
                (string) file_get_contents(base_path($config)),
                "{$config} must serve the configured artifact root",
            );
        }
    }

    /**
     * 🛑 PHP must actually accept the upload §8.19.6 documents.
     *
     * The image shipped PHP's defaults — `upload_max_filesize=2M`,
     * `post_max_size=8M` — while §8.19.6 states the direct upload API's
     * defaults as "1 GB, 50,000 files, 100:1". So the API rejected anything over
     * 2 MB with a 413 the application never saw and could not explain.
     *
     * No test caught it, and the reason is worth recording: Laravel's
     * `UploadedFile(..., test: true)` bypasses PHP's upload machinery entirely,
     * so the ingestor's whole suite exercised it without ever sending a
     * real multipart body. Only a curl through the real edge found it.
     *
     * This asserts the ini against the configured cap, which is the part a test
     * in this process CAN see.
     */
    public function test_php_accepts_an_upload_as_large_as_the_configured_archive_cap(): void
    {
        $cap = (int) config('artifacts.caps.archive_bytes');

        $this->assertGreaterThan(0, $cap);

        $upload = self::bytes((string) ini_get('upload_max_filesize'));
        $post = self::bytes((string) ini_get('post_max_size'));

        $this->assertGreaterThanOrEqual(
            $cap,
            $upload,
            'upload_max_filesize is below the archive cap the upload API documents',
        );

        // post_max_size caps the whole body, so it must be at least the file.
        // When it is smaller, PHP discards the upload and hands the application
        // an empty $_FILES with no error — a silent 422 for a valid request.
        $this->assertGreaterThanOrEqual(
            $upload,
            $post,
            'post_max_size below upload_max_filesize silently discards the upload',
        );
    }

    /**
     * 🛑 And memory_limit must stay WELL BELOW it.
     *
     * This is the same argument ADR 0001 makes for the byte handoff, applied to
     * ingest: a limit far below the upload size is evidence that neither PHP's
     * upload handling nor the ingestor holds the whole archive. Verified in
     * practice — a 500 MB artifact published through the real edge with
     * `memory_limit=128M`.
     *
     * Asserted as an inequality rather than a fixed number, so raising the cap
     * for a large installation does not quietly turn this into a memory budget.
     */
    public function test_the_memory_limit_is_far_below_the_archive_cap(): void
    {
        $memory = self::bytes((string) ini_get('memory_limit'));

        if ($memory <= 0) {
            // -1 is unlimited, which a developer may set locally. Nothing to
            // prove then, and failing would be punishing a debugging session.
            $this->markTestSkipped('memory_limit is unlimited in this environment');
        }

        $this->assertLessThan(
            (int) config('artifacts.caps.archive_bytes'),
            $memory,
            'a memory limit at or above the archive cap would let an upload be buffered whole',
        );
    }

    /** A PHP shorthand byte value as an integer. */
    private static function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '') {
            return 0;
        }

        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** @return array<string, string> */
    private function privateHeaders(): array
    {
        $directives = CachePolicy::decide(
            projectIsPublic: false,
            versionIsPublic: true,
            rulePubliclyCacheable: true,
        );

        return $directives->headers() + [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Disposition' => 'inline',
            // §8.9.13's sidecar header. Set in the fixture so the exactly-once
            // assertion covers it: dropped under nginx-accel, a reader gets
            // gzip bytes with no Content-Encoding, which is a binary download
            // where a page should be.
            'Content-Encoding' => 'gzip',
            'Content-Security-Policy' => "default-src 'self'",
            'Link' => '<https://alpha.docs.example.com/en/latest/>; rel="canonical"',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
            'ETag' => '"'.str_repeat('a', 64).'"',
            'Last-Modified' => 'Wed, 22 Oct 2026 12:00:00 GMT',
            // §8.10.19's per-domain HSTS (RM-205): lost on the
            // internal redirect, a domain that opted in is served without it.
            'Strict-Transport-Security' => 'max-age=31536000',
            // §8.24.17's TDMRep reservation, from a project that refuses AI training.
            'TDM-Reservation' => '1',
        ];
    }
}
