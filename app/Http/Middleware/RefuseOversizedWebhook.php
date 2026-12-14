<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\WebhookController;
use App\Webhooks\WebhookRejection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse a webhook delivery that declares a body over the cap, before
 * anything reads it.
 *
 * 🛑 S2-22 (RM-191). The ingestor's cap ran after
 * {@see WebhookController} had read the whole body,
 * and before that the global TrimStrings and ConvertEmptyStringsToNull
 * decode a JSON body to walk its strings. An unauthenticated client could
 * make a worker buffer a body up to the memory limit, and the request then
 * died with a fatal error instead of a refusal. This runs globally and
 * first, so nothing before it has touched the body.
 *
 * The answer is the ingestor's own `webhook.body_too_large`, with its
 * status (401), so the refusal is the same whichever of the two makes it.
 * It is decided before the integration id is looked at, so it says nothing
 * about whether the id exists. A body sent without a `Content-Length`
 * (chunked) is bounded by the controller's read instead.
 */
final class RefuseOversizedWebhook
{
    /** The webhook route's path, without the leading slash, for Request::is(). */
    public const PATH = '_/webhook/*';

    /**
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        if (! $request->is(self::PATH)) {
            return $next($request);
        }

        $cap = config('webhooks.max_body_bytes');
        $declared = $request->headers->get('Content-Length');

        if (is_int($cap) && is_string($declared) && ctype_digit($declared) && (strlen($declared) > 18 || (int) $declared > $cap)) {
            $rejection = WebhookRejection::BodyTooLarge;

            return new JsonResponse(['error' => $rejection->value], $rejection->status());
        }

        return $next($request);
    }
}
