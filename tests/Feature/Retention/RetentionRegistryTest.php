<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Retention;

use App\Analytics\AnalyticsRetention;
use App\Auth\Deletions;
use App\Models\DomainTombstone;
use App\Models\DomainVerificationEvent;
use App\Previews\PreviewVersions;
use App\Retention\Purgeable;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Retention\RetentionUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * 🛑 §8.22.8's one retention table.
 *
 * The requirement is not "document the retention periods" — the specification
 * already does that in §20.3. It is that there be exactly ONE of them: one
 * configuration block, one purge job accountable for the whole table, and one
 * report. The failure it forbids is the quiet one, where a published retention
 * period and the period a job actually applies drift apart because they are
 * two different numbers in two different files, and nothing compares them.
 *
 * So this suite is mostly a set of equalities. Each constant that used to be
 * the figure in force is now a label, left where it was because a reader of
 * `DomainTombstone` should see 90 beside the column — and each is asserted
 * equal to the block. A divergence is a failure here rather than a surprise in
 * production eighteen months later.
 */
final class RetentionRegistryTest extends TestCase
{
    use DatabaseTransactions;

    /** 🛑 Every §20.3 class has an entry: an undeclared class is an unbounded one. */
    public function test_every_retention_class_has_an_entry(): void
    {
        $retention = app(Retention::class);

        foreach (RetentionClass::cases() as $class) {
            // `note()` throws for a missing entry rather than defaulting, which
            // is the point: there is no implicit retention.
            $this->assertNotSame('', $retention->note($class), $class->value.' has no note');

            $this->assertTrue(
                $retention->ownerIsDeclared($class),
                $class->value.' declares no owner: §8.22.8 requires the table to say which job sweeps each class, '
                    .'including when the answer is "nothing yet"',
            );
        }
    }

    /**
     * 🛑 The constants that used to hold these figures now only label them.
     *
     * Each pair is one number held in two places, and this assertion is the
     * only thing keeping them one number.
     */
    public function test_the_constants_left_behind_still_agree_with_the_block(): void
    {
        $retention = app(Retention::class);

        $this->assertSame(
            AnalyticsRetention::DEFAULT_DAYS,
            $retention->days(RetentionClass::PageViews),
            'the analytics default and the block disagree',
        );

        [$min, $max] = [
            $retention->bounds(RetentionClass::PageViews)['min'],
            $retention->bounds(RetentionClass::PageViews)['max'],
        ];

        $this->assertSame(AnalyticsRetention::MIN_DAYS, $min);
        $this->assertSame(AnalyticsRetention::MAX_DAYS, $max, 'the CNIL 25-month ceiling is stated twice and must match');

        $this->assertSame(
            Deletions::RECOVERY_WINDOW_DAYS,
            $retention->days(RetentionClass::SoftDeletedRows),
            'the recovery window the deletion flow PROMISES the user and the window the purge APPLIES must be one number',
        );

        $this->assertSame(
            DomainVerificationEvent::RETENTION_DAYS,
            $retention->days(RetentionClass::DomainVerificationEvents),
        );

        $this->assertSame(
            DomainTombstone::DAYS,
            $retention->days(RetentionClass::DomainTombstones),
        );

        $this->assertSame(
            PreviewVersions::ARTIFACT_DAYS,
            $retention->days(RetentionClass::PreviewArtifacts),
        );
    }

    /**
     * 🛑 §8.22.6: the recovery window is the one class an operator cannot
     * switch off.
     *
     * Everything else in §20.3 is a cost or a diagnostic trade an operator may
     * legitimately tune. This one is the erasure latency floor: if it can be
     * disabled, "deleted" means "hidden", and the erasure promise in §8.22.9 is
     * not a promise.
     */
    public function test_only_the_recovery_window_is_not_operator_disableable(): void
    {
        $fixed = array_values(array_filter(
            RetentionClass::cases(),
            static fn (RetentionClass $class): bool => ! $class->isOperatorDisableable(),
        ));

        $this->assertSame([RetentionClass::SoftDeletedRows], $fixed);

        $this->assertSame(
            RetentionUnit::Days,
            RetentionClass::SoftDeletedRows->unit(),
            'a mandatory purge measured in anything but days is not the figure §8.22.6 fixes at 30',
        );
    }

    /**
     * 🛑 Every soft-deletable model is hard-purged.
     *
     * A purge that names its models one at a time goes stale. One that named
     * `Project` and `Organisation` and nothing else would make `deleted_at` a
     * permanent state, not a recovery window, for every model added later: a
     * deleted team's membership rows — personal data under §8.22.7 — would
     * simply stay, while `docup:purge` reported success.
     *
     * Adding a `SoftDeletes` model and forgetting the purge now fails here.
     */
    public function test_every_soft_deletable_model_is_purged(): void
    {
        $missing = [];

        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);

            if (! $reflection->isSubclassOf(Model::class) || $reflection->isAbstract()) {
                continue;
            }

            if (! in_array(SoftDeletes::class, $this->traitsOf($reflection), true)) {
                continue;
            }

            if (! array_key_exists($class, Purgeable::MODELS)) {
                $missing[] = $class;
            }
        }

        $this->assertSame(
            [],
            $missing,
            'these models soft-delete and are never hard-purged, so §8.22.6\'s 30-day floor does not apply to them: '
                .implode(', ', $missing),
        );
    }

    /**
     * 🛑 Children before parents, so every purge event describes a row that
     * still existed when the event was written.
     *
     * `Organisation` cascades to everything; purging it first would delete the
     * rows the later events are about, and an audit log that records
     * `team.purged` for a team the database cannot name is not evidence.
     */
    public function test_the_purge_order_deletes_children_before_parents(): void
    {
        $order = array_keys(Purgeable::MODELS);

        $this->assertSame('App\Models\Organisation', $order[count($order) - 1]);
        $this->assertSame('App\Models\Project', $order[count($order) - 2]);
        $this->assertLessThan(
            array_search('App\Models\Project', $order, true),
            array_search('App\Models\ProjectVersion', $order, true),
            'a version must be purged before the project that owns it',
        );

        foreach (Purgeable::MODELS as $class => $declared) {
            // Each model's audit action is read from the one declaration, so a
            // purge cannot write an action the registry does not know about.
            $this->assertSame($declared['action'], Purgeable::actionFor($class));
            $this->assertStringEndsWith('.purged', $declared['action']);
            $this->assertNotSame('', $declared['note'], $class.' purges for no stated reason');
        }
    }

    /**
     * 🛑 Nothing in §20.3 is swept by more jobs than one, and what is swept by
     * none is REPORTED rather than hidden.
     *
     * The ceiling is committed configuration. A class that gains a sweep lowers
     * the count; a class that loses one raises it past the ceiling and fails,
     * which is the only way "we publish a retention period for this and delete
     * nothing" becomes visible.
     */
    public function test_the_classes_nothing_sweeps_are_named_and_bounded(): void
    {
        $unswept = app(Retention::class)->unsweptClasses();

        $this->assertLessThanOrEqual(
            Retention::UNSWEPT_CEILING,
            count($unswept),
            'a §20.3 class gained a published retention period and no job to apply it: '
                .implode(', ', array_map(static fn (RetentionClass $c): string => $c->value, $unswept)),
        );

        // 🛑 The ceiling may never grow: zero, with nothing left unswept under it.
        $this->assertSame(0, Retention::UNSWEPT_CEILING);
    }

    /**
     * 🛑 An owner is something that runs and reads the class (RM-765,
     * B62-10). The ceiling test only checked that config names an owner, so
     * a command that existed and swept nothing passed, as
     * build_artifacts_retained once did.
     *
     * For every class a `docup:` command owns: the command is registered,
     * and the class is read somewhere in app/ by its case or its key. Three
     * are swept by code that needs no figure, and are named here with it.
     */
    public function test_every_command_that_owns_a_class_exists_and_reads_it(): void
    {
        $noFigure = [
            // GarbageCollector::discardFailed(): deleted at the terminal state, no window.
            RetentionClass::BuildArtifactsFailed->value,
            // MetadataDocuments: expires_at is fetched_at plus CACHE_SECONDS, a fixed 24 hours.
            RetentionClass::OAuthClientMetadata->value,
            // AnalyticsRetention runs DailySalt::rotate(), which destroys every day's salt but today's.
            RetentionClass::AnalyticsSalt->value,
        ];

        $commands = array_keys(Artisan::all());
        $source = '';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && ! str_ends_with($file->getPathname(), 'RetentionClass.php')) {
                $source .= (string) file_get_contents($file->getPathname());
            }
        }

        $owned = 0;

        foreach (RetentionClass::cases() as $class) {
            $owner = app(Retention::class)->owner($class);

            if ($owner === null || ! str_starts_with($owner, 'docup:')) {
                continue;
            }

            $owned++;
            $command = explode(' ', $owner)[0];

            $this->assertContains($command, $commands, $class->value.' is owned by '.$command.', which is not a command');

            if (in_array($class->value, $noFigure, true)) {
                continue;
            }

            $this->assertTrue(
                str_contains($source, 'RetentionClass::'.$class->name) || str_contains($source, "'".$class->value."'"),
                $class->value.' names '.$command.' as its owner, and nothing in app/ reads it',
            );
        }

        $this->assertGreaterThan(15, $owned, 'the walk found the command-owned classes');
    }

    /**
     * 🛑 The clamp reports rather than hides.
     *
     * §20.3's bounds are applied here instead of being trusted from the
     * environment, and the fact that they were applied is visible — an
     * operator who set 10 years and silently got 25 months has been given a
     * retention period they did not choose and do not know about.
     */
    public function test_a_figure_outside_the_bounds_is_clamped_and_reported(): void
    {
        $retention = app(Retention::class);

        config()->set('retention.classes.page_views.days', 3650);
        $this->assertSame(AnalyticsRetention::MAX_DAYS, $retention->days(RetentionClass::PageViews));
        $this->assertTrue($retention->clamped(RetentionClass::PageViews));
        $this->assertContains(RetentionClass::PageViews, $retention->clampedClasses());

        config()->set('retention.classes.page_views.days', 0);
        $this->assertSame(AnalyticsRetention::MIN_DAYS, $retention->days(RetentionClass::PageViews));
        $this->assertTrue($retention->clamped(RetentionClass::PageViews));

        /*
         * 🛑 The unparseable case falls to the DOCUMENTED DEFAULT, never to the
         * minimum — `(int) 'ninety'` is 0 and the clamp would raise that to one
         * day, destroying everything older than yesterday on an installation
         * whose operator made a typo. §9.4 puts this namespace at level 9 for
         * exactly this cast; `AnalyticsRetention` was fixed for it once and the
         * registry inherits the rule.
         */
        foreach (['ninety', '', 'forever', [], ' ', '9.5.1'] as $nonsense) {
            config()->set('retention.classes.page_views.days', $nonsense);

            $this->assertNull(
                $retention->configured(RetentionClass::PageViews),
                'an unreadable figure is not a figure and must not be cast into one',
            );
            $this->assertSame(
                AnalyticsRetention::DEFAULT_DAYS,
                $retention->days(RetentionClass::PageViews),
            );
            $this->assertTrue($retention->clamped(RetentionClass::PageViews));
        }

        /*
         * 🛑 And an operator who configured NOTHING is not reported as
         * overruled. The block stores `env('VAR')`, which is null on every
         * installation that left the variable alone, so null is the absent
         * case and not an unreadable one — a permanent clamp warning on a
         * default install teaches whoever reads it to ignore the warning
         * that matters.
         */
        config()->set('retention.classes.page_views.days', null);
        $this->assertSame(AnalyticsRetention::DEFAULT_DAYS, $retention->days(RetentionClass::PageViews));
        $this->assertFalse($retention->clamped(RetentionClass::PageViews));
        $this->assertNotContains(RetentionClass::PageViews, $retention->clampedClasses());
    }

    /**
     * 🛑 The audit log is the one class the application may not purge.
     *
     * §8.22.1 gives the application database user INSERT and SELECT on
     * `audit_events` and nothing else, so a purge job that tried would fail at
     * the trigger. The block therefore names the maintenance principal as its
     * owner, and `audit_anchors` follows the same figure — an anchor that
     * outlived the events it anchors proves nothing, and one that died first
     * leaves the chain unverifiable.
     */
    public function test_the_audit_classes_are_delegated_to_the_maintenance_principal(): void
    {
        $retention = app(Retention::class);

        $this->assertTrue($retention->isDelegated(RetentionClass::AuditEvents));
        $this->assertTrue($retention->isDelegated(RetentionClass::AuditAnchors));
        $this->assertSame('maintenance-principal', $retention->owner(RetentionClass::AuditEvents));

        $this->assertSame(
            RetentionClass::AuditEvents,
            $retention->follows(RetentionClass::AuditAnchors),
        );
        $this->assertSame(
            $retention->days(RetentionClass::AuditEvents),
            $retention->days(RetentionClass::AuditAnchors),
            'an anchor must not be purged before the events it anchors',
        );

        $this->assertGreaterThanOrEqual(
            365,
            $retention->days(RetentionClass::AuditEvents),
            'PCI DSS 4.0.1 §10.5.1 is a year; §20.3 makes 365 the floor and the clamp is what holds it',
        );
    }

    /** Every class the report renders names a sweeper or declares that nothing sweeps it. */
    public function test_the_report_renders_one_row_per_class(): void
    {
        $rows = app(Retention::class)->rows();

        $this->assertCount(count(RetentionClass::cases()), $rows);

        foreach ($rows as $row) {
            $this->assertArrayHasKey('class', $row);
            $this->assertArrayHasKey('in_force', $row);
            $this->assertArrayHasKey('owner', $row);
        }
    }

    /**
     * Every trait on a class and its parents.
     *
     * @param  \ReflectionClass<Model>  $reflection
     * @return list<string>
     */
    private function traitsOf(\ReflectionClass $reflection): array
    {
        $traits = [];

        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            foreach ($current->getTraitNames() as $trait) {
                $traits[] = $trait;
            }
        }

        return $traits;
    }
}
