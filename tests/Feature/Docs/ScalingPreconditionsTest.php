<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Artifacts\S3ArtifactStore;
use Tests\TestCase;

/**
 * §15.5's multi-replica preconditions, as the operator guide states them
 * (RM-151), held to the code they describe.
 *
 * The guide's "More than one host" table says which preconditions DocUp
 * already meets. Each of those is a claim about the code, and the code can
 * change without anyone rereading the table. Each test here fails when one
 * claim stops being true, so the page cannot go on promising a property the
 * product no longer has.
 */
final class ScalingPreconditionsTest extends TestCase
{
    private function section(): string
    {
        $page = (string) file_get_contents(base_path('docs/operator/docs/operations.md'));
        $start = strpos($page, "## More than one host\n");
        $this->assertNotFalse($start, 'operations.md has no "More than one host" section');

        $end = strpos($page, "\n## ", $start + 1);

        return substr($page, $start, $end === false ? null : $end - $start);
    }

    /** All five of §15.5's preconditions have a row. */
    public function test_the_guide_states_every_precondition_the_specification_names(): void
    {
        $section = $this->section();

        foreach ([
            '| Shared artifact storage |',
            '| One database, one Valkey |',
            '| One scheduler run per task |',
            '| Exactly one runtime-socket holder per build host |',
            '| Shared certificate storage for the edge |',
        ] as $row) {
            $this->assertStringContainsString($row, $section);
        }
    }

    /**
     * "Every scheduled task carries `onOneServer()`." A task added without it
     * runs once per host, which is the double-send the row warns of.
     */
    public function test_every_scheduled_task_runs_on_one_server(): void
    {
        $routes = (string) file_get_contents(base_path('routes/console.php'));

        // Each `Schedule::` call runs to the semicolon that ends it.
        preg_match_all('/^Schedule::[^;]+;/ms', $routes, $tasks);

        $this->assertGreaterThan(0, count($tasks[0]));

        foreach ($tasks[0] as $task) {
            $this->assertStringContainsString('->onOneServer()', $task, strtok($task, "\n") ?: $task);
        }

        $this->assertSame(substr_count($routes, "\nSchedule::"), count($tasks[0]));
    }

    /** "`DOCUP_ARTIFACT_DRIVER=s3` is built." */
    public function test_the_s3_artifact_driver_exists(): void
    {
        $this->assertTrue(class_exists(S3ArtifactStore::class));
        $this->assertStringContainsString('`DOCUP_ARTIFACT_DRIVER=s3`', $this->section());
        $this->assertStringContainsString("'DOCUP_ARTIFACT_DRIVER'", (string) file_get_contents(base_path('config/artifacts.php')));
    }

    /** "The `runner` service mounts the container runtime's socket", and only it. */
    public function test_only_the_runner_holds_the_runtime_socket(): void
    {
        $compose = (string) file_get_contents(base_path('compose.yaml'))
            ."\n".(string) file_get_contents(base_path('compose.builds.yaml'));
        $holders = [];
        $service = null;

        foreach (explode("\n", $compose) as $line) {
            if (preg_match('/^  ([a-z][a-z0-9-]*):\s*$/', $line, $match) === 1) {
                $service = $match[1];
            }

            if ($service !== null && str_contains($line, 'docker.sock') && ! str_starts_with(ltrim($line), '#')) {
                $holders[$service] = true;
            }
        }

        $this->assertSame(['runner'], array_keys($holders));
    }

    /**
     * "No replica keeps its own record of who may read what" (§15.5, RM-279).
     *
     * An authorisation cached by nginx on one host outlives a revocation there
     * and nowhere else, so which replica answers would decide whether a
     * revoked reader is let in.
     */
    public function test_no_replica_caches_an_authorisation(): void
    {
        $this->assertStringContainsString('No replica keeps its own record of who may read what', $this->section());

        $nginx = (string) file_get_contents(base_path('deploy/nginx.conf'));
        $this->assertDoesNotMatchRegularExpression('/\b(fastcgi_cache|proxy_cache|auth_request)\b/', $nginx);
    }

    /** The defaults the "one database" row names are the shipped ones. */
    public function test_the_shared_state_defaults_are_the_database(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        foreach (['SESSION_DRIVER', 'QUEUE_CONNECTION', 'CACHE_STORE'] as $key) {
            $this->assertMatchesRegularExpression('/^'.$key.'=database$/m', $example);
            $this->assertStringContainsString('`'.$key.'`', $this->section());
        }
    }
}
