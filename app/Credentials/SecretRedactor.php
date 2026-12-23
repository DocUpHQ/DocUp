<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Credentials;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Removes credentials from every log record, at every level (§8.5.21).
 *
 * Phase 05's exit criterion is "no token appears in any log, at any log
 * level". Two mechanisms, because either alone is insufficient:
 *
 * 1. 🛑 **Known values**, from {@see SecretRegistry} — the literal, its base64
 *    forms and its URL-encoded forms. This is the one §8.5.21 actually
 *    specifies, and it is the only mechanism that can redact a deploy key or
 *    an opaque self-hosted token, neither of which has a recognisable shape.
 * 2. **Known shapes**, below. This catches the credential that was never
 *    registered because it never passed through a {@see SecretString} — the
 *    token pasted into the wrong form field and echoed back in a validation
 *    error, the `Authorization` header captured by an HTTP debug dump, the
 *    PEM block in an exception from a library that knows nothing about us.
 *
 * Mechanism 2 exists precisely for the paths mechanism 1 cannot see, so a
 * reviewer should resist the urge to delete it as redundant: the day it fires
 * is the day something leaked outside the vault.
 *
 * 🛑 This is a **last line**, not the design. The design is that credentials
 * live in {@see SecretString} and are never interpolated. A redactor is what
 * stops a mistake becoming an incident; it is not a licence to be careless,
 * because it only knows the encodings it has been taught.
 */
final class SecretRedactor implements ProcessorInterface
{
    public const MARKER = '[redacted]';

    /** See {@see self::frames()} for why a trace is capped rather than complete. */
    private const int MAX_TRACE_FRAMES = 32;

    /**
     * Shapes that are credentials wherever they appear.
     *
     * Each is anchored on a vendor prefix or an unmistakable delimiter rather
     * than on entropy. An entropy heuristic redacts commit SHAs, UUIDs and
     * base64 payloads, which makes logs useless and gets the processor
     * removed — the same failure mode as an over-eager security control
     * anywhere else.
     *
     * @var list<string>
     */
    private const PATTERNS = [
        // GitHub: classic and fine-grained tokens, and the five prefixed kinds.
        '/\bgh[pousr]_[A-Za-z0-9]{16,255}\b/',
        '/\bgithub_pat_[A-Za-z0-9_]{20,255}\b/',

        // GitLab: personal, runner, deploy and feed tokens share the prefix shape.
        '/\bgl(?:pat|rt|dt|ft|soat|agent)-[A-Za-z0-9_\-]{16,255}\b/',

        // Atlassian / Bitbucket app passwords and API tokens.
        '/\bAT(?:BB|CTT)[A-Za-z0-9_\-=]{8,255}\b/',

        // DocUp's own tokens (§9.1.4), whatever prefix they were minted with.
        '/\bdocup(?:_[a-z]+)?_[A-Za-z0-9_\-]{16,255}\b/',

        // Any PEM private key, including the OpenSSH container a deploy key uses.
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s',

        // A credential in a URL authority. Keeps the scheme and the host, so
        // the line still says where the request was going.
        '/(?<=:\/\/)[^\/\s:@]+:[^\/\s@]+(?=@)/',

        // `Authorization: Bearer …`, `Authorization: Basic …`, and the bare
        // `token …` form several provider clients use.
        '/\b(?:Bearer|Basic|token)\s+[A-Za-z0-9_\-.=+\/]{12,}/i',
    ];

    /**
     * Context and extra keys whose **value** is always a credential,
     * regardless of shape.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'authorization', 'password', 'secret', 'token', 'access_token',
        'refresh_token', 'private_key', 'client_secret', 'api_key', 'passphrase',
        'credential', 'credentials', 'webhook_secret', 'app_key',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        $exception = $record->context['exception'] ?? null;

        // An exception reported to the log is written with its own message as the record's (RM-667).
        $message = $exception instanceof \PDOException && str_contains($record->message, $exception->getMessage())
            ? self::databaseSummary($exception)
            : $this->scrub($record->message);

        return $record->with(
            message: $message,
            context: $this->scrubArray($record->context),
            extra: $this->scrubArray($record->extra),
        );
    }

    /** Public so the redaction can be tested, and reused outside Monolog. */
    public function scrub(string $text): string
    {
        $text = SecretRegistry::scrub($text, self::MARKER);

        foreach (self::PATTERNS as $pattern) {
            $replaced = preg_replace($pattern, self::MARKER, $text);

            if ($replaced !== null) {
                $text = $replaced;
            }
        }

        return $text;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public function scrubArray(array $values, int $depth = 0): array
    {
        // A record nested deeper than this is a cycle or a dumped object
        // graph; neither is worth unbounded work on the logging path.
        if ($depth > 8) {
            return [self::MARKER];
        }

        $scrubbed = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $scrubbed[$key] = self::MARKER;

                continue;
            }

            $scrubbed[$key] = match (true) {
                is_string($value) => $this->scrub($value),
                is_array($value) => $this->scrubArray($value, $depth + 1),
                $value instanceof SecretString => SecretString::REDACTED,
                $value instanceof \Throwable => $this->scrubThrowable($value, $depth + 1),
                default => $value,
            };
        }

        return $scrubbed;
    }

    /**
     * An exception, scrubbed but still debuggable.
     *
     * 🛑 **Not `$this->scrub($value->getMessage())`.** That replaces the whole
     * exception with one line of text, and every stack trace DocUp logs is
     * silently discarded. Nothing fails, because a log that says
     * `"exception": "401 for [redacted]"` looks like a working log; §15.1's
     * structured-log tests assert that an exception keeps its trace.
     *
     * Its instinct is right and its remedy too blunt: an
     * exception message genuinely can carry a credential. So the message is
     * still scrubbed — and so is every other string here — but the structure
     * survives.
     *
     * 🛑 **`args` is deliberately never read.** `getTraceAsString()` and
     * `getTrace()[n]['args']` both expose the ARGUMENT VALUES of every frame,
     * which on this codebase's paths means provider tokens, signing keys and
     * decrypted secrets, one frame away from any failure in
     * {@see CredentialVault}. Pattern matching would catch some of them and
     * that is not good enough. File, line, class and function are the whole of
     * what a trace needs to be useful.
     *
     * @return array<string, mixed>
     */
    private function scrubThrowable(\Throwable $exception, int $depth): array
    {
        $previous = $exception->getPrevious();

        return [
            'class' => $exception::class,
            /*
             * 🛑 A database exception by its SQLSTATE and driver code, never its
             * message (RM-667, §15.1), as SwallowedErrors records one. The
             * message carries the statement's values, and MySQL's own text
             * quotes them too ("Duplicate entry 'ada@…'"): names, password
             * hashes and session ids reached the log.
             */
            'message' => $exception instanceof \PDOException
                ? self::databaseSummary($exception)
                : $this->scrub($exception->getMessage()),
            'code' => $exception->getCode(),
            'file' => $this->scrub($exception->getFile()).':'.$exception->getLine(),
            'trace' => $this->frames($exception),

            /*
             * The cause chain, bounded by the same depth counter as a nested
             * array. A wrapped exception is usually where the real reason is,
             * so dropping it entirely would reintroduce the defect above one
             * level in.
             */
            'previous' => $previous instanceof \Throwable && $depth <= 8
                ? $this->scrubThrowable($previous, $depth + 1)
                : null,
        ];
    }

    /**
     * A database exception with nothing of its statement or data: the class,
     * the SQLSTATE and the driver's error code (RM-667).
     */
    public static function databaseSummary(\PDOException $exception): string
    {
        $info = is_array($exception->errorInfo) ? $exception->errorInfo : [];
        $state = is_string($info[0] ?? null) ? $info[0] : (string) $exception->getCode();
        $driver = $info[1] ?? null;

        return 'SQLSTATE['.$state.']'.(is_int($driver) || is_string($driver) ? ' driver code '.$driver : '').' (statement and values withheld)';
    }

    /**
     * File, line and callee for each frame — capped.
     *
     * The cap is not about cost on the logging path, it is about the
     * aggregator: an uncapped trace from a deep framework call is several
     * kilobytes on one line, and an operator who has to scroll past that to
     * read the next record turns the structured log off.
     *
     * @return list<string>
     */
    private function frames(\Throwable $exception): array
    {
        $frames = [];

        foreach ($exception->getTrace() as $frame) {
            if (count($frames) >= self::MAX_TRACE_FRAMES) {
                $frames[] = '… trace truncated at '.self::MAX_TRACE_FRAMES.' frames';

                break;
            }

            $at = isset($frame['file'], $frame['line'])
                ? (string) $frame['file'].':'.(string) $frame['line']
                : '[internal function]';

            $callee = (isset($frame['class']) ? (string) $frame['class'].(string) ($frame['type'] ?? '::') : '')
                .(string) $frame['function'];

            $frames[] = $this->scrub($at.' '.$callee.'()');
        }

        return $frames;
    }
}
