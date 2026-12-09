<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Credentials;

use App\Auth\OrganisationContext;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Credentials\SecretRedactor;
use App\Credentials\SecretRegistry;
use App\Credentials\SecretString;
use App\Logging\RedactSecrets;
use App\Models\Organisation;
use App\Source\Provider;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * 🛑 Phase 05's exit criterion: **no token appears in any log, at any log
 * level.**
 *
 * The level is the easy half — Monolog runs a processor over every record a
 * channel accepts, whatever its level, so all eight are asserted here mostly
 * to prove the wiring is not level-conditional.
 *
 * The hard half is the **route**. A credential does not reach a log because
 * somebody decided to log it; it reaches a log through
 * `Log::debug('…', ['repository' => $model])` on something that happens to
 * carry one, through `"$exception"` on a message that interpolated a URL, or
 * through a `dd()` left behind. So the cases below are those routes, not a
 * developer logging a token on purpose:
 *
 *  - the literal value, and its base64 and URL-encoded forms (§8.5.21);
 *  - a value nested inside a context array, and inside an exception;
 *  - a value that never passed through the vault at all, caught by shape;
 *  - a {@see SecretString} cast to a string, JSON-encoded, and dumped.
 */
final class NoTokenInLogsTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'ghp_s3cr3tTOKENvalue0123456789abcdefABCD';

    private const DEPLOY_KEY = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----";

    private OrganisationContext $context;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        SecretRegistry::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->logPath = storage_path('logs/phase05-redaction-'.bin2hex(random_bytes(4)).'.log');

        // A real channel with a real file, built the way `config/logging.php`
        // builds `single` — tap included. Asserting on a file rather than on a
        // fake is the point: the criterion is about what is written to disk.
        config()->set('logging.channels.phase05', [
            'driver' => 'single',
            'path' => $this->logPath,
            'level' => 'debug',
            'replace_placeholders' => true,
            'tap' => [RedactSecrets::class],
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();
        SecretRegistry::flush();

        if (is_file($this->logPath)) {
            unlink($this->logPath);
        }

        parent::tearDown();
    }

    /**
     * 🛑 Every level, and every route, against a real log file.
     */
    public function test_no_credential_reaches_the_log_at_any_level(): void
    {
        $organisation = Organisation::query()->create([
            'name' => 'Logging Co',
            'slug' => 'logging-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($organisation->id);

        // Stored through the vault, which is what registers the value.
        app(CredentialVault::class)->store(
            organisationId: $organisation->id,
            kind: CredentialKind::PersonalAccessToken,
            provider: Provider::GitHub,
            providerHost: 'github.com',
            displayName: 'CI',
            payload: ['token' => self::TOKEN],
        );

        $secret = new SecretString(self::TOKEN);
        $channel = Log::channel('phase05');

        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            // The literal, interpolated into the message.
            $channel->{$level}('fetching with '.self::TOKEN);

            // Its encodings (§8.5.21).
            $channel->{$level}('encoded '.base64_encode(self::TOKEN).' and '.rawurlencode(self::TOKEN));

            // Nested in context, which is how a model or an array carries it.
            $channel->{$level}('attaching repository', [
                'repository' => ['clone_url' => 'https://x:'.self::TOKEN.'@github.com/acme/docs.git'],
                'authorization' => 'Bearer '.self::TOKEN,
                'nested' => ['deep' => ['token' => self::TOKEN]],
            ]);

            // An exception whose message interpolated it.
            $channel->{$level}('failed', ['exception' => new \RuntimeException('401 for '.self::TOKEN)]);

            // A SecretString, by cast, by JSON and in context.
            $channel->{$level}("secret is {$secret}", ['secret' => $secret, 'json' => json_encode(['t' => $secret])]);

            // A credential that never passed through the vault — caught by
            // shape alone, which is the half the registry cannot do.
            $channel->{$level}('stray glpat-UNREGISTEREDvalue12345 and '.self::DEPLOY_KEY);
        }

        $written = (string) file_get_contents($this->logPath);

        $this->assertNotSame('', $written, 'nothing was logged, so nothing was proven');

        foreach ([
            'the literal token' => self::TOKEN,
            'base64' => base64_encode(self::TOKEN),
            'base64 unpadded' => rtrim(base64_encode(self::TOKEN), '='),
            'url-encoded' => rawurlencode(self::TOKEN),
            'the unregistered GitLab token' => 'glpat-UNREGISTEREDvalue12345',
            'the deploy key body' => 'b3BlbnNzaC1rZXktdjEAAAAA',
        ] as $what => $needle) {
            $this->assertStringNotContainsString($needle, $written, $what.' reached the log');
        }

        // 🛑 And the log is still useful: redaction that ate the whole line
        // would pass the assertions above and be worthless.
        $this->assertStringContainsString('attaching repository', $written);
        $this->assertStringContainsString('github.com/acme/docs.git', $written);
        $this->assertStringContainsString(SecretRedactor::MARKER, $written);
    }

    /**
     * 🛑 An exception keeps its trace, and the trace keeps no arguments.
     *
     * Two requirements in one test because they pull against each other, and
     * the resolution is the point. Phase 05 collapsed every logged exception
     * to its message — safe, and it discarded every stack trace DocUp wrote
     * for thirty-one phases without anything failing. §15.1's structured logs
     * made that visible and {@see SecretRedactor::scrubThrowable()} is the
     * amendment.
     *
     * 🛑 The argument half is why the trace is rebuilt frame by frame rather
     * than taken from `getTraceAsString()`. With `zend.exception_ignore_args`
     * off, PHP records every frame's ARGUMENT VALUES, so a failure one frame
     * away from the vault would print the provider token into the log as part
     * of the trace. Pattern matching would catch some of those and that is not
     * good enough.
     *
     * 🛑 So this test FORCES the ini off rather than reading it, and the
     * difference matters more than it looks. PHP's development ini ships it off
     * and the production ini ships it on, so which one an installation runs
     * under is not something DocUp chooses — and the one that leaks is the
     * one a developer runs locally, where a stack trace is most likely to be
     * pasted into a bug report. A test that merely observed the image would
     * have silently stopped proving anything the moment CI moved to a
     * production ini, which is exactly what happened before this line existed.
     */
    public function test_a_logged_exception_keeps_its_trace_and_leaks_no_arguments(): void
    {
        SecretRegistry::remember(self::TOKEN);

        $restore = ini_get('zend.exception_ignore_args');

        if (ini_set('zend.exception_ignore_args', '0') === false) {
            $this->markTestSkipped(
                'zend.exception_ignore_args could not be set, so the configuration '
                .'this test defends cannot be reproduced here',
            );
        }

        try {
            $this->assertRedactorRefusesFrameArguments();
        } finally {
            // Restored, because leaving it off would hand every later test in
            // this process a different exception shape than it was written for.
            ini_set('zend.exception_ignore_args', $restore === false ? '1' : $restore);
        }
    }

    /**
     * The body of the test above, with `zend.exception_ignore_args` off.
     *
     * Separate so the `finally` that restores the ini cannot be skipped by an
     * early `markTestSkipped` or a failed assertion.
     */
    private function assertRedactorRefusesFrameArguments(): void
    {

        /*
         * A control FIRST: PHP must really be capturing frame arguments, or the
         * assertion at the end of this test proves nothing about our code.
         *
         * 🛑 Read from `getTrace()` and not `getTraceAsString()`, because the
         * two leak differently and the difference matters. The string form
         * truncates a long argument to its first fifteen characters — which is
         * still `ghp_s3cr3tTOKEN`, enough to confirm a guess — while the array
         * form holds the WHOLE value. Both are refused by
         * {@see SecretRedactor::frames()}; the array form is what makes the
         * refusal necessary rather than tidy.
         */
        $this->assertStringContainsString(
            self::TOKEN,
            self::capturedArgumentsOf(self::TOKEN),
            'PHP captured no frame arguments even with zend.exception_ignore_args '
            .'off, so this test cannot prove anything — find out why, do not delete it',
        );

        try {
            self::callThatHoldsACredential(self::TOKEN);
        } catch (\RuntimeException $caught) {
            Log::channel('phase05')->error('provider refused', ['exception' => $caught]);
        }

        $written = (string) file_get_contents($this->logPath);

        $this->assertNotSame('', $written, 'nothing was logged, so nothing was proven');

        // The trace survived, with the frame that actually failed in it.
        $this->assertStringContainsString('RuntimeException', $written);
        $this->assertStringContainsString('callThatHoldsACredential', $written);
        $this->assertStringContainsString('NoTokenInLogsTest.php', $written);

        // 🛑 ...and the argument that frame was called with did not.
        $this->assertStringNotContainsString(self::TOKEN, $written);
    }

    /**
     * The frame whose argument must never reach a log.
     *
     * 🛑 `$token` is read, not unset, and that is load-bearing for the test
     * above. PHP records a frame's arguments from the live compiled variables,
     * so `unset($token)` makes the captured argument `NULL` and the control
     * assertion passes for the wrong reason — measured, not assumed.
     */
    private static function callThatHoldsACredential(string $token): never
    {
        throw new \RuntimeException('401 from the provider'.($token === '' ? ' (no token)' : ''));
    }

    /**
     * What PHP itself captured for the throwing frame, used only as the control
     * above.
     *
     * The FIRST frame only, deliberately: the frames above it are PHPUnit's and
     * hold the whole object graph, which `print_r` turns into several hundred
     * megabytes before it finishes. Measured, by exhausting a 768 MB limit.
     *
     * @return string the throwing frame's string arguments, verbatim
     */
    private static function capturedArgumentsOf(string $token): string
    {
        try {
            self::callThatHoldsACredential($token);
        } catch (\RuntimeException $caught) {
            /** @var list<mixed> $args */
            $args = $caught->getTrace()[0]['args'] ?? [];

            return implode(' ', array_map(
                static fn (mixed $arg): string => is_string($arg) ? $arg : get_debug_type($arg),
                $args,
            ));
        }
    }

    /**
     * A {@see SecretString} cannot be printed, encoded or dumped by accident.
     *
     * Asserted on the value object rather than through a log, because these
     * are the three casts every accidental leak goes through and they must
     * hold wherever the object ends up — a Blade template, an Inertia prop,
     * a queue payload.
     */
    public function test_a_secret_string_cannot_be_printed_or_encoded(): void
    {
        $secret = new SecretString(self::TOKEN);

        $this->assertSame('[redacted]', (string) $secret);
        $this->assertSame('"[redacted]"', (string) json_encode($secret));
        $this->assertSame(['value' => '[redacted]'], $secret->__debugInfo());
        $this->assertSame(self::TOKEN, $secret->reveal());

        // 🛑 Refused rather than redacted: a queued job holding the string
        // "[redacted]" would fail against the provider hours later and
        // nowhere near the cause.
        $this->expectException(\LogicException::class);
        serialize($secret);
    }

    /** The registry is bounded, so a long-lived worker cannot grow without limit. */
    public function test_the_secret_registry_is_bounded(): void
    {
        SecretRegistry::flush();

        for ($i = 0; $i < 400; $i++) {
            SecretRegistry::remember('secret-value-'.str_pad((string) $i, 8, '0', STR_PAD_LEFT));
        }

        $this->assertLessThanOrEqual(256, SecretRegistry::count());
    }

    /** Short values are ignored, or every log line would be redaction marks. */
    public function test_short_values_are_not_registered(): void
    {
        SecretRegistry::flush();
        SecretRegistry::remember('abc');

        $this->assertSame('abc appears here', SecretRegistry::scrub('abc appears here', '[redacted]'));
        $this->assertSame(0, SecretRegistry::count());
    }
}
