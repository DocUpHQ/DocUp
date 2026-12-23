<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Jobs;

use App\Auth\OrganisationContext;
use App\Builds\BuildPipeline;
use App\Builds\LostBuilds;
use App\Builds\Stage;
use App\Models\BuildRequest;
use App\Previews\PreviewProgress;
use App\Support\Uuid;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One recorded build request, handed to the pipeline by a worker.
 *
 * The pipeline's caller when no human is present. It is deliberately thin: the
 * request row already exists and already carries everything the pipeline
 * needs, so the job's whole payload is an id.
 *
 * 🛑 **The id, not the model.** A serialised model would carry a snapshot of
 * the row as it was when the webhook arrived, and the gap between enqueue
 * and execution is exactly where §8.5.4's fourth layer operates: a newer
 * request may have superseded this one, and the pipeline decides that by
 * reading the database rather than by trusting a payload written before the
 * newer request existed. Laravel's `SerializesModels` would re-fetch, but it
 * would re-fetch THROUGH the tenancy scope with no tenant set — which
 * throws, in a worker, where nobody is watching.
 *
 * 🛑 **`tries = 1`.** §8.5.16: "Repository-content and configuration
 * failures MUST NOT be retried automatically. Only infrastructure-classified
 * stages MUST retry, with bounded backoff." The pipeline classifies its own
 * failures and retries the stages that deserve it; a queue-level retry would
 * re-run the whole build for a typo in `conf.py`, twenty-five more times,
 * and §8.5.17's governor counts user-caused failures.
 */
final class RunBuild implements ShouldQueue
{
    use Queueable;

    /** §8.5.16: the pipeline owns retry, not the queue. */
    public int $tries = 1;

    /**
     * 🛑 §8.5.6: the stages own their limits, and this one only stops a job
     * that outlived all of them. Without it the worker applies Laravel's 60
     * seconds and kills itself in the middle of any longer build.
     *
     * Set when the job is queued, because the worker reads it from the
     * payload before it builds the job.
     */
    public int $timeout;

    /**
     * 🛑 **The canonical UUID text, not the raw 16 bytes** — and this is a
     * fix, not a preference.
     *
     * Laravel serialises a queued job and then `json_encode`s the payload. A
     * `BINARY(16)` key is not valid UTF-8, so a job carrying one throws
     * `InvalidPayloadException` **at dispatch** on every real driver. The
     * `sync` driver does not serialise and `Queue::fake()` does not either,
     * so every test of every trigger passed while no webhook-triggered or
     * scheduled build could be enqueued at all; `api-010` in the abuse corpus pins
     * it.
     *
     * Accepting either form keeps all three call sites unchanged, and
     * {@see self::requestId()} still answers in bytes, so what crosses the
     * wire is the only thing that changed.
     */
    private readonly string $requestId;

    /** @param  string  $requestId  the build request, raw 16 bytes; queued as text */
    public function __construct(string $requestId)
    {
        $this->requestId = Uuid::toText($requestId);
        $this->timeout = Stage::longestBuildSeconds();
    }

    /**
     * Run the build request, in its own organisation's context. A request
     * deleted or settled while it waited is not run.
     */
    public function handle(
        BuildPipeline $pipeline,
        OrganisationContext $context,
        PreviewProgress $previews,
    ): void {
        /*
         * The worker has no tenant, so the request is found across all
         * organisations and the context is then set from it — the same
         * shape `App\Auth\ApiTokens` and `App\Webhooks\WebhookIngestor`
         * use, and for the same reason: the tenant is a property of the
         * thing being looked up.
         */
        /** @var BuildRequest|null $request */
        $request = $context->acrossAllOrganisations(
            fn (): ?BuildRequest => BuildRequest::query()->find($this->requestId()),
        );

        if (! $request instanceof BuildRequest) {
            // The request was deleted between enqueue and execution — a
            // project removed, an organisation closed. Nothing to do, and
            // nothing worth failing a job over.
            return;
        }

        if ($request->isTerminal()) {
            // Settled while it waited: superseded by a newer push, or
            // skipped by a rule that fired after this job was queued.
            return;
        }

        $context->for($request->organisation_id);

        $pipeline->run($request);

        /*
         * 🛑 §8.20.5's second half, and the reason it is here rather than in
         * the pipeline is in {@see PreviewProgress}'s own docblock: the
         * build path must not know what a preview is, and this is the one
         * place every settled request passes through.
         *
         * After `run()`, unconditionally, and with no check on its return
         * value. `run()` returns null for several non-failures (§8.5.2's
         * `unchanged`, §8.5.4's deduplication) and a preview whose build was
         * `unchanged` is a preview that is ready — so gating on the build
         * would leave exactly the already-built cases at `pending` forever.
         * {@see PreviewProgress::announce()} decides what, if anything, to
         * post; for an ordinary build it is one attribute read.
         */
        $previews->announce($request->refresh());
    }

    /**
     * Settle what a job that failed had begun (RM-453).
     *
     * 🛑 The queue calls this for an exception the pipeline did not expect, for a
     * job that outlived every limit, and for one it hands out again because its
     * first worker was killed. Without it the build stayed `running`, and its
     * version could not be built again.
     */
    public function failed(?\Throwable $failure = null): void
    {
        $context = app(OrganisationContext::class);

        /** @var BuildRequest|null $request */
        $request = $context->acrossAllOrganisations(
            fn (): ?BuildRequest => BuildRequest::query()->find($this->requestId()),
        );

        if (! $request instanceof BuildRequest || $request->isTerminal()) {
            return;
        }

        $context->withinOrganisation($request->organisation_id, static function () use ($request): void {
            app(LostBuilds::class)->settleRequest($request);
            app(PreviewProgress::class)->announce($request->refresh());
        });
    }

    /**
     * The request's raw key, for the pipeline and for a test asserting WHICH
     * request was enqueued.
     *
     * Converted on read rather than stored, so the payload stays JSON-safe
     * and every existing caller keeps the bytes it expects.
     */
    public function requestId(): string
    {
        return Uuid::toBytes($this->requestId);
    }
}
