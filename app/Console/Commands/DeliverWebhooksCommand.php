<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\WebhookEndpoint;
use App\Webhooks\Outgoing\EndpointSecrets;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Console\Command;

/**
 * `docup:webhooks:deliver` — §8.19.4's retry sweep.
 *
 * 🛑 **Why a sweeper exists at all**, given that a failed attempt also
 * re-dispatches itself with a delay: a job scheduled six hours out is a job
 * that can be lost. A queue flushed during a deploy, a worker killed
 * mid-release, a Valkey restart with no persistence — any of those turns a
 * `pending` delivery with a past `next_attempt_at` into a row nothing will
 * ever look at again. That is a silent failure of the mechanism retries exist
 * to provide, and §8.19.4 asks for retries, not for retries when the queue
 * happens to have survived.
 *
 * The delivery row is therefore the source of truth and this is what reads
 * it. {@see OutgoingWebhooks::attempt()}'s conditional claim is what makes
 * the belt and the braces safe to wear together.
 *
 * It also closes §8.19.4's rotation overlap by the clock rather than by
 * anybody remembering: an expired `previous_*` envelope is cleared on the
 * same tick that looks for due deliveries.
 */
final class DeliverWebhooksCommand extends Command
{
    protected $signature = 'docup:webhooks:deliver
        {--limit=250 : How many due deliveries to dispatch on this tick}
        {--json : Machine-readable output}';

    protected $description = 'Dispatch the SPEC 8.19.4 webhook deliveries that are due';

    /** Dispatch the §8.19.4 webhook deliveries that are due. */
    public function handle(
        OrganisationContext $context,
        OutgoingWebhooks $webhooks,
        EndpointSecrets $secrets,
    ): int {
        // Installation-wide by declaration: delivery spans every tenant, and
        // §8.2.1's context throws rather than defaulting to one.
        $context->spanAllOrganisations();

        $limit = (int) $this->option('limit');
        $limit = max(1, min(5000, $limit));

        $dispatched = $webhooks->drainDue($limit);

        $closed = 0;

        /** @var WebhookEndpoint $endpoint */
        foreach (WebhookEndpoint::query()->whereNotNull('previous_ciphertext')->cursor() as $endpoint) {
            if ($endpoint->hasOverlappingSecret()) {
                continue;
            }

            $secrets->forgetExpiredOverlap($endpoint);
            $closed++;
        }

        $this->line($this->option('json') === true
            ? (string) json_encode(
                ['dispatched' => $dispatched, 'overlaps_closed' => $closed],
                JSON_THROW_ON_ERROR,
            )
            : sprintf('%d deliveries dispatched, %d rotation overlaps closed', $dispatched, $closed));

        return self::SUCCESS;
    }
}
