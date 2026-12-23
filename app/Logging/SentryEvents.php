<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Logging;

use App\Credentials\SecretRedactor;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;

/**
 * What an error report may carry when it leaves for Sentry (SPEC 15.1, RM-375).
 *
 * 🛑 **Every event passes through {@see self::scrub()} before it is sent**,
 * because `config/sentry.php` names it as the SDK's `before_send`. An event
 * leaves the installation, often for a service another company runs, so it
 * is held to a stricter rule than a log line that stays on the host:
 *
 * - **Text is redacted as the logs are.** Messages, exception values, extra
 *   data, contexts, tags and breadcrumbs go through {@see SecretRedactor},
 *   the same known-values-and-known-shapes processor every log channel
 *   carries (§8.5.21), so a credential DocUp would keep out of its own logs
 *   never reaches Sentry either. Email addresses are replaced as well: a log
 *   line on the host may name a person, an event sent elsewhere may not.
 * - **The URL is the route's template, never the path a client asked for.**
 *   Share-link tokens arrive in query strings by design (§15.1), and an
 *   invitation code, an email-change code and a password-reset token are
 *   path segments. `/invitations/{code}` says where it broke; the real path
 *   would hand over the code. A request no route matched has no template, so
 *   its path is not sent at all.
 * - **No query string, cookie, body, environment or user** is sent, and
 *   headers are reduced to the two that describe the request's format. An
 *   IP address arrives in a header or in the user, so neither leaves.
 * - **No function arguments.** A stack frame's variables are the values a
 *   function was called with, which for `login()` is a password.
 *
 * `send_default_pii` is off as well; these rules hold even if an operator
 * turns it on, because they do not depend on it.
 */
final class SentryEvents
{
    /** The replacement for an email address. */
    public const string EMAIL = '[email]';

    /**
     * The request headers an event keeps. Format, never identity: a
     * `User-Agent` or `X-Forwarded-For` describes a person, not the fault.
     */
    private const array HEADERS = ['accept', 'content-type'];

    /**
     * An email address, as a reader would recognise one. Deliberately loose:
     * redacting something that only looks like an address costs one word of
     * one error message.
     */
    private const string EMAIL_PATTERN = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';

    /**
     * The SDK's `before_send`: the event, cleaned.
     *
     * Never dropped (the SDK would accept null): an error reported with less
     * detail is better than an error not reported.
     *
     * @param  Event  $event  the event the SDK built
     * @param  EventHint|null  $hint  the exception it was built from, unused
     */
    public static function scrub(Event $event, ?EventHint $hint = null): Event
    {
        $redactor = new SecretRedactor;

        $event->setRequest(self::request($event->getRequest()));
        $event->setUser(null);

        $message = $event->getMessage();

        if ($message !== null) {
            $formatted = $event->getMessageFormatted();

            $event->setMessage(
                self::text($redactor, $message),
                self::strings($redactor, $event->getMessageParams()),
                $formatted === null ? null : self::text($redactor, $formatted),
            );
        }

        foreach ($event->getExceptions() as $exception) {
            /*
             * 🛑 A database exception's text is its statement's values and
             * MySQL's quotation of them (RM-667, §15.1): only its SQLSTATE
             * leaves for Sentry, as SecretRedactor writes it to the log.
             */
            $type = $exception->getType();

            if (class_exists($type) && is_a($type, \PDOException::class, true)) {
                $exception->setValue(
                    preg_match('/SQLSTATE\[[0-9A-Z]{5}\]/', $exception->getValue(), $state) === 1
                        ? $state[0].' (statement and values withheld)'
                        : 'database error (statement and values withheld)',
                );
            } else {
                $exception->setValue(self::text($redactor, $exception->getValue()));
            }

            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars([]);
            }
        }

        $event->setExtra(self::values($redactor, $event->getExtra()));
        $event->setTags(self::strings($redactor, $event->getTags()));

        foreach ($event->getContexts() as $name => $data) {
            $event->setContext($name, self::values($redactor, $data));
        }

        $event->setBreadcrumb(array_map(
            static fn (Breadcrumb $breadcrumb): Breadcrumb => self::scrubBreadcrumb($breadcrumb),
            $event->getBreadcrumbs(),
        ));

        return $event;
    }

    /**
     * The SDK's `before_breadcrumb`, and the same rule applied to each
     * breadcrumb already on an event: its message and its data, redacted.
     *
     * @param  Breadcrumb  $breadcrumb  as the SDK recorded it
     */
    public static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $redactor = new SecretRedactor;
        $message = $breadcrumb->getMessage();

        if ($message !== null) {
            $breadcrumb = $breadcrumb->withMessage(self::text($redactor, $message));
        }

        foreach ($breadcrumb->getMetadata() as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $name, self::value($redactor, $value));
        }

        return $breadcrumb;
    }

    /**
     * The request as it may leave: method, the route's template, two headers.
     *
     * @param  array<string, mixed>  $request  the SDK's request interface
     * @return array<string, mixed>
     */
    private static function request(array $request): array
    {
        if ($request === []) {
            return [];
        }

        $kept = [];

        if (is_string($request['method'] ?? null)) {
            $kept['method'] = $request['method'];
        }

        $url = self::template($request['url'] ?? null);

        if ($url !== null) {
            $kept['url'] = $url;
        }

        $headers = [];

        foreach (is_array($request['headers'] ?? null) ? $request['headers'] : [] as $name => $value) {
            if (in_array(strtolower((string) $name), self::HEADERS, true)) {
                $headers[(string) $name] = $value;
            }
        }

        if ($headers !== []) {
            $kept['headers'] = $headers;
        }

        return $kept;
    }

    /**
     * The scheme and host of the URL the SDK recorded, followed by the
     * matched route's template, or null when there is no route to name.
     *
     * The host stays: it says whether the dashboard, the API or a
     * documentation domain broke. The path is the template only.
     */
    private static function template(mixed $url): ?string
    {
        $route = app()->bound('request') ? app('request') : null;
        $route = $route instanceof Request ? $route->route() : null;

        if (! $route instanceof Route || ! is_string($url)) {
            return null;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        if (! is_string($scheme) || ! is_string($host)) {
            return null;
        }

        return $scheme.'://'.$host.(is_int($port) ? ':'.$port : '').'/'.ltrim($route->uri(), '/');
    }

    /** One string, with credentials and email addresses replaced. */
    private static function text(SecretRedactor $redactor, string $text): string
    {
        return $redactor->scrub((string) preg_replace(self::EMAIL_PATTERN, self::EMAIL, $text));
    }

    /**
     * A value of any shape, its strings redacted at every depth.
     *
     * Not {@see SecretRedactor::scrubArray()}: that blanks a sensitive key's
     * value and scrubs strings, but it has no email rule, and the email rule
     * must reach nested values too.
     */
    private static function value(SecretRedactor $redactor, mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return self::text($redactor, $value);
        }

        if (! is_array($value)) {
            return $value;
        }

        // A structure nested deeper than this is a dumped object graph; drop it.
        if ($depth >= 8) {
            return SecretRedactor::MARKER;
        }

        $scrubbed = [];

        foreach ($redactor->scrubArray($value) as $key => $inner) {
            $scrubbed[$key] = self::value($redactor, $inner, $depth + 1);
        }

        return $scrubbed;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function values(SecretRedactor $redactor, array $values): array
    {
        $scrubbed = self::value($redactor, $values);

        return is_array($scrubbed) ? $scrubbed : [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    private static function strings(SecretRedactor $redactor, array $values): array
    {
        $strings = [];

        foreach ($values as $key => $value) {
            $strings[(string) $key] = self::text($redactor, is_scalar($value) ? (string) $value : '');
        }

        return $strings;
    }
}
