<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

use App\Artifacts\Publisher;
use App\Artifacts\PublishOutcome;
use App\Models\Build;
use App\Models\DriftEvent;
use App\Models\ProjectVersion;
use App\Support\Uuid;

/**
 * §8.8.7's held changes, decided by a person (RM-366).
 *
 * A `manual` version, which every release-kind version is by default, does
 * not publish a change in what it serves: {@see Publisher} records a
 * `pending` drift event and holds the build. {@see Promotion::approve()} was
 * the only way to release it and nothing called it, so a held upload stayed
 * held for good. This is what the API and the dashboard call.
 *
 * 🛑 **Only the newest held change is decided.** Each held upload records its
 * own pending event, and approving an older one would publish a composition
 * nobody is looking at, since the publish resolves what is newest. So the
 * newest is the one approved or rejected, and any older pending events of the
 * same version are rejected with the reason "superseded", which keeps every
 * event decided and the audit trail whole.
 *
 * 🛑 **Approving publishes at once.** An approval only opens the gate for the
 * next publish ({@see DriftGate::approvedPending()}), and for an upload there
 * is no next publish coming: the held build is published here, through
 * {@see Publisher::publishExistingBuild()}, so the gate, the manifest and the
 * audit are the ordinary publish's.
 */
final readonly class HeldChanges
{
    /** The reason recorded on an older held change when a newer one is decided. */
    public const string SUPERSEDED = 'superseded by a later change';

    /**
     * @param  Promotion  $promotion  records each decision and audits it
     * @param  Publisher|null  $publisher  null for the container's
     */
    public function __construct(
        private Promotion $promotion = new Promotion,
        private ?Publisher $publisher = null,
    ) {}

    /** The newest change waiting for approval on this version, or null when none is. */
    public function waiting(ProjectVersion $version): ?DriftEvent
    {
        return DriftEvent::query()
            ->where('project_version_id', $version->id)
            ->where('state', 'pending')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Approve the newest held change and publish it.
     *
     * @param  string|null  $actorId  raw 16 bytes
     * @return PublishOutcome|null the publish, or null when the change named no build to publish,
     *                             in which case the approval stands for the version's next publish
     *
     * @throws HeldChangeMissing when nothing is held on the version
     */
    public function approve(ProjectVersion $version, ?string $actorId, string $reason = ''): ?PublishOutcome
    {
        $event = $this->decideNewest($version, $actorId, approve: true, reason: $reason);
        $build = $this->buildOf($event);

        if (! $build instanceof Build) {
            return null;
        }

        return ($this->publisher ?? app(Publisher::class))->publishExistingBuild($version->refresh(), $build, $actorId);
    }

    /**
     * Reject the newest held change. Nothing is published; the version keeps
     * serving what it serves.
     *
     * @param  string|null  $actorId  raw 16 bytes
     *
     * @throws HeldChangeMissing when nothing is held on the version
     */
    public function reject(ProjectVersion $version, ?string $actorId, string $reason = ''): void
    {
        $this->decideNewest($version, $actorId, approve: false, reason: $reason);
    }

    /** @throws HeldChangeMissing */
    private function decideNewest(ProjectVersion $version, ?string $actorId, bool $approve, string $reason): DriftEvent
    {
        $newest = $this->waiting($version) ?? throw new HeldChangeMissing('Nothing is waiting for approval on this version.');

        foreach (DriftEvent::query()
            ->where('project_version_id', $version->id)
            ->where('state', 'pending')
            ->whereKeyNot($newest->id)
            ->get() as $older) {
            $this->promotion->reject($older, $actorId, self::SUPERSEDED);
        }

        $approve
            ? $this->promotion->approve($newest, $actorId, $reason)
            : $this->promotion->reject($newest, $actorId, $reason);

        return $newest;
    }

    /**
     * The build the held change would serve: the primary mount's, or else
     * the first mount's that names one (§8.8.8 records each mount's build).
     */
    private function buildOf(DriftEvent $event): ?Build
    {
        $mounts = $event->changes_json['mounts'] ?? [];
        $ids = [];

        foreach (is_array($mounts) ? $mounts : [] as $change) {
            $id = is_array($change) && is_array($change['after'] ?? null) ? ($change['after']['build_id'] ?? null) : null;

            if (is_string($id) && $id !== '') {
                ($change['mount_path'] ?? null) === '' ? array_unshift($ids, $id) : $ids[] = $id;
            }
        }

        foreach ($ids as $id) {
            $build = Build::query()->find(Uuid::toBytes($id));

            if ($build instanceof Build) {
                return $build;
            }
        }

        return null;
    }
}
