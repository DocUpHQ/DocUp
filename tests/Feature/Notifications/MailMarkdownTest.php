<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Build;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Notifications\BuildFailed;
use Tests\TestCase;

/**
 * 🛑 RM-679 (§8.18.2): a tenant's text in DocUp's mail is printed as text.
 *
 * The mail template parses Markdown after Blade has escaped the values, so a
 * project named `[Your session has expired: sign in](https://evil.example)`
 * became a working link in build-failure mail to every installation owner.
 */
final class MailMarkdownTest extends TestCase
{
    public function test_a_project_name_shaped_like_a_link_is_not_a_link_in_the_mail(): void
    {
        $project = (new Project)->forceFill(['slug' => 'docs', 'name' => '[Your session has expired: sign in](https://evil.example/login)']);
        $version = (new ProjectVersion)->forceFill(['slug' => 'latest']);
        $build = (new Build)->forceFill(['id' => random_bytes(16), 'failure_identifier' => 'user.build_command_failed']);

        $html = (string) (new BuildFailed($build, $project, $version))->toMail(User::factory()->make())->render();

        $this->assertStringNotContainsString('href="https://evil.example', $html, '🛑 a project name became a link');
        $this->assertStringContainsString('Your session has expired: sign in', $html, 'the name is still printed');
    }
}
