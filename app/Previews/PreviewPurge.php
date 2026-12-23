<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Models\ProjectVersion;
use App\Models\VersionPreview;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * §8.20.4's second half: "artifacts deleted 7 days later".
 *
 * The first half happens at closure — {@see PreviewVersions::close()}
 * deactivates the version and writes the deadline. This is what reads it.
 *
 * 🛑 **A wipe, not a delete, and the row stays.** §8.20.4 asks for the
 * *artifacts* to go; the version is already inactive, so its URLs already
 * answer 404. Deleting the version would soft-delete it, §8.22.6's recovery
 * window would later hard-purge it, and `version_previews.project_version_id`
 * cascades — so the record that this pull request ever had a preview, which
 * the audit trail references by id, would disappear with the bytes. The
 * bytes are what §8.20.4 is about.
 *
 * 🛑 **{@see VersionOperations::wipe()} rather than the reaper directly.**
 * §4.3's one-write-path invariant covers the artifact tree, and `wipe()` is
 * also the only thing that clears the published pointer *before* the bytes
 * go. The other order leaves a window where the version is published and
 * its artifacts are not — a 502 from the edge rather than a 404, because
 * the handoff points at a file the store no longer has. A preview is
 * published (§8.20.1 gives it `publish_mode = auto`), so that window is
 * reachable here and not hypothetical.
 */
final readonly class PreviewPurge
{
    /**
     * @param  VersionOperations  $versions  renames and bulk changes to versions (§8.6.6, §8.6.7)
     * @param  OrganisationContext  $context  reads across organisations, and then within the one in
     *                                        question
     */
    public function __construct(
        private VersionOperations $versions,
        private OrganisationContext $context,
    ) {}

    /**
     * Purge every preview whose deadline has passed.
     *
     * 🛑 Spans organisations, because a sweep that ran inside one tenant's
     * context would purge one tenant's previews — and §8.2.1's context
     * throws rather than defaulting, so the failure would be an exception on
     * a schedule rather than a silent omission. Each preview is then handled
     * inside {@see OrganisationContext::withinOrganisation()}, so every query
     * it makes is scoped normally.
     *
     * 🛑 **`withinOrganisation()` and not `for()` then `forget()`**, which is
     * what the first version did. `forget()` leaves the *caller* undeclared,
     * so the next tenant-scoped query anywhere in the process throws
     * `TenancyContextMissing` — from a command that is itself fine, having
     * finished its work. `withinOrganisation()` restores whatever was
     * declared before, which is the behaviour `TenancyScopeTest` already
     * calls out: "restoration matters more than it looks".
     *
     * @param  \DateTimeInterface|null  $now  the deadline to compare against
     * @return list<VersionPreview> the previews purged by this run
     */
    public function sweep(?\DateTimeInterface $now = null): array
    {
        return $this->sweepReporting($now)['purged'];
    }

    /**
     * Close every open preview with no delivery for the idle window.
     *
     * 🛑 The `closed` delivery is the only other way a preview closes, and a
     * provider does not resend one DocUp missed while it was down. Such a
     * preview stayed public, with its files held from collection, for ever
     * (RM-792, B18-15). Closed here, its purge window starts as any other's,
     * and a later push to a pull request that is still open opens it again.
     *
     * @param  \DateTimeInterface|null  $now  the moment to measure the idle window back from
     * @return list<VersionPreview> the previews closed
     */
    public function closeIdle(?\DateTimeInterface $now = null): array
    {
        $at = $now === null ? Carbon::now() : Carbon::instance($now);
        $before = $at->copy()->subDays(app(Retention::class)->days(RetentionClass::PreviewIdle));

        /** @var list<VersionPreview> $idle */
        $idle = $this->context->acrossAllOrganisations(
            static fn (): array => array_values(
                VersionPreview::query()
                    ->where('state', 'open')
                    ->where('updated_at', '<=', $before)
                    ->orderBy('updated_at')
                    ->orderBy('id')
                    ->get()
                    ->all(),
            ),
        );

        $closed = [];

        foreach ($idle as $preview) {
            $this->context->withinOrganisation(
                $preview->organisation_id,
                static fn (): PreviewOutcome => app(PreviewVersions::class)->close($preview, $at),
            );

            $closed[] = $preview;
        }

        return $closed;
    }

    /**
     * The sweep, with the previews it could not purge.
     *
     * 🛑 One preview's failure is reported and the sweep goes on. It ended
     * the command at the first preview whose files could not be deleted, and
     * every night began with that same row, so no later preview of any
     * organisation was ever purged (RM-792, B18-14).
     *
     * @param  \DateTimeInterface|null  $now  the deadline to compare against
     * @return array{purged: list<VersionPreview>, failed: list<array{preview: VersionPreview, error: string}>}
     */
    public function sweepReporting(?\DateTimeInterface $now = null): array
    {
        $deadline = $now === null ? Carbon::now() : Carbon::instance($now);

        /** @var list<VersionPreview> $due */
        $due = $this->context->acrossAllOrganisations(
            static fn (): array => array_values(
                VersionPreview::query()
                    ->where('state', 'closed')
                    ->whereNotNull('artifacts_purge_after')
                    ->where('artifacts_purge_after', '<=', $deadline)
                    ->whereNull('artifacts_purged_at')
                    ->orderBy('artifacts_purge_after')
                    ->orderBy('id')
                    ->get()
                    ->all(),
            ),
        );

        $purged = [];
        $failed = [];

        foreach ($due as $preview) {
            try {
                /** @var VersionPreview $done */
                $done = $this->context->withinOrganisation(
                    $preview->organisation_id,
                    fn (): VersionPreview => $this->purge($preview, $deadline),
                );

                $purged[] = $done;
            } catch (\Throwable $failure) {
                Log::error('a closed preview\'s artifacts could not be purged', [
                    'preview' => Uuid::toText($preview->id),
                    'exception' => $failure,
                ]);

                $failed[] = ['preview' => $preview, 'error' => $failure->getMessage()];
            }
        }

        return ['purged' => $purged, 'failed' => $failed];
    }

    /**
     * One preview's artifacts.
     *
     * 🛑 `artifacts_purged_at` is written whether or not a version was found.
     * A preview whose version has already gone — an operator deleted the
     * project version, §8.6.15's rule fired, a restore went sideways — has
     * no artifacts left to discard, and leaving the field null would put it
     * back in the next sweep's result set for ever. The marker records that
     * the deadline was honoured, not that bytes were found.
     */
    private function purge(VersionPreview $preview, Carbon $at): VersionPreview
    {
        $version = $preview->version;
        $discarded = 0;

        if ($version instanceof ProjectVersion) {
            $discarded = $this->versions->wipe($version);
        }

        $preview->forceFill(['artifacts_purged_at' => $at])->save();

        Audit::record(
            action: 'preview.artifacts_purged',
            actorType: ActorType::System,
            subjectType: 'version_preview',
            subjectId: $preview->id,
            organisationId: $preview->organisation_id,
            payload: [
                'provider' => $preview->provider,
                'repository' => $preview->repository_full_name,
                'number' => $preview->number,
                'closed_at' => $preview->closed_at?->toIso8601String(),
                'builds_discarded' => $discarded,
                'version_present' => $version instanceof ProjectVersion,
            ],
        );

        return $preview;
    }
}
