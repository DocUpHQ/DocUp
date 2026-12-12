<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\IncomingWebhookDelivery;
use App\Models\WebhookDelivery;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Webhooks\DeliveryLedger;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * `docup:webhooks:prune` — §20.3's 30-day retention on webhook deliveries,
 * both directions.
 *
 * 🛑 This command is what bounds §8.19.3's weaker replay guarantee, and the
 * direction of the trade-off is worth stating where somebody tuning the
 * number will see it:
 *
 *   - A **longer** retention makes replay protection stronger and the table
 *     larger. §20 caps it at 90 days.
 *   - A **shorter** one makes the table smaller and the window in which a
 *     captured delivery can be replayed shorter to wait out. §20 floors it
 *     at 7 days, and the floor is the point: below it, "delivery-id
 *     uniqueness" stops being a replay defence and becomes a de-duplicator.
 *
 * See {@see DeliveryLedger} for what a successful replay
 * actually achieves, which is less than it sounds.
 *
 * 🛑 **Both directions, one command, one number**, added in Phase 33 with
 * §8.19.4's outgoing deliveries. §20.3 has a single "Webhook deliveries" row
 * — 30 days, floor 7, ceiling 90, "including replay payloads" — so a second
 * command with a second configuration key would be the "scattered, mutually
 * inconsistent retention numbers" §8.22.8 exists to prevent. The outgoing log
 * is also the more sensitive of the two: an incoming row holds a delivery id,
 * while an outgoing one holds the event body that was sent.
 */
final class PruneWebhookDeliveriesCommand extends Command
{
    protected $signature = 'docup:webhooks:prune
        {--dry-run : Report what would be removed without removing it}
        {--json : Machine-readable output}';

    protected $description = 'Remove webhook deliveries past the SPEC 20.3 retention window';

    /** Remove webhook deliveries past the §20.3 retention window. */
    public function handle(OrganisationContext $context): int
    {
        /*
         * 🛑 Clamped to §20.3's stated range rather than trusted, and clamped
         * in ONE place since Phase 35: an operator who sets 1 has not disabled
         * a cache, they have disabled a security control, and the floor is in
         * the specification precisely so that it is not a matter of taste.
         *
         * §8.22.8's one configuration block applies the bounds and reports the
         * clamp; this used to hold its own `max(7, min(90, …))` beside a
         * default of its own, which is two places for one number.
         */
        $days = app(Retention::class)->days(RetentionClass::WebhookDeliveries);

        $cutoff = now()->subDays($days);

        // Installation-wide by declaration; retention spans every tenant and
        // §8.2.1's context throws rather than defaulting.
        $context->spanAllOrganisations();

        $incoming = IncomingWebhookDelivery::query()->where('received_at', '<', $cutoff);

        /*
         * 🛑 Swept on `created_at`, not on `delivered_at` or
         * `dead_lettered_at`: a delivery still retrying has neither, and a
         * sweep keyed on a terminal timestamp would retain the pending ones
         * for ever — which is every delivery to a destination that stopped
         * answering, the exact rows most likely to carry a body somebody
         * wants gone.
         */
        $outgoing = WebhookDelivery::query()->where('created_at', '<', $cutoff);

        if ($this->option('dry-run') === true) {
            $incomingCount = $incoming->count();
            $outgoingCount = $outgoing->count();

            $this->line($this->option('json') === true
                ? (string) json_encode([
                    'would_remove' => $incomingCount + $outgoingCount,
                    'would_remove_incoming' => $incomingCount,
                    'would_remove_outgoing' => $outgoingCount,
                    'retention_days' => $days,
                ], JSON_THROW_ON_ERROR)
                : sprintf(
                    '%d incoming and %d outgoing deliveries older than %d days',
                    $incomingCount,
                    $outgoingCount,
                    $days,
                ));

            return self::SUCCESS;
        }

        /*
         * Chunked rather than one `DELETE`, because a busy installation's
         * thirty-first day can be hundreds of thousands of rows and a
         * single statement would hold a lock long enough for the webhook
         * endpoint — which INSERTs into this table on every delivery — to
         * start timing out. A retention sweep that makes the product
         * unavailable is worse than one that takes a minute.
         */
        $removedIncoming = $this->sweep($incoming);
        $removedOutgoing = $this->sweep($outgoing);

        $this->line($this->option('json') === true
            ? (string) json_encode([
                'removed' => $removedIncoming + $removedOutgoing,
                'removed_incoming' => $removedIncoming,
                'removed_outgoing' => $removedOutgoing,
                'retention_days' => $days,
            ], JSON_THROW_ON_ERROR)
            : sprintf(
                '%d incoming and %d outgoing deliveries removed (retention %d days)',
                $removedIncoming,
                $removedOutgoing,
                $days,
            ));

        return self::SUCCESS;
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @return int how many rows were removed
     */
    private function sweep(Builder $query): int
    {
        $removed = 0;

        do {
            $batch = $query->limit(1000)->delete();
            $removed += $batch;
        } while ($batch > 0);

        return $removed;
    }
}
