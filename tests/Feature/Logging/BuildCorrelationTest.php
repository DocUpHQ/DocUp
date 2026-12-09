<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Auth\OrganisationContext;
use App\Builds\BuildPipeline;
use App\Builds\BuildTrigger;
use App\Builds\Runner\Spool;
use App\Logging\RequestId;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Builds\EndToEndBuildTest;
use Tests\TestCase;

/**
 * §15.1's identifier crossing from the web process into the build.
 *
 * > §15.1: "Structured JSON logs with a request identifier propagated into
 * > build logs."
 *
 * 🛑 The hop is between **processes**. A webhook arrives at php-fpm, a row is
 * written, and minutes later a queue worker in another container picks it up;
 * there is no ambient channel between the two, so the identifier travels on
 * `build_requests.request_id` and nowhere else. This file tests the two ends
 * of that: the trigger writing it, and the pipeline adopting it. The value
 * actually arriving in the build log needs a real build and is asserted in
 * {@see EndToEndBuildTest}.
 *
 * No container runs here. The pipeline is driven only as far as the §8.1.7
 * refusal, which is after the adoption and before anything is fetched.
 */
final class BuildCorrelationTest extends TestCase
{
    use DatabaseTransactions;

    private ProjectVersion $version;

    private Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        // Supplied rather than depended on: without a §8.5.12 verdict the
        // pipeline refuses every build before the gate under test. The same
        // precondition `BuildAvailabilityTest` sets, for the same reason.
        config()->set('builds.spool', sys_get_temp_dir().'/docup-correlate-'.bin2hex(random_bytes(6)));
        $spool = Spool::fromConfig();
        $spool->ensure();
        $spool->writeSelfTest(true, 'supplied by '.self::class);
        $this->app->instance(Spool::class, $spool);

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Correlation Co',
            'slug' => 'corr-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($organisation->id);

        $slug = 'corr-'.bin2hex(random_bytes(3));

        $project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Correlation',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $this->component = Component::query()->create([
            'key' => $slug,
            'name' => 'Correlation',
            'min_access' => 'public',
        ]);

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();
    }

    private function trigger(): BuildRequest
    {
        return app(BuildTrigger::class)->record(
            version: $this->version,
            trigger: 'manual',
            componentId: $this->component->id,
        );
    }

    /**
     * 🛑 The trigger writes the triggering request's identifier, not a new one.
     *
     * The failure mode this forbids is subtle and would have looked fine: a
     * `BuildTrigger` that constructed its own `RequestId` would store a
     * perfectly well-formed identifier that appears in no log line anywhere.
     * Correlation that joins nothing is worse than none, because an operator
     * concludes the lines are missing rather than that the join is wrong.
     */
    public function test_the_trigger_stores_the_identifier_the_request_is_logging_under(): void
    {
        $expected = app(RequestId::class)->value();

        $request = $this->trigger();

        $this->assertSame($expected, $request->request_id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $request->request_id);
    }

    /**
     * A redelivered request keeps the identifier of the delivery that created it.
     *
     * 🛑 Both arguments matter: §8.5.4's first deduplication layer is
     * `UNIQUE (integration_id, delivery_id)` and MySQL permits unlimited NULLs
     * in a unique index, so a null integration never collides with anything.
     * An earlier draft of this test passed `null` and proved nothing — it was
     * asserting on two rows that were both new.
     */
    public function test_a_deduplicated_redelivery_keeps_the_original_identifier(): void
    {
        $integration = Uuid::v7();
        $delivery = 'delivery-'.bin2hex(random_bytes(4));

        $first = app(BuildTrigger::class)->record(
            version: $this->version,
            trigger: 'webhook',
            componentId: $this->component->id,
            integrationId: $integration,
            deliveryId: $delivery,
        );

        $original = (string) $first->request_id;

        // A second process, a new identifier, the same delivery.
        $this->app->forgetScopedInstances();
        $this->assertNotSame($original, app(RequestId::class)->value());

        $again = app(BuildTrigger::class)->record(
            version: $this->version,
            trigger: 'webhook',
            componentId: $this->component->id,
            integrationId: $integration,
            deliveryId: $delivery,
        );

        $this->assertSame($first->id, $again->id, 'the redelivery was not deduplicated, so nothing is proven');
        $this->assertSame($original, $again->request_id, 'the redelivery rewrote the original identifier');
    }

    /**
     * 🛑 The worker adopts the row's identifier, so its own log lines join the
     * request that caused the build.
     *
     * Asserted on the container's instance rather than on a log line, because
     * the instance is what every Monolog record in the worker will read: the
     * processor resolves it per record. A pipeline that adopted into an object
     * of its own would pass a log-line assertion for the build log and silently
     * fail for everything else the worker writes.
     */
    public function test_the_pipeline_adopts_the_row_identifier(): void
    {
        config()->set('builds.enabled', false);

        $request = $this->trigger();
        $stored = (string) $request->request_id;

        // A different process picks the row up.
        $this->app->forgetScopedInstances();
        $worker = app(RequestId::class);

        $this->assertNotSame($stored, $worker->value(), 'the worker started with its own identifier');

        app(BuildPipeline::class)->run($request);

        $this->assertSame($stored, app(RequestId::class)->value());
    }

    /**
     * ...and a row that predates the column does not take the worker's
     * identifier away.
     *
     * A queue that was already full when the upgrade ran holds rows with no
     * identifier. The build is not worth failing over a missing log field, and
     * the worker keeping its own is the honest outcome: the build log still
     * carries one, it simply joins to nothing upstream.
     */
    public function test_a_row_without_an_identifier_leaves_the_worker_its_own(): void
    {
        config()->set('builds.enabled', false);

        $request = $this->trigger();
        $request->forceFill(['request_id' => null])->save();

        $this->app->forgetScopedInstances();
        $mine = app(RequestId::class)->value();

        app(BuildPipeline::class)->run($request);

        $this->assertSame($mine, app(RequestId::class)->value());
        $this->assertSame('rejected.builds_disabled', $request->refresh()->outcome_identifier);
    }
}
