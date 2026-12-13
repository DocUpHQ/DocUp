<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Notifications\NotificationAudience;
use App\Notifications\NotificationEvent;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 An event that reaches a project's owners by default names a project
 * (§8.18.2, RM-264).
 *
 * {@see NotificationEvent::defaultAudience()} and
 * {@see NotificationEvent::isProjectScoped()} are two exhaustive matches over
 * the same cases, three screens apart. The owners an event reaches by default
 * come from its project, so an event that defaults to
 * {@see NotificationAudience::ProjectOwners} without being project-scoped has
 * no project to find them in.
 */
final class NotificationEventTest extends TestCase
{
    public function test_every_event_that_reaches_project_owners_names_a_project(): void
    {
        $reaching = array_filter(
            NotificationEvent::cases(),
            static fn (NotificationEvent $event): bool => $event->defaultAudience() === NotificationAudience::ProjectOwners,
        );

        // Not vacuous: build failures alone reach project owners.
        $this->assertContains(NotificationEvent::BuildFailed, $reaching);

        foreach ($reaching as $event) {
            $this->assertTrue($event->isProjectScoped(), "{$event->value} reaches a project's owners and names no project");
        }
    }
}
