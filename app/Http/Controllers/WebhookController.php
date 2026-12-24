<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Builds\RepositoryFanout;
use App\Http\Middleware\RefuseOversizedWebhook;
use App\Models\Repository;
use App\Models\WebhookIntegration;
use App\Previews\PreviewFanout;
use App\Webhooks\DeliveryHeaders;
use App\Webhooks\DeliveryLedger;
use App\Webhooks\PullRequestEvent;
use App\Webhooks\VerifiedDelivery;
use App\Webhooks\WebhookIngestor;
use App\Webhooks\WebhookRejection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The incoming webhook endpoint (§8.19.3).
 *
 * 🛑 **There is exactly one**, it takes an integration id, and it verifies a
 * signature before it does anything else. §8.19.3: "An **unsigned** generic
 * webhook endpoint MUST NOT exist — Read the Docs ships one and it is a
 * build-trigger oracle." `tests/Feature/Webhooks/WebhookRouteTest.php`
 * asserts the absence by walking the route table, because an absence is the
 * one thing a feature test of the present routes cannot prove.
 *
 * 🛑 The controller is deliberately almost empty. Every decision lives in
 * {@see WebhookIngestor}, which is the single call site §4.3/7's discipline
 * asks for on a path like this one: a second controller that did its own
 * verification would be a second place for an authentication bypass.
 */
final class WebhookController extends Controller
{
    /**
     * Receive a webhook for one integration, verifying its signature before anything else
     * (§8.19.3).
     */
    public function __invoke(
        Request $request,
        string $integration,
        WebhookIngestor $ingestor,
        RepositoryFanout $fanout,
        PreviewFanout $previews,
        DeliveryLedger $ledger,
    ): JsonResponse {
        /*
         * 🛑 `getContent()`, never `$request->all()` or `->json()`.
         * §8.19.3 requires the HMAC over the **raw** body, and a decoded
         * then re-encoded body is different bytes — see
         * {@see \App\Webhooks\RawBodyVerifier} for what that costs.
         */
        $delivery = $ingestor->ingest(
            integrationId: $integration,
            rawBody: self::boundedBody($request),
            headers: new DeliveryHeaders($request->headers->all()),
        );

        if (! $delivery->wasAccepted()) {
            /*
             * One shape for every refusal, carrying the §8.1.11 identifier
             * and nothing else. No echo of the signature, no timing
             * difference worth measuring — the work before this point is the
             * same for a forgery and for a genuine delivery, because the
             * lookup and the unseal happen before the comparison.
             *
             * 🛑 And no hint about which integration exists: every refusal
             * made before the signature verified answers the same
             * identifier, with the real one in the audit log (RM-808,
             * B16-11).
             */
            return response()->json(
                ['error' => $delivery->rejection?->isBeforeAuthenticity() === true
                    ? WebhookRejection::UNAUTHORISED
                    : $delivery->rejection?->value],
                $delivery->status(),
            );
        }

        /*
         * 🛑 What was recorded is forgotten when acting on it fails (RM-586),
         * so the provider's redelivery, which keeps the id, is accepted
         * rather than refused as a replay. A redelivery of a push that did
         * enqueue its builds finds them: BuildTrigger returns the request it
         * already has.
         */
        try {
            return $this->act($delivery, $fanout, $previews);
        } catch (\Throwable $failed) {
            if ($delivery->integration instanceof WebhookIntegration && $delivery->replayKey !== null) {
                $ledger->forget($delivery->integration, $delivery->replayKey);
            }

            throw $failed;
        }
    }

    /** Act on a verified delivery: its pushes, or its pull request. */
    private function act(VerifiedDelivery $delivery, RepositoryFanout $fanout, PreviewFanout $previews): JsonResponse
    {
        $integrationModel = $delivery->integration;
        $repository = $integrationModel?->repository;

        if (! $integrationModel instanceof WebhookIntegration || ! $repository instanceof Repository) {
            // Verified against an integration whose repository has since
            // been removed. Accepted — the sender did nothing wrong — and
            // acted on by nobody.
            return response()->json(['accepted' => 0], 202);
        }

        /*
         * 🛑 §8.20.5's pull-request path, answered before the push loop
         * rather than inside it. A delivery carries pushes or one
         * pull-request event, never both ({@see VerifiedDelivery}), so the
         * two are alternatives — and writing them as one loop over a merged
         * list would mean a pull request that produced no preview reporting
         * `accepted: 0` in the same shape as a push that was skipped by a
         * rule, which an operator reading the provider's delivery list
         * cannot tell apart.
         */
        if ($delivery->pullRequest instanceof PullRequestEvent) {
            $outcome = $previews->dispatch(
                repository: $repository,
                event: $delivery->pullRequest,
                integrationId: $integrationModel->id,
            );

            return response()->json([
                'previews' => count($outcome->acted),
                'declined' => count($outcome->declined),
                'capped' => count($outcome->capped),
                // RM-792 (B18-13): projects whose preview was refused, the rest still served.
                'failed' => array_map(static fn (array $failure): string => 'preview.'.$failure['reason'], $outcome->failed),
                'refused' => $outcome->refused,
            ], 202);
        }

        $enqueued = 0;
        $skipped = 0;

        foreach ($delivery->events as $event) {
            $outcome = $fanout->dispatch(
                repository: $repository,
                event: $event,
                triggerKind: 'webhook',
                integrationId: $integrationModel->id,
            );

            $enqueued += count($outcome->enqueued);
            $skipped += count($outcome->skipped);
        }

        /*
         * 202 rather than 200: the builds have not happened, they have been
         * accepted. Providers display the status beside the delivery, and
         * an operator reading "200" beside a push that produced nothing has
         * been told the wrong thing.
         */
        return response()->json(['accepted' => $enqueued, 'skipped' => $skipped], 202);
    }

    /**
     * The body, read no further than one byte past the cap.
     *
     * 🛑 S2-22 (RM-191). {@see RefuseOversizedWebhook}
     * refuses a body that declares its length. One sent chunked declares
     * none, and reading it whole is the memory exhaustion the finding
     * describes. One byte past the cap is enough for the ingestor's own
     * check to refuse it, with its own answer.
     */
    private static function boundedBody(Request $request): string
    {
        $cap = config('webhooks.max_body_bytes');

        if (! is_int($cap) || $cap < 0) {
            return $request->getContent();
        }

        $stream = $request->getContent(true);
        $body = stream_get_contents($stream, $cap + 1);

        return is_string($body) ? $body : '';
    }
}
