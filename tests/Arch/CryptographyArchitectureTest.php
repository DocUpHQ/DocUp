<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Tests\TestCase;

/**
 * 🛑 §9.1's cryptographic invariants as tripwires (ASVS 5.0.0 V11).
 *
 * The ASVS matrix mapped V11 and found that every one of these
 * properties was **true and unasserted**. That is a specific kind of hole and
 * worth naming: a true-but-unasserted property cannot be relied on in an
 * evidence claim, because the project has no way to tell you it is still true
 * next month. Four of the five below are one `md5()` or one `===` away from
 * being false, in a file nobody reviews twice.
 *
 * Each is checked by reading the application's own source, in the idiom
 * `RetentionArchitectureTest` established: a comment that NAMES a forbidden
 * construct is allowed and wanted, because the comments recording why a thing
 * is forbidden are worth more than the silence that follows deleting them.
 */
final class CryptographyArchitectureTest extends TestCase
{
    /**
     * 🛑 No disallowed hash function, anywhere.
     *
     * V11.4.1 names MD5 specifically and says "must not be used for any
     * cryptographic purpose". This test is stricter than the requirement on
     * purpose: it refuses MD5 and SHA-1 for ANY purpose, including a cache
     * key, because "it is not security" is how a weak digest gets in and
     * "this digest is also an integrity check" is how it later turns out to
     * have been security after all.
     *
     * §8.9.10 writes `sha1(path)` for a cache key and
     * `App\Serving\RouteOutcome` deliberately uses SHA-256 instead — that
     * divergence from the specification is recorded in the class and is the
     * reason this test can be absolute.
     */
    public function test_no_disallowed_hash_function_is_used(): void
    {
        foreach ($this->phpSources() as $path => $source) {
            foreach (['md5', 'sha1'] as $weak) {
                $this->assertDoesNotMatchRegularExpression(
                    '/(?<![a-z_])'.$weak.'\s*\(/i',
                    $this->withoutCommentsOrStrings($source),
                    $path.' calls '.$weak.'(); §9.1 and V11.4.1 allow SHA-256 and above',
                );
            }

            /*
             * And the string forms, which is how a weak algorithm is usually
             * selected — `hash('md5', …)`, `'alg' => 'HS1'`, an OpenSSL
             * algorithm name in a configuration array.
             */
            $this->assertDoesNotMatchRegularExpression(
                "/'(md5|sha1|RS1|HS1)'/i",
                $this->withoutCommentsOrStrings($source, keepStrings: true),
                $path.' names a disallowed hash algorithm as a string',
            );
        }
    }

    /**
     * 🛑 Nothing in the application selects a block mode, a padding scheme or
     * an initialisation vector.
     *
     * V11.3.1 is about ECB and PKCS#1 v1.5. DocUp's answer is structural
     * rather than a choice made correctly: there is no code path that selects
     * a mode at all. `App\Credentials\EnvelopeCipher` is libsodium's
     * XChaCha20-Poly1305, which takes a key and a nonce and offers no mode;
     * Laravel's encrypter takes `config('app.cipher')`, asserted below.
     *
     * So the thing to guard is the appearance of a raw primitive. A single
     * `openssl_encrypt` call in the application is the end of this property,
     * and the test would rather fail on a legitimate new use — which can then
     * be argued for here, in writing — than let one in silently.
     */
    public function test_nothing_selects_a_cipher_mode_or_padding_scheme(): void
    {
        foreach ($this->phpSources() as $path => $source) {
            $code = $this->withoutCommentsOrStrings($source);

            foreach (['openssl_encrypt', 'openssl_decrypt', 'mcrypt_'] as $raw) {
                $this->assertStringNotContainsString(
                    $raw,
                    $code,
                    $path.' uses '.$raw.'; sealing goes through App\Credentials\EnvelopeCipher',
                );
            }

            $this->assertDoesNotMatchRegularExpression(
                '/OPENSSL_(NO_PADDING|PKCS1_PADDING)|-ECB|\'ECB\'/i',
                $code,
                $path.' names an insecure mode or padding scheme',
            );
        }
    }

    /**
     * The configured cipher is an approved AEAD.
     *
     * 🛑 This is not Laravel's AES-256-CBC default; the reason,
     * and the one-off cost of the change, are in `config/app.php` beside the
     * value. Asserted here rather than only there because a configuration
     * comment is not a gate.
     */
    public function test_the_configured_cipher_is_an_approved_aead(): void
    {
        $this->assertContains(
            config('app.cipher'),
            ['AES-256-GCM', 'AES-128-GCM'],
            'app.cipher is not an AEAD cipher; V11.3.2 asks for an approved mode, not only an '
            .'approved cipher',
        );
    }

    /**
     * 🛑 A security token is never compared with `==` or `===`.
     *
     * The whole point of storing a token hashed is defeated by a comparison
     * that returns early: `hash_equals` is the only comparison permitted on
     * secret material, and the one place this would go wrong is a helper
     * somebody writes to "tidy up" a verification path.
     */
    public function test_no_secret_is_compared_without_a_constant_time_function(): void
    {
        /*
         * 🛑 The vocabulary is narrow on purpose, and the two words left OUT
         * were each left out for a reason this test found by running:
         *
         * - `token` is overloaded in this codebase. A **branding** token is a
         *   CSS custom property name and there are forty-five of them
         *   (`App\Addons\ReadTheDocsMapping`), so matching it would make this
         *   test fire on the theme system for ever.
         * - `expected` and `digest` name a checksum as often as a secret.
         *   `App\Artifacts\TarArchiveReader` compares a tar header checksum
         *   against two computed sums, where a timing signal reveals the
         *   contents of an archive the caller supplied in the first place.
         *
         * What is left is vocabulary that only ever names secret material.
         */
        $suspicious = '/(?:===?|!==?)\s*\$(?:secret|signature|hmac|verifier|challenge)\b'
            .'|\$(?:secret|signature|hmac|verifier|challenge)\w*\s*(?:===?|!==?)\s*\$/i';

        foreach ($this->phpSources() as $path => $source) {
            /*
             * `app/Audit` compares chain hashes it computed itself from rows
             * it already holds, where a timing signal reveals nothing an
             * attacker who can read the table does not already have. Named,
             * rather than silently excluded by a looser pattern.
             */
            if (str_starts_with($path, 'app/Audit/')) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression(
                $suspicious,
                $this->withoutCommentsOrStrings($source),
                $path.' compares secret material without hash_equals()',
            );
        }

        /*
         * And the positive, so this test cannot pass because nothing verifies
         * a credential any more.
         */
        $constantTime = 0;

        foreach ($this->phpSources() as $source) {
            $constantTime += substr_count($source, 'hash_equals(');
        }

        $this->assertGreaterThan(
            2,
            $constantTime,
            'nothing calls hash_equals(), so either verification moved out of app/ or this test '
            .'is measuring an application that no longer compares credentials',
        );
    }

    /**
     * 🛑 No security token reaches a URL.
     *
     * V14.2.1 forbids it and §12.4 is why DocUp can satisfy it: the
     * cross-domain handoff is the one place a token in a query string would
     * have been the natural design, and it is a single-use cookie-borne grant
     * instead. A URL ends up in an access log, a referrer header and a
     * bookmark.
     */
    public function test_no_security_token_is_placed_in_a_url(): void
    {
        /*
         * 🛑 One pattern, not two. An earlier draft also matched
         * `'token' => $token`, which is how a **branding** token is carried in
         * `App\Addons\ReadTheDocsMapping` — a CSS custom property name, not a
         * credential. A test that fires on the theme system is a test
         * somebody switches off.
         */
        $patterns = [
            '/[?&](token|secret|grant|api_key|apikey|password|docup_share|docup_password)=/i',
        ];

        /*
         * 🛑 RM-711 (V14.2.1): the credentials that travel in a URL by design,
         * named, and the only files that may name their parameters. Another
         * file reaching for one would be another URL-borne credential.
         */
        $allowed = [
            'app/Auth/Providers/ReaderCredentials.php',
            'app/Http/Middleware/ConvertShareLink.php',
            'app/Console/Commands/ShareLinkIssueCommand.php',
            'app/Http/Controllers/Projects/AccessShareLinkController.php',
            'app/Readers/ReaderResolver.php',
        ];

        foreach ($this->phpSources() as $path => $source) {
            $relative = (string) $path;
            $code = $this->withoutCommentsOrStrings($source, keepStrings: true);

            if (preg_match('/\b(?:SHARE_PARAMETER|PASSWORD_PARAMETER)\b|ConvertShareLink::PARAMETER/', $code) === 1) {
                $this->assertContains($relative, $allowed, $relative.' names a URL-borne credential parameter, which V14.2.1 does not list');
            }
        }

        foreach ($this->phpSources() as $path => $source) {
            $code = $this->withoutCommentsOrStrings($source, keepStrings: true);

            foreach ($patterns as $pattern) {
                $this->assertDoesNotMatchRegularExpression(
                    $pattern,
                    $code,
                    $path.' puts a credential in a URL',
                );
            }
        }
    }

    /**
     * 🛑 Randomness intended to be unguessable comes from a CSPRNG.
     *
     * V11.5.1 says UUIDs do not satisfy it, and §9.1.4 says the same thing
     * from the other direction. The schema's primary keys ARE UUIDv7, so the
     * available mistake is reaching for the generator that is already to
     * hand — which is why `ArchitectureTest` asserts tokens are not UUIDv7
     * and why this one asserts the positive: nothing mints a secret from a
     * non-cryptographic source.
     */
    public function test_no_secret_comes_from_a_non_cryptographic_source(): void
    {
        foreach ($this->phpSources() as $path => $source) {
            $code = $this->withoutCommentsOrStrings($source);

            foreach (['mt_rand(', 'rand(', 'uniqid(', 'shuffle(', 'array_rand('] as $weak) {
                $this->assertStringNotContainsString(
                    $weak,
                    $code,
                    $path.' uses '.$weak.'; unguessable values come from random_bytes() or '
                    .'Str::random(), which is CSPRNG-backed',
                );
            }
        }
    }

    /**
     * Every `random_bytes` call asks for at least 16 bytes.
     *
     * V11.5.1's floor is 128 bits of entropy. 32 is the norm in this codebase;
     * the test permits 16 because a nonce is not a secret and does not need
     * 256 bits, and refuses anything below it.
     */
    public function test_every_csprng_draw_meets_the_entropy_floor(): void
    {
        $found = 0;

        foreach ($this->phpSources() as $path => $source) {
            $code = $this->withoutCommentsOrStrings($source);

            /*
             * 🛑 Every draw, not only the literal ones (RM-712). The pattern
             * matched digits alone, so `random_bytes(self::BYTES)`, which is
             * how SecretToken mints every credential, was never seen, and
             * nine ASVS rows cited a test that could not fail for it. A class
             * constant or a global one is resolved; anything else fails.
             */
            if (preg_match_all('/random_bytes\(\s*([^()]+?)\s*\)/', $code, $matches) === 0) {
                continue;
            }

            $matches[1] = array_map(fn (string $argument): string => (string) $this->bytesOf($path, $argument), $matches[1]);

            /*
             * 🛑 One named exception with its reason, rather than a lower
             * floor for everybody. `doctor`'s DNS wildcard check draws 6 bytes for a random
             * DNS label — `docup-doctor-<hex>.<apex>` — which has to not
             * collide with a real record and guards nothing. 48 bits is right
             * for that and wrong for a credential, and that difference is
             * exactly what a blanket floor would hide.
             */
            if ($path === 'app/Console/Doctor/Checks/DnsWildcardCheck.php') {
                $found += count($matches[1]);

                continue;
            }

            foreach ($matches[1] as $bytes) {
                $found++;

                $this->assertGreaterThanOrEqual(
                    16,
                    (int) $bytes,
                    $path.' draws '.$bytes.' bytes; V11.5.1 wants at least 128 bits',
                );
            }
        }

        $this->assertGreaterThan(
            3,
            $found,
            'no literal random_bytes() draw was found at all, so this test measured nothing',
        );
    }

    /**
     * The number of bytes a `random_bytes()` argument asks for: a literal, a
     * `self::`/`static::` constant of the file's own class, or a global
     * constant. Anything else fails the test, so a draw cannot hide its size.
     */
    private function bytesOf(string $path, string $argument): int
    {
        if (ctype_digit($argument)) {
            return (int) $argument;
        }

        if (preg_match('/^(?:self|static)::([A-Z_][A-Z0-9_]*)$/', $argument, $constant) === 1) {
            $class = 'App\\'.str_replace('/', '\\', substr($path, strlen('app/'), -strlen('.php')));
            $this->assertTrue(class_exists($class), $path.': cannot find the class to read '.$argument.' from');

            $value = (new \ReflectionClassConstant($class, $constant[1]))->getValue();
            $this->assertIsInt($value, $path.': '.$argument.' is not a number of bytes');

            return $value;
        }

        if (preg_match('/^[A-Z_][A-Z0-9_]*$/', $argument) === 1 && defined($argument)) {
            $value = constant($argument);
            $this->assertIsInt($value, $path.': '.$argument.' is not a number of bytes');

            return $value;
        }

        $this->fail($path.' draws random_bytes('.$argument.'), whose size this test cannot read; use a literal or a constant');
    }

    /**
     * Comments stripped, and strings too unless asked for.
     *
     * 🛑 This is the difference between a usable invariant and a test that
     * fails on its own documentation. Every one of the constructs above is
     * DISCUSSED in this codebase's comments by design — that is the house
     * style, and a test that matched prose would make the style unusable.
     */
    private function withoutCommentsOrStrings(string $source, bool $keepStrings = false): string
    {
        $out = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                if (! $keepStrings && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $out .= "''";

                    continue;
                }

                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }

    /**
     * Every PHP file under `app/` and `config/`, keyed by repository-relative
     * path.
     *
     * @return array<string, string>
     */
    private function phpSources(): array
    {
        $sources = [];
        $base = str_replace('\\', '/', base_path()).'/';

        foreach ([app_path(), config_path()] as $root) {
            /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $files */
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

            foreach ($files as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = str_replace('\\', '/', (string) $file->getRealPath());

                $sources[str_replace($base, '', $path)] = (string) file_get_contents($path);
            }
        }

        ksort($sources);

        return $sources;
    }
}
