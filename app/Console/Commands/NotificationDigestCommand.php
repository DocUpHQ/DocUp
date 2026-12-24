<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\NotificationDigestItem;
use App\Models\User;
use App\Notifications\DigestCadence;
use App\Notifications\DigestOutcome;
use App\Notifications\Notifications;
use App\Notifications\Suppressions;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `docup:notifications:digest` — §8.18.4's digests.
 *
 * 🛑 **Suppression is re-asked here, not inherited from the deferral.** A
 * digest item was queued when the event happened and is sent hours or days
 * later; an unsubscribe or a bounce in between must stop it, and a digest that
 * trusted the gate it passed on the way in would be the one mail an
 * unsubscribe cannot reach. {@see Notifications::dispatch()} asks in the other
 * order for the same reason — see the note on that class.
 *
 * 🛑 **Claimed by a conditional UPDATE before the send**, like
 * {@see OutgoingWebhooks::attempt()}. Two ticks of this
 * command overlapping — a slow SMTP server and a five-minute schedule — would
 * otherwise each read the same unsent items and mail the summary twice. The
 * claim makes the duplicate impossible rather than unlikely.
 *
 * 🛑 **Marked sent even when the mail throws.** The alternative is a digest
 * that retries for ever against a dead mailbox, which is the hammering
 * {@see Suppressions} exists to stop; the bounce is
 * recorded by {@see Notifications} and the next digest will find the address
 * suppressed.
 */
final class NotificationDigestCommand extends Command
{
    protected $signature = 'docup:notifications:digest
        {--cadence=daily : Which SPEC 8.18.4 cadence to send (daily or weekly)}
        {--limit=5000 : How many held items to drain on this tick}
        {--json : Machine-readable output}';

    protected $description = 'Send the notification digests that are due';

    /** Send the §8.18.4 notification digests that are due. */
    public function handle(OrganisationContext $context, Notifications $notifications): int
    {
        // Installation-wide by declaration: a digest spans every tenant, and
        // §8.2.1's context throws rather than defaulting to one.
        $context->spanAllOrganisations();

        $cadence = DigestCadence::tryFrom((string) $this->option('cadence'));

        if ($cadence === null || ! $cadence->isDeferred()) {
            $this->components->error(sprintf(
                'Unknown or immediate cadence. Deferred cadences: %s.',
                implode(', ', array_map(
                    static fn (DigestCadence $case): string => $case->value,
                    array_filter(
                        DigestCadence::cases(),
                        static fn (DigestCadence $case): bool => $case->isDeferred(),
                    ),
                )),
            ));

            return self::FAILURE;
        }

        $limit = max(1, min(50_000, (int) $this->option('limit')));

        /** @var list<NotificationDigestItem> $held */
        $held = NotificationDigestItem::query()
            ->whereNull('sent_at')
            ->where('digest', $cadence->value)
            ->where('created_at', '<=', now()->subHours($cadence->hours()))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all();

        $byUser = [];

        foreach ($held as $item) {
            $byUser[$item->user_id][] = $item;
        }

        $sent = 0;
        $failed = 0;
        $suppressed = 0;
        $drained = 0;

        foreach ($byUser as $userId => $items) {
            $claimed = $this->claim($items);

            if ($claimed === []) {
                continue;   // another tick took them; see the note on the class
            }

            $drained += count($claimed);

            $user = User::query()->whereKey($userId)->first();

            if (! $user instanceof User) {
                continue;   // the account went; the items are drained, not resent
            }

            /*
             * 🛑 Each item against its own event and organisation (RM-638,
             * §8.18.4). Only the first was checked: when its event was the one
             * unsubscribed from, the whole digest was dropped with the other
             * items already marked sent; otherwise the unsubscribed event was
             * mailed. A digest is suppressed only when nothing is left.
             */
            $kept = array_values(array_filter(
                $claimed,
                // And only what the person may still be told (RM-671): access can go while an item waits.
                static fn (NotificationDigestItem $item): bool => ! $notifications->isSuppressed($item->event, $user, $item->organisation_id)
                    && $notifications->mayStillHear($user, $item->event, $item->organisation_id, $item->project_id),
            ));

            if ($kept === []) {
                $suppressed++;

                continue;
            }

            $outcome = $notifications->sendDigest($user, $cadence, $kept);

            if ($outcome === DigestOutcome::NotSent) {
                // RM-677: the mail server never took it, so these are owed again, and the run goes on.
                $this->release($claimed);
                $failed++;

                continue;
            }

            if ($outcome === DigestOutcome::RecipientRefused) {
                $suppressed++;

                continue;
            }

            $sent++;
        }

        $this->line($this->option('json') === true
            ? (string) json_encode([
                'cadence' => $cadence->value,
                'sent' => $sent,
                'failed' => $failed,
                'suppressed' => $suppressed,
                'items' => $drained,
            ], JSON_THROW_ON_ERROR)
            : sprintf(
                '%s digest: %d sent, %d not sent and kept, %d suppressed, %d items drained',
                $cadence->value,
                $sent,
                $failed,
                $suppressed,
                $drained,
            ));

        return self::SUCCESS;
    }

    /**
     * Give claimed items back, so the next run sends them (RM-677).
     *
     * @param  list<NotificationDigestItem>  $items
     */
    private function release(array $items): void
    {
        DB::table('notification_digest_items')
            ->whereIn('id', array_map(static fn (NotificationDigestItem $item): string => $item->id, $items))
            ->update(['sent_at' => null, 'updated_at' => now()]);
    }

    /**
     * Take ownership of those of these items nobody else has, and return them.
     *
     * 🛑 Locked, then claimed, in one transaction. The claim was a bare
     * UPDATE that returned nothing when it took fewer rows than it was given:
     * a second run that read one more item than the first claimed that item,
     * returned nothing, and the item was marked sent and never mailed
     * (RM-802, B25-10). The rows still unclaimed are locked first, so the
     * update takes exactly those; if it does not, nothing is claimed.
     *
     * @param  list<NotificationDigestItem>  $items
     * @return list<NotificationDigestItem>
     */
    private function claim(array $items): array
    {
        $ids = array_map(static fn (NotificationDigestItem $item): string => $item->id, $items);

        try {
            return DB::transaction(static function () use ($items, $ids): array {
                /** @var list<string> $free */
                $free = DB::table('notification_digest_items')
                    ->whereIn('id', $ids)
                    ->whereNull('sent_at')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if ($free === []) {
                    return [];
                }

                $claimed = DB::table('notification_digest_items')
                    ->whereIn('id', $free)
                    ->whereNull('sent_at')
                    ->update(['sent_at' => now(), 'updated_at' => now()]);

                if ($claimed !== count($free)) {
                    throw new \UnexpectedValueException('digest items were claimed elsewhere');
                }

                return array_values(array_filter(
                    $items,
                    static fn (NotificationDigestItem $item): bool => in_array($item->id, $free, true),
                ));
            });
        } catch (\UnexpectedValueException) {
            return [];
        }
    }
}
