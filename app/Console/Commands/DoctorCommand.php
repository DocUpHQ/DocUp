<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsRetention;
use App\Analytics\DailySalt;
use App\Audit\AnchorDigest;
use App\Audit\Audit;
use App\Auth\InstallationOwners;
use App\Auth\Providers\DriverRegistry;
use App\Auth\Role;
use App\Auth\Scope;
use App\Auth\SeparationOfDuty;
use App\Branding\ThemeAssets;
use App\Builds\Runner\Spool;
use App\Builds\Sandbox\EgressAllowlist;
use App\Builds\Sandbox\SandboxPolicy;
use App\Domains\AgreeingResolvers;
use App\Domains\Outcome;
use App\Features\Exceptions\FeatureRegistryInvalid;
use App\Features\Feature;
use App\Features\Features;
use App\Metrics\MetricsToken;
use App\Models\AcmeAccount;
use App\Models\Domain;
use App\Models\RoleAssignment;
use App\Operations\MaintenanceWindow;
use App\Operations\PartitionedTable;
use App\Operations\Partitions;
use App\Operations\SchemaPrivileges;
use App\Readers\Containment;
use App\Readers\EpochFeed;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Search\SearchDriver;
use App\Search\SearchEngine;
use App\Search\SearchRetention;
use App\Serving\IgnoredForwarding;
use App\Support\Origins;
use App\Unsafe\UnsafeMode;
use App\Unsafe\UnsafeModes;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;

/**
 * `docup:doctor` - the pre-flight and misconfiguration check (SPEC 8.1.9).
 *
 * The specification's reasoning is that an enterprise self-host product is
 * judged in its first ten minutes, and that the failures which lose an
 * evaluator are configuration failures the application could have detected and
 * explained. So every check here reports what is wrong, why it matters, and the
 * section that says so - never just a red cross.
 *
 * Checks arrive with the phases that make them meaningful. SPEC 8.1.9 lists the
 * full set; this is Phase 01's subset, and each later phase appends its own.
 * The ones listed there and not yet implemented are reported as PENDING rather
 * than silently absent, so the gap is visible instead of assumed covered.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'docup:doctor {--json : Machine-readable output}';

    protected $description = 'Check this installation for misconfiguration (SPEC 8.1.9)';

    /**
     * §8.12.18's SAML skew window, in seconds, as the clock check's failure
     * threshold.
     *
     * 🛑 Not a round number chosen for comfort. 120 seconds is where an
     * assertion starts being refused, so an installation at or past it has a
     * single sign-on that is already broken for some logins and working for
     * others — which is the hardest kind of outage to diagnose and the reason
     * this is a failure rather than a warning.
     */
    private const float SKEW_FAIL_SECONDS = 120.0;

    /** Far enough past query-latency jitter to be a real finding, not noise. */
    private const float SKEW_WARN_SECONDS = 2.0;

    /** @var list<array{status: string, check: string, detail: string, ref: string}> */
    private array $results = [];

    public function handle(): int
    {
        /*
         * Artisan constructs a command once per process and reuses the object,
         * so a second `docup:doctor` in the same process would otherwise report
         * the first run's findings as well as its own. Found in Phase 38, where a
         * test ran doctor before and after hardening the database account and
         * read the first run's failure back from the second.
         */
        $this->results = [];

        $this->checkApplicationKey();
        $this->checkOrigins();
        $this->checkDnsWildcard();
        $this->checkClockSkew();
        $this->checkUnsafeModes();
        $this->checkDebugMode();
        $this->checkForwardedClients();
        $this->checkFeatureFlags();
        $this->checkTelemetry();
        $this->checkDatabase();
        $this->checkDatabaseTransport();
        $this->checkHsts();
        $this->checkArgon();
        $this->checkInstallationOwner();
        $this->checkSeparationOfDuty();
        $this->checkThirdPartyDrivers();
        $this->checkDevelopmentServices();
        $this->checkMail();
        $this->checkAuditKey();
        $this->checkPartitions();
        $this->checkMaintenanceWindow();
        $this->checkMetricsEndpoint();
        $this->checkMetricsStore();
        $this->checkAuditAppendOnly();
        $this->checkAuditPrincipal();
        $this->checkAuditAnchorDigest();
        $this->checkBuildSandbox();
        $this->checkBuildImagePinning();
        $this->checkEnforcementTier();
        $this->checkContainment();
        $this->checkTlsIssuance();
        $this->checkAssetHost();
        $this->checkSearch();
        $this->checkAnalytics();
        $this->checkCompiledAssets();
        $this->notePending();

        if ($this->option('json')) {
            $this->line((string) json_encode($this->results, JSON_PRETTY_PRINT));
        } else {
            $this->render();
        }

        return $this->hasFailures() ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 🛑 §8.22.1: the audit chain needs `k_audit`, held outside `APP_KEY`.
     *
     * A failure rather than a warning. Without the key every audited action
     * throws, and §8.22.4 commits the audit row in the same transaction as the
     * mutation — so an installation missing this key cannot perform a
     * state-changing action at all. Reporting that as a warning would describe
     * a dead installation as merely imperfect.
     */
    private function checkAuditKey(): void
    {
        if (! Audit::hasKey()) {
            $this->recordFail(
                'Audit key',
                'DOCUP_AUDIT_KEY is not set; every audited action will fail',
                'SPEC 8.22.1',
            );

            return;
        }

        $appKey = config('app.key');
        $auditKey = config('docup.audit.key');

        // The one way to satisfy the check while defeating its purpose: set the
        // audit key to APP_KEY. §8.22.1 separates them so that holding the key
        // the application needs daily is not enough to forge the log.
        if (is_string($appKey) && is_string($auditKey) && hash_equals($appKey, $auditKey)) {
            $this->recordFail(
                'Audit key',
                'DOCUP_AUDIT_KEY is the same value as APP_KEY, which defeats the separation',
                'SPEC 8.22.1',
            );

            return;
        }

        $this->recordPass('Audit key', 'set, and distinct from APP_KEY', 'SPEC 8.22.1');
    }

    /**
     * 🛑 §10.9 pairs the `MAXVALUE` catch-all partition with alerting, and this
     * is the on-demand half of that alerting.
     *
     * The catch-all exists so that a lapse in partition maintenance degrades
     * instead of failing: without it, an insert past the last boundary is
     * rejected, and because §8.22.4 commits the audit row in the same
     * transaction as the mutation, the whole dashboard would stop accepting
     * writes. With it, rows pile into one fat partition and nothing appears
     * wrong — which is precisely why it has to be reported. A silent safety net
     * is a safety net nobody notices has been load-bearing for a year.
     *
     * 🛑 Reads {@see Partitions::survey()} rather than querying
     * `information_schema` itself, which it used to. Two readers of one layout
     * disagreeing is the drift {@see PartitionedTable} exists to prevent: a
     * check that expects a longer horizon than the job maintains reports a
     * problem that has just been fixed, every night, until somebody stops
     * reading the output.
     *
     * Was `checkAuditPartitions` and covered `audit_events` only. Corrected in
     * place, Phase 36: `access_decisions` is partitioned by DAY and is the
     * delivery plane’s hottest table, so it is the one whose horizon runs out
     * first and the one that was unchecked.
     */
    private function checkPartitions(): void
    {
        $partitions = $this->laravel->make(Partitions::class);

        foreach (PartitionedTable::all() as $table) {
            $survey = $partitions->survey($table);
            $name = ucfirst(str_replace('_', ' ', $table->table())).' partitions';

            if (! $survey['partitioned']) {
                $this->recordFail(
                    $name,
                    $table->table().' is not partitioned; retention by DROP PARTITION is impossible',
                    'SPEC 10.9',
                );

                continue;
            }

            if (! $survey['catch_all']) {
                /*
                 * 🛑 A failure, not a warning, and the only condition in this
                 * check that is one. Everything else here is a countdown; this
                 * is the state in which an insert past the last boundary FAILS
                 * rather than degrading.
                 */
                $this->recordFail(
                    $name,
                    sprintf(
                        'no %s catch-all partition: an insert past %s fails outright — %s',
                        PartitionedTable::CATCH_ALL,
                        $survey['covered_to'] ?? 'the last boundary',
                        $table->why(),
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            if ($survey['gaps'] !== []) {
                $this->recordWarn(
                    $name,
                    sprintf(
                        '%d partition(s) missing below coverage (%s); these need hand-written DDL',
                        count($survey['gaps']),
                        implode(', ', $survey['gaps']),
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            if ($survey['catch_all_occupied']) {
                /*
                 * 🛑 Reported before the horizon, because it is the worse
                 * state and it outlives the fix: topping the horizon up now
                 * leaves these rows where they are, in a partition retention
                 * cannot drop.
                 */
                $this->recordWarn(
                    $name,
                    sprintf(
                        'rows have landed in %s, so some are outside every dated partition and retention cannot drop them',
                        PartitionedTable::CATCH_ALL,
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            if ($survey['missing'] !== []) {
                $this->recordWarn(
                    $name,
                    sprintf(
                        'no partition covers beyond %s; %d short of the %d-%s horizon, and rows will fall into %s',
                        $survey['covered_to'] ?? 'the last boundary',
                        count($survey['missing']),
                        $table->horizon(),
                        $table->monthly() ? 'month' : 'day',
                        PartitionedTable::CATCH_ALL,
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            $this->recordPass(
                $name,
                sprintf(
                    '%d partitions, covered to %s, catch-all empty',
                    count($survey['partitions']),
                    $survey['covered_to'] ?? 'unknown',
                ),
                'SPEC 10.9',
            );
        }
    }

    /**
     * §10.9's locking reclaim work, and whether anything may run it.
     *
     * 🛑 A finding rather than a failure. An installation with no declared
     * window is not broken; it is one whose `search_documents` free space grows
     * to §8.16.11's measured 28% and stays there, and whose partition repair
     * waits for a human if it is ever needed. That is a defensible posture for
     * an operator who would rather schedule nothing they have not watched, and
     * an indefensible one to be in without knowing. So it is said out loud.
     */
    private function checkMaintenanceWindow(): void
    {
        $window = $this->laravel->make(MaintenanceWindow::class);

        if ($window->declared() === null) {
            $this->recordWarn(
                'Maintenance window',
                $window->describe().'; set DOCUP_MAINTENANCE_WINDOW (e.g. "sun 04:00") to schedule it',
                'SPEC 10.9',
            );

            return;
        }

        $this->recordPass('Maintenance window', $window->describe(), 'SPEC 10.9');
    }

    /**
     * 🛑 §15.1's endpoint, and whether it answers at all.
     *
     * A WARNING rather than a failure. An installation with no monitoring is
     * running, and §17's phases do not make Prometheus a precondition for
     * serving documentation. But it is reported every time, because the failure
     * mode is silent in the worst way: an unconfigured endpoint 404s, Prometheus
     * shows the target as DOWN, and a target that is down looks exactly like an
     * application that is down. An operator can spend a long time debugging the
     * wrong thing, and nothing else in the product will tell them.
     *
     * 🛑 The token's VALUE is never printed, nor its length beyond the one
     * boundary that matters. `doctor` output ends up in support channels and
     * issue reports: §8.5.21's redactor exists because secrets travel in logs,
     * and a diagnostic that helpfully echoes a bearer token would be the one
     * place that rule was not applied.
     */
    private function checkMetricsEndpoint(): void
    {
        $token = $this->laravel->make(MetricsToken::class);

        if (! $token->isSet()) {
            $this->recordWarn(
                'Metrics endpoint',
                'DOCUP_METRICS_TOKEN is not set, so /metrics answers 404 and Prometheus '
                .'reports this installation as down; generate one with `openssl rand -base64 32`',
                'SPEC 15.1',
            );

            return;
        }

        if ($token->configured() === null) {
            $this->recordFail(
                'Metrics endpoint',
                'DOCUP_METRICS_TOKEN is '.$token->length().' characters, short of the required '
                .MetricsToken::MINIMUM_LENGTH
                .', and is REFUSED rather than accepted weakly, so /metrics answers 404',
                'SPEC 15.1',
            );

            return;
        }

        $this->recordPass('Metrics endpoint', 'token configured; /metrics requires a bearer token', 'SPEC 15.1');
    }

    /**
     * 🛑 Whether the cache store will keep a Prometheus counter.
     *
     * §15.1's counters live in the cache store between scrapes, and they carry
     * no TTL because a Prometheus counter must not fall. An eviction policy that
     * discards keys under memory pressure therefore deletes metric history
     * silently: `rate()` reads the drop as a counter reset, handles it without
     * complaint, and reports a rate of zero for a busy minute. The graph has a
     * hole and nothing anywhere has errored.
     *
     * `noeviction` refuses writes instead, which is loud. `volatile-*` only
     * evicts keys that have a TTL, and these have none. `allkeys-*` is the one
     * that bites, and it is a common choice for an installation that thinks of
     * Valkey as a cache — which it also is, for everything else in the product.
     *
     * Reported as a warning rather than a failure: the metrics are degraded, the
     * product is not. And skipped entirely when the cache is not Redis-shaped,
     * because the database and file stores do not evict and the question does
     * not arise.
     */
    private function checkMetricsStore(): void
    {
        if (! in_array(config('cache.default'), ['redis', 'failover'], true)) {
            $this->recordPass(
                'Metrics store',
                'cache store `'.(string) config('cache.default').'` does not evict, so counters are safe',
                'SPEC 15.1',
            );

            return;
        }

        try {
            /** @var array<int|string, string> $policy */
            $policy = (array) Redis::connection(
                (string) config('cache.stores.redis.connection', 'cache'),
            )->command('config', ['get', 'maxmemory-policy']);

            $value = $policy['maxmemory-policy'] ?? ($policy[1] ?? null);
        } catch (\Throwable $e) {
            $this->recordWarn(
                'Metrics store',
                'could not read the cache eviction policy: '.$e->getMessage(),
                'SPEC 15.1',
            );

            return;
        }

        if (! is_string($value)) {
            $this->recordWarn('Metrics store', 'the cache server did not report an eviction policy', 'SPEC 15.1');

            return;
        }

        if (str_starts_with($value, 'allkeys')) {
            $this->recordWarn(
                'Metrics store',
                'cache eviction policy is `'.$value.'`, which can discard metric counters under memory '
                .'pressure and leave holes in every graph; `noeviction` or a `volatile-*` policy keeps them',
                'SPEC 15.1',
            );

            return;
        }

        $this->recordPass('Metrics store', 'eviction policy `'.$value.'` keeps untimed counters', 'SPEC 15.1');
    }

    /**
     * 🛑 §8.22.1: the audit log must be insert-only for the application.
     *
     * A failure, not a warning. An operator who skipped the setup script has a
     * log that looks chained and verifies, while being rewritable by the very
     * application that writes it — a worse position than having no audit log,
     * because it is believed.
     *
     * Checked by looking for the guards rather than by attempting an UPDATE:
     * `doctor` must be safe to run against a production installation, and a
     * diagnostic that writes to the audit log in order to prove it cannot
     * write to the audit log is not one anybody should run twice.
     */
    private function checkAuditAppendOnly(): void
    {
        /** @var list<object{EVENT_OBJECT_TABLE: string, EVENT_MANIPULATION: string}> $triggers */
        $triggers = DB::select(
            'SELECT EVENT_OBJECT_TABLE, EVENT_MANIPULATION
               FROM information_schema.TRIGGERS
              WHERE TRIGGER_SCHEMA = ? AND EVENT_OBJECT_TABLE IN (?, ?)',
            [DB::connection()->getDatabaseName(), 'audit_events', 'audit_anchors'],
        );

        $present = [];

        foreach ($triggers as $trigger) {
            $present[$trigger->EVENT_OBJECT_TABLE.':'.$trigger->EVENT_MANIPULATION] = true;
        }

        $missing = array_values(array_filter(
            ['audit_events:UPDATE', 'audit_events:DELETE', 'audit_anchors:UPDATE', 'audit_anchors:DELETE'],
            static fn (string $guard): bool => ! isset($present[$guard]),
        ));

        if ($missing !== []) {
            $this->recordFail(
                'Audit log is append-only',
                'missing guards ('.implode(', ', $missing).'); apply '
                .'deploy/mysql/init/10-audit-append-only.sql as a database administrator',
                'SPEC 8.22.1',
            );

            return;
        }

        $this->recordPass('Audit log is append-only', 'UPDATE and DELETE refused on both tables', 'SPEC 8.22.1');
    }

    /**
     * 🛑 §8.22.1, Phase 38 (D2-03): the application's database account cannot
     * change a table's definition.
     *
     * The check above finds the triggers. This one finds out whether they
     * mean anything: an account holding `TRIGGER` drops them, one holding
     * `ALTER` drops a partition of the log, and one holding `DROP` truncates
     * it. None of those fire a row trigger. The MySQL image grants the
     * application's user ALL on its schema, so until
     * `deploy/mysql/init/30-application-principal.sql` is applied this fails on
     * every installation, which is the point.
     *
     * A FAILURE, for the reason the check above gives: a log the application
     * can quietly rewrite, while it verifies, is worse than none.
     *
     * Read from the account's own grants rather than by trying a statement,
     * because a probe that tries `ALTER` succeeds by changing the table.
     */
    private function checkAuditPrincipal(): void
    {
        $name = 'Application cannot alter the audit log';

        try {
            $account = SchemaPrivileges::account();
            $held = SchemaPrivileges::held();
            $roles = SchemaPrivileges::viaRoles();
        } catch (\Throwable $thrown) {
            $this->recordFail($name, 'could not read the account\'s grants: '.$thrown->getMessage(), 'SPEC 8.22.1');

            return;
        }

        if ($held !== []) {
            $this->recordFail(
                $name,
                $account.' holds '.implode(', ', $held).' on this schema, so it can remove the guards above. '
                .'Apply deploy/mysql/init/30-application-principal.sql as a database administrator, '
                .'after migrations; upgrades and restores then run as the database\'s owner',
                'SPEC 8.22.1',
            );

            return;
        }

        if ($roles) {
            $this->recordWarn(
                $name,
                $account.' takes privileges from a role, which this check cannot see through. '
                .'Confirm the role grants none of: '.implode(', ', SchemaPrivileges::DEFINITION),
                'SPEC 8.22.1',
            );

            return;
        }

        $this->recordPass($name, $account.' holds no privilege that changes a table\'s definition', 'SPEC 8.22.1');
    }

    /**
     * 🛑 §8.12.13's mandatory condition on Tier C: "`docup:doctor` MUST refuse
     * Tier C without it."
     *
     * > "the edge MUST consume a revocation epoch feed at ≤5-second intervals
     * > and refuse any grant below the current epoch … Without that feed, a
     * > project flipped public→private keeps serving to anonymous readers for
     * > the grant lifetime — the largest exposure window any design in this
     * > area produces."
     *
     * A **failure**, not a warning, and that is the requirement's own word.
     * Tier C without the feed is the one configuration in this product that
     * keeps serving private bytes after an operator has made them private, and
     * the operator who chose it did so for throughput.
     */
    /**
     * 🛑 §8.22.10's invariant, reported rather than only thrown.
     *
     * "No security control sits behind a flag that defaults open." `Features`
     * throws on an unsound declaration at resolution, and
     * `FeatureRegistryTest` fails CI on one, so reaching production needs both
     * to be bypassed. This is the third place, and it is the one an operator
     * reads: a `doctor` run at a deploy says the registry is sound before
     * anything asks it for a flag.
     *
     * A FAILURE, not a warning. Every other finding here describes an
     * installation that works and could work better; this one describes a
     * declaration that makes a privacy control absent by default.
     */
    private function checkFeatureFlags(): void
    {
        $features = app(Features::class);

        try {
            $features->assertRegistryIsSound();
        } catch (FeatureRegistryInvalid $invalid) {
            $this->recordFail('Feature flag registry', $invalid->getMessage(), 'SPEC 8.22.10');

            return;
        }

        $rows = $features->rows();

        $overrides = array_sum(array_column($rows, 'overrides'));

        $this->recordPass(
            'Feature flag registry',
            count($rows).' flags declared, none defaulting open, '.$overrides.' scope override(s)',
            'SPEC 8.22.10',
        );
    }

    /**
     * §8.22.12's two switches, and the one that is worth recommending.
     *
     * 🛑 Telemetry gets a finding only when it is ON, and then only to say what
     * is leaving. An installation that sends nothing is in the specified
     * default state and does not need telling.
     *
     * The advisory check is the other way round. §8.22.12 calls it "more
     * valuable than telemetry", and an installation that never learns about a
     * vulnerability in the version it runs has a real problem that nothing
     * else here will report. So it is recommended when off — with its privacy
     * cost stated in the same sentence, because §15 makes surfacing the
     * recommendation `doctor`'s job and a recommendation that hides its cost
     * is advice an operator cannot weigh.
     */
    private function checkTelemetry(): void
    {
        $features = app(Features::class);

        /*
         * 🛑 An unsound registry is reported by `checkFeatureFlags()` and
         * resolving a flag against it THROWS, so this check stands down rather
         * than taking the whole command with it. `doctor` is what an operator
         * runs when something is wrong, and a diagnostic that dies on the
         * third of twenty checks tells them about two.
         */
        try {
            $features->assertRegistryIsSound();
        } catch (FeatureRegistryInvalid) {
            return;
        }

        $telemetry = $features->enabled(Feature::Telemetry);
        $endpoint = config('docup.telemetry.endpoint');
        $hasEndpoint = is_string($endpoint) && $endpoint !== '';

        if ($telemetry && ! $hasEndpoint) {
            $this->recordFail(
                'Telemetry',
                'DOCUP_TELEMETRY is true and DOCUP_TELEMETRY_ENDPOINT is unset, so nothing is sent. '
                .'Either set the endpoint or turn telemetry off; an opted-in installation sending '
                .'nowhere is a configuration that looks like it works.',
                'SPEC 8.22.12',
            );
        } elseif ($telemetry) {
            $this->recordWarn(
                'Telemetry',
                'on: the aggregate payload is sent to '.(string) $endpoint.'. Run `docup:telemetry` '
                .'to see exactly what leaves. It never gates a feature.',
                'SPEC 8.22.12',
            );
        } else {
            $this->recordPass('Telemetry', 'off, which is the default', 'SPEC 8.22.12');
        }

        if ($features->enabled(Feature::AdvisoryCheck)) {
            $this->recordPass(
                'Security advisory check',
                'on: this installation will learn about advisories affecting its version',
                'SPEC 8.22.12',
            );

            return;
        }

        $this->recordWarn(
            'Security advisory check',
            'off: this installation will not learn about security advisories affecting the version '
            .'it runs. Set DOCUP_ADVISORY_CHECK=true and DOCUP_ADVISORY_ENDPOINT. The cost, plainly: '
            .'the check reveals this installation\'s IP address and its version to whoever serves '
            .'the feed, and sends nothing else.',
            'SPEC 8.22.12',
        );
    }

    /**
     * 🛑 §8.5.14's digest pinning, and the §20.4 flag that was supposed to
     * cover its absence.
     *
     * `config/builds.php` has said since Phase 06 that "a null digest means
     * resolve from the local daemon at run time ... `docup:doctor` reports it,
     * and SPEC 20.4's DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES is what a production
     * installation needs in order to boot that way". Neither half was true
     * when Phase 35 built the registry: no check reported an unpinned image,
     * nothing refused to boot, and the flag had **no reader anywhere in the
     * codebase**. A §20.4 entry promising to permit something nothing forbids
     * is the same defect as a §20.3 retention period nothing enforces, and
     * this phase has now found it twice.
     *
     * This is the reporting half, which belongs here. The boot refusal belongs
     * with §8.5.11's other refusals in `SandboxPolicy::assertBootable()` and
     * is NOT added here: the shipped images carry no digests by default, so
     * refusing would stop every installation that has not published a pinned
     * image set, which is a release-process change (§17's Phase 36/37) and not
     * a thing to slip into a data-protection phase. The build log records it.
     */
    private function checkBuildImagePinning(): void
    {
        if (config('builds.enabled') === false) {
            return;
        }

        /** @var array<string, mixed> $images */
        $images = (array) config('builds.images');

        $unpinned = [];

        foreach ($images as $key => $image) {
            if (! is_array($image)) {
                continue;
            }

            $digest = $image['digest'] ?? null;

            if (! is_string($digest) || $digest === '') {
                $unpinned[] = (string) $key;
            }
        }

        if ($unpinned === []) {
            $this->recordPass(
                'Build image pinning',
                count($images).' images pinned by digest',
                'SPEC 8.5.14',
            );

            return;
        }

        $detail = implode(', ', $unpinned).' resolve from a mutable tag rather than a digest, so '
            .'`env_digest` cannot describe what ran the build and a rebuilt image does not '
            .'invalidate the §8.5.2 short-circuit. Set DOCUP_IMAGE_<NAME>_DIGEST for each.';

        /*
         * Acknowledged is still reported, as a warning rather than a pass: the
         * flag says the operator accepts it, not that it stopped being true.
         */
        if (UnsafeMode::AllowUnverifiedBuildImages->isOn()) {
            $this->recordWarn(
                'Build image pinning',
                $detail.' Acknowledged by DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES.',
                'SPEC 20.4',
            );

            return;
        }

        $this->recordWarn('Build image pinning', $detail, 'SPEC 8.5.14');
    }

    private function checkEnforcementTier(): void
    {
        $tier = strtolower((string) config('docup.edge.enforcement_tier', 'a'));

        if (! in_array($tier, ['a', 'b', 'c'], true)) {
            $this->recordFail(
                'Enforcement tier',
                'DOCUP_ENFORCEMENT_TIER is "'.$tier.'", which is not one of a, b or c. '
                .'Tier A authorises every request in PHP and is the shipped default.',
                'SPEC 8.12.13',
            );

            return;
        }

        if ($tier !== 'c') {
            $this->recordPass(
                'Enforcement tier',
                'tier '.strtoupper($tier).': the application makes every decision against the '
                .'current epoch, so revoking a session or editing a policy takes effect on the '
                .'next request',
                'SPEC 8.12.13',
            );

            return;
        }

        $interval = config('docup.edge.epoch_feed_seconds');

        if (! is_numeric($interval)) {
            $this->recordFail(
                'Tier C epoch feed',
                'DOCUP_ENFORCEMENT_TIER=c with no DOCUP_EDGE_EPOCH_FEED_SECONDS. Tier C verifies '
                .'grants at the edge, so a project flipped public→private keeps serving to '
                .'anonymous readers until every outstanding grant expires — unless the edge polls '
                .'/.well-known/docup-epochs and refuses any grant below the current epoch. '
                .'Configure the poll and declare its interval, or use tier A or B.',
                'SPEC 8.12.13',
            );

            return;
        }

        $seconds = (int) $interval;

        if ($seconds < 1 || $seconds > EpochFeed::INTERVAL_SECONDS) {
            $this->recordFail(
                'Tier C epoch feed',
                'the declared epoch-feed interval is '.$seconds.'s; SPEC 8.12.13 requires '
                .EpochFeed::INTERVAL_SECONDS.'s or less, because the interval IS the '
                .'exposure window after a visibility change.',
                'SPEC 8.12.13',
            );

            return;
        }

        $this->recordPass(
            'Tier C epoch feed',
            'the edge polls the revocation feed every '.$seconds.'s, so a stale grant is refused '
            .'within that window',
            'SPEC 8.12.13',
        );
    }

    /**
     * 🛑 §8.12.22's "`doctor` probe for cached private content", as the verdict
     * of the containment self-test.
     *
     * `doctor` does not fetch: {@see Containment} says why at
     * length — §8.3.9 gives PHP no way to reach the edge, and the one
     * allowlisted exemption to that gate carries a note about allowlists that
     * grow by a case per phase. What `doctor` does is refuse to call an
     * installation healthy when nothing has proved its containment.
     */
    private function checkContainment(): void
    {
        $containment = app(Containment::class);

        match ($containment->state()) {
            'passed' => $this->recordPass(
                'Private-asset containment',
                'a known-private asset was refused through the real edge with no credentials',
                'SPEC 8.12.22',
            ),
            'not_applicable' => $this->recordPass(
                'Private-asset containment',
                'nothing private is published on this installation, so there is no asset to probe',
                'SPEC 8.12.22',
            ),
            'never_run' => $this->recordFail(
                'Private-asset containment',
                'this installation publishes private documentation and the containment self-test '
                .'has never run. Run deploy/containment-self-test.sh — at start-up and in CI. '
                .'A control nobody has exercised is indistinguishable from one that fails.',
                'SPEC 8.12.22',
            ),
            default => $this->recordFail(
                'Private-asset containment',
                'the containment self-test FAILED: '.($containment->verdict()['summary'] ?? 'no detail'),
                'SPEC 8.12.22',
            ),
        };
    }

    private function recordPass(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'pass', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    private function recordWarn(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'warn', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    private function recordFail(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'fail', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    /**
     * 🛑 No caller as of Phase 36, and kept deliberately.
     *
     * §8.1.9's list is complete — the DNS wildcard was the last entry and
     * `checkDnsWildcard()` ships it — so nothing is pending today. The
     * MECHANISM is what matters and is why this stays: the alternative to a
     * `pending` row is a check that is simply absent, and an absent check is
     * read as a check that passed. A phase that defers one has somewhere
     * honest to say so, in the output the operator is already reading, and
     * `render()` still counts and prints the status.
     *
     * @phpstan-ignore method.unused (the mechanism, not dead code — see above)
     */
    private function recordPending(string $check, string $detail, string $ref): void
    {
        $this->results[] = ['status' => 'pending', 'check' => $check, 'detail' => $detail, 'ref' => $ref];
    }

    private function hasFailures(): bool
    {
        foreach ($this->results as $result) {
            if ($result['status'] === 'fail') {
                return true;
            }
        }

        return false;
    }

    /** 🛑 The invariant that loses an evaluator in minute one if it is wrong. */
    private function checkOrigins(): void
    {
        $app = config('docup.origins.app');
        $docs = config('docup.origins.docs');
        $preview = config('docup.origins.preview');

        try {
            Origins::assert(
                is_string($app) ? $app : null,
                is_string($docs) ? $docs : null,
                is_string($preview) ? $preview : null,
                UnsafeMode::SingleOrigin->isOn(),
            );

            if (UnsafeMode::SingleOrigin->isOn()) {
                $this->recordWarn(
                    'Origin separation',
                    'DOCUP_UNSAFE_SINGLE_ORIGIN is set: every project is forced public and '
                    .'private sharing and tenant CSS are disabled.',
                    'SPEC 8.1.5',
                );
            } else {
                $this->recordPass(
                    'Origin separation',
                    sprintf('dashboard %s, docs %s', Origins::registrable((string) $app), Origins::registrable((string) $docs)),
                    'SPEC 8.1.4',
                );
            }
        } catch (\Throwable $e) {
            $this->recordFail('Origin separation', $e->getMessage(), 'SPEC 8.1.4');
        }

        if (! Origins::previewsEnabled()) {
            $this->recordWarn(
                'Pull-request previews',
                'DOCUP_PREVIEW_APEX is unset, so previews are disabled. That is a supported '
                .'configuration, not an error - previews need a third registrable domain.',
                'SPEC 8.1.4',
            );
        }
    }

    /**
     * 🛑 §8.14.11's "dedicated asset host", and the degradation when there
     * is not one.
     *
     * > "SVG MUST be DOM-sanitised against an element and attribute
     * > allowlist, re-serialised, and rendered **only via `<img src>`** from a
     * > dedicated asset host carrying `default-src 'none'; sandbox`, `nosniff`
     * > and no cookies."
     *
     * A **warning** rather than a failure, like the preview-apex check above
     * and for the same reason: an installation without `DOCUP_ASSET_HOST`
     * serves branding assets from the dashboard origin and works. What it
     * loses is the sandboxed origin, so an uploaded SVG is rendered on an
     * origin that holds the dashboard session instead of one that holds
     * nothing — defence in depth behind {@see AppBrandingAssetsSvgSanitiser},
     * not the only defence.
     *
     * 🛑 This check exists because `docs/operator/docs/branding.md` says it
     * does. A documentation page promising a report nobody emits is the
     * defect class this phase spent its time avoiding.
     */
    private function checkAssetHost(): void
    {
        if (! ThemeAssets::hasDedicatedHost()) {
            $this->recordWarn(
                'Branding asset host',
                'DOCUP_ASSET_HOST is unset, so uploaded logos and favicons are served from '
                .'the dashboard origin. They still carry the sandbox policy and '
                .'nosniff, and they no longer sit on an origin of their own.',
                'SPEC 8.14.11',
            );

            return;
        }

        $assets = Origins::normalise((string) config('docup.origins.assets'));
        $app = Origins::normalise((string) config('docup.origins.app'));

        /*
         * 🛑 Sharing the DASHBOARD's registrable domain is the shape that
         * matters, and it is a failure rather than a warning: §8.1.4's whole
         * argument is that attacker-controlled content must not sit beside the
         * dashboard session, and an uploaded SVG is attacker-controlled
         * content.
         */
        if (Origins::shareRegistrableDomain($assets, $app)) {
            $this->recordFail(
                'Branding asset host',
                sprintf(
                    'DOCUP_ASSET_HOST (%s) shares the registrable domain "%s" with the dashboard. '
                    .'Uploaded assets are tenant-supplied, so they need a domain the dashboard '
                    .'session cannot reach.',
                    $assets,
                    Origins::registrable($assets),
                ),
                'SPEC 8.14.11, SPEC 8.1.4',
            );

            return;
        }

        $docs = Origins::normalise((string) config('docup.origins.docs'));

        /*
         * Sharing the DOCUMENTATION apex is the shipped default
         * (`assets.docup-docs.localhost`) and is reported as a warning, not a
         * failure. §8.14.11 asks for a dedicated host and this is one; what a
         * shared registrable domain costs is that documentation JavaScript can
         * set a cookie the browser then sends here. Nothing reads it and the
         * responses are identical for every caller, so "no cookies" holds
         * outbound and not inbound — which an operator deploying in anger
         * should be told rather than left to discover.
         */
        if (Origins::shareRegistrableDomain($assets, $docs)) {
            $this->recordWarn(
                'Branding asset host',
                sprintf(
                    '%s shares the registrable domain "%s" with the documentation apex. '
                    .'Documentation JavaScript can set a cookie the browser will send to the '
                    .'asset host; nothing reads it, and a fourth registrable domain closes it.',
                    $assets,
                    Origins::registrable($assets),
                ),
                'SPEC 8.14.11',
            );

            return;
        }

        $this->recordPass('Branding asset host', $assets.' is a registrable domain of its own', 'SPEC 8.14.11');
    }

    /**
     * 🛑 §8.22.11: every entry in §20.4's registry produces its own `doctor`
     * finding.
     *
     * One aggregate line naming the config keys is what this was, and it is
     * not what the clause asks for. "enabled: single_origin,
     * allow_raw_html_branding" tells an operator that two hatches are open
     * and leaves them to work out what each one costs and how to close it;
     * the registry knows both, per entry.
     *
     * A warning rather than a failure: an open hatch is a decision somebody
     * made deliberately, and `doctor` exits non-zero on things that are
     * broken, not on postures. An UNREADABLE value is different and does
     * fail — `DOCUP_ALLOW_RAW_HTML_BRANDING=maybe` is read as closed, which is
     * the safe direction and is also not what the operator asked for, so
     * leaving it as a warning would let a misunderstanding about a
     * code-execution hatch sit in a yellow line forever.
     */
    private function checkUnsafeModes(): void
    {
        $modes = app(UnsafeModes::class);

        foreach ($modes->unreadable() as $mode) {
            $this->recordFail(
                'Unsafe mode: '.$mode->variable(),
                'is set to a value that is neither a yes nor a no, so it was read as CLOSED. '
                .'Set it to true, or unset it.',
                'SPEC 20.4',
            );
        }

        foreach ($modes->enabled() as $mode) {
            $this->recordWarn(
                'Unsafe mode: '.$mode->variable(),
                $mode->doctorDetail(),
                'SPEC 20.4',
            );
        }

        if ($modes->enabled() === [] && $modes->unreadable() === []) {
            $this->recordPass(
                'Unsafe modes',
                'all '.count($modes->all()).' of §20.4 closed',
                'SPEC 8.22.11',
            );
        }
    }

    /**
     * 🛑 Debug mode in production (ASVS 5.0.0 V13.4.2).
     *
     * Found in Phase 37 by probing a running edge, and the cost is not a
     * stack trace. Laravel's debug exception renderer dumps the trace, the
     * request line and **every inbound header** into the response body - so
     * on a production installation with debug left on, any error page carries
     * the requester's own `Cookie` header, which is a session token in an HTML
     * page that proxies and error-tracking services both keep.
     *
     * Verified by sending `X-Docup-Probe` with an unrouted method and reading
     * it back out of the response. `tests/Feature/Serving/HttpMethodTest.php`
     * records what the probe did.
     *
     * 🛑 A failure rather than a warning. §20.4's unsafe-mode registry would
     * have been the natural home, but every entry there is a DocUp variable
     * with a DocUp default, and `APP_DEBUG` is Laravel's. Until Phase 38 this
     * passed anything outside production and `.env.example` shipped debug on,
     * so the documented install passed it with debug on (S2-03). It now fails
     * in production, and anywhere an origin is not a `.localhost` name;
     * {@see Origins::assertDebugIsLocal()} refuses the same state at boot.
     */
    private function checkDebugMode(): void
    {
        $ref = 'SPEC 20.4';

        if (config('app.debug') !== true) {
            $this->recordPass('Debug mode', 'APP_DEBUG is off', $ref);

            return;
        }

        /*
         * 🛑 Phase 38 (S2-03): judged by the origins, not only by APP_ENV. The
         * shipped `.env.example` had `APP_ENV=local` and `APP_DEBUG=true`, the
         * documented install copies it, and this check used to pass anything
         * outside production, so a public installation built from the README
         * passed it with debug on. Debug mode is for a `.localhost`
         * installation, which only its own machine can reach; anywhere else it
         * fails, whatever APP_ENV says.
         */
        $reachable = array_values(array_filter(
            [
                config('docup.origins.app'),
                config('docup.origins.docs'),
                config('docup.origins.preview'),
                config('docup.origins.assets'),
            ],
            static fn (mixed $origin): bool => is_string($origin) && trim($origin) !== ''
                && ! Origins::isLoopbackName($origin),
        ));

        if ($reachable === [] && ! app()->environment('production')) {
            $this->recordPass(
                'Debug mode',
                'APP_DEBUG is on, and every origin is a .localhost name that only this machine can reach',
                $ref,
            );

            return;
        }

        $this->recordFail(
            'Debug mode',
            'APP_DEBUG is true on an installation others can reach ('
            .($reachable === [] ? 'APP_ENV is production' : implode(', ', $reachable)).'). Every error page '
            .'will carry the stack trace, the request and all of its headers - including the requester\'s '
            .'Cookie, which is their session. Set APP_DEBUG=false and restart.',
            $ref,
        );
    }

    /**
     * RM-172 (S1-14): a proxy in front of the application whose forwarded
     * client address is being ignored.
     */
    private function checkForwardedClients(): void
    {
        $ref = 'SPEC 8.12.23';
        $peer = IgnoredForwarding::seenFrom();

        if ($peer === null) {
            $this->recordPass('Client addresses', 'no proxy has forwarded a client address that was ignored in the last day', $ref);

            return;
        }

        $this->recordFail(
            'Client addresses',
            'a proxy at '.$peer.' is forwarding client addresses and DOCUP_TRUSTED_PROXIES trusts nothing, so every '
            .'visitor looks like '.$peer.'. Every per-client limit is then one bucket for everybody: five wrong '
            .'guesses from a stranger close a password-protected project to all of its readers for fifteen minutes. '
            .'Set DOCUP_TRUSTED_PROXIES to that proxy\'s address (or `*` if the application is reachable only through it).',
            $ref,
        );
    }

    private function checkDatabase(): void
    {
        try {
            $version = (string) DB::scalar('SELECT VERSION()');

            // SPEC 11.1: MySQL 8.4 LTS minimum; 8.0 reached EOL in April 2026.
            if (preg_match('/^(\d+)\.(\d+)/', $version, $m) === 1) {
                $major = (int) $m[1];
                $minor = (int) $m[2];
                $tooOld = $major < 8 || ($major === 8 && $minor < 4);

                if ($tooOld) {
                    $this->recordFail(
                        'Database version',
                        "MySQL {$version} is below the 8.4 LTS floor; 8.0 reached end of life in April 2026.",
                        'SPEC 11.1',
                    );
                } else {
                    $this->recordPass('Database version', "MySQL {$version}", 'SPEC 11.1');
                }
            }

        } catch (\Throwable $e) {
            $this->recordFail('Database', $e->getMessage(), 'SPEC 11.1');
        }
    }

    /**
     * 🛑 §8.1.9's first named check: a missing DNS wildcard for the
     * documentation zone.
     *
     * The only honest way to ask "does a wildcard exist" over DNS is to
     * resolve a name **nobody created**. A random label under the apex can be
     * answered by a wildcard record and by nothing else, so an answer is proof
     * and silence is proof of absence. Asking for the apex instead would pass
     * on every installation, wildcard or not, which is the shape of check that
     * reassures an operator into production.
     *
     * 🛑 A **failure** for the documentation zone and a warning for previews,
     * and the asymmetry is the point. Without the docs wildcard every project
     * this installation creates is unreachable at DNS — the product does not
     * work, and it fails before any request reaches the edge, so nothing in a
     * log says why. Previews without theirs are a feature that silently does
     * not work, which is bad and is not the product being down.
     *
     * Deliberately not asserted: that the wildcard points at this
     * installation. The addresses are reported so an operator can see them,
     * but anycast, round-robin and CDN fronting all make "the apex and a
     * random label answer differently" a normal condition, and a check with
     * false positives on healthy installations is one that gets switched off.
     * §8.10.11's issuance path is where pointing-here is enforced, per
     * hostname, where it has a verdict to attach it to.
     */
    /**
     * 🛑 Is the database link actually encrypted? (SPEC 9.3, ASVS V12.3.1.)
     *
     * Phase 36's exit criterion names "a non-TLS database link" as one of the
     * seven conditions this command must catch, and Phase 36's build log
     * recorded all seven as present. This one was not: `checkDatabase()` above
     * reads the server VERSION, which is a different fact. Phase 37's ASVS
     * matrix found it, which is what a matrix is for.
     *
     * Read from the session's own cipher rather than from configuration,
     * because `MYSQL_ATTR_SSL_CA` being set says what was asked for and
     * `Ssl_cipher` says what happened. A CA path that does not resolve, a
     * server built without TLS and a `require_secure_transport` the client
     * silently did not honour all look correct in the configuration file.
     *
     * Severity: a warning rather than a failure, and the reason is in the
     * detail. §11's profile is one host, where every hop is a Docker bridge
     * that never reaches a physical network; a check that went red on the
     * shipped default is a check operators learn to scroll past. It says
     * plainly which configuration makes it a must-fix.
     */
    private function checkDatabaseTransport(): void
    {
        $ref = 'SPEC 9.3';

        try {
            /** @var object{Variable_name: string, Value: string}|null $row */
            $row = DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");

            if ($row === null) {
                /*
                 * Not MySQL, or a server that does not expose the variable.
                 * Reporting "unencrypted" here would be a guess presented as a
                 * finding, which is worse than reporting nothing.
                 */
                $this->recordWarn(
                    'Database transport',
                    'This server does not report Ssl_cipher, so DocUp cannot tell whether the link is '
                    .'encrypted. Check it at the server.',
                    $ref,
                );

                return;
            }

            $cipher = trim($row->Value);

            if ($cipher !== '') {
                $this->recordPass('Database transport', "encrypted ({$cipher})", $ref);

                return;
            }

            $host = (string) config('database.connections.'.config('database.default').'.host');

            $this->recordWarn(
                'Database transport',
                "The link to [{$host}] is NOT encrypted. On the single-host profile every hop is a "
                .'Docker bridge on this host, which is why this is a warning. 🛑 It is a must-fix the '
                .'moment the database lives anywhere else: set MYSQL_ATTR_SSL_CA to the CA bundle of '
                .'the server, and require_secure_transport=ON at the server, then run this check '
                .'again - it reads the session cipher, so it tells you whether the client honoured it.',
                $ref,
            );
        } catch (\Throwable $e) {
            $this->recordWarn('Database transport', $e->getMessage(), $ref);
        }
    }

    /**
     * 🛑 Custom domains serving without HSTS (ASVS 5.0.0 V3.4.1).
     *
     * §8.10.19 makes HSTS default to **off** and that default is right: a
     * hostname an operator has just pointed at DocUp may also serve their own
     * application, and committing it to HTTPS-only for a year - on a product's
     * initiative, over paths the product has never seen - breaks sites DocUp
     * is not responsible for. `includeSubDomains` makes that worse, which is
     * why it is a validation error over another tenant's hostname.
     *
     * But a deliberate default is not the same as a visible one. Before Phase
     * 37 nothing in the product told an operator that a verified, serving
     * custom domain had no HSTS policy, so the honest reading of V3.4.1 was
     * "not met, and nobody would ever find out". This check is the half that
     * makes the compensating control true: the matrix row for V3.4.1 states
     * that DocUp defaults HSTS off and reports every domain where it is off,
     * and this is what does the reporting.
     *
     * A warning rather than a failure, for the same reason the database
     * transport check warns: it is reporting the shipped default, and a check
     * that goes red on the shipped default is a check operators learn to
     * scroll past - which costs more than it finds.
     */
    private function checkHsts(): void
    {
        $ref = 'SPEC 8.10.19';

        try {
            $serving = Domain::query()
                ->withoutGlobalScopes()
                ->where('kind', 'custom')
                ->where('state', 'active')
                ->get(['host', 'hsts_max_age', 'shared_origin']);

            if ($serving->isEmpty()) {
                $this->recordPass('HSTS', 'no custom domain is serving yet', $ref);

                return;
            }

            $without = $serving->filter(static fn (Domain $d): bool => $d->hsts_max_age === null);

            if ($without->isEmpty()) {
                $this->recordPass(
                    'HSTS',
                    'every serving custom domain carries a policy ('.$serving->count().')',
                    $ref,
                );

                return;
            }

            /*
             * Named, up to five, rather than counted. "3 domains" sends an
             * operator to a list; the hostnames are the remedy's argument.
             */
            $named = $without->take(5)->map(static fn (Domain $d): string => $d->host)->implode(', ');
            $more = $without->count() > 5 ? ' and '.($without->count() - 5).' more' : '';

            $this->recordWarn(
                'HSTS',
                "No HSTS policy on {$without->count()} of {$serving->count()} serving custom domains: "
                ."{$named}{$more}. A first visit over plaintext is therefore downgradeable, even though "
                .'every later one is redirected to HTTPS. 🛑 Off is the deliberate default (a hostname '
                .'may serve the operator\'s own application too, and a year of HTTPS-only is not a '
                .'product\'s decision to make), so this is a warning: set a max-age per domain where '
                .'you own the whole hostname. includeSubDomains is refused on a shared apex.',
                $ref,
            );
        } catch (\Throwable $e) {
            $this->recordWarn('HSTS', $e->getMessage(), $ref);
        }
    }

    private function checkDnsWildcard(): void
    {
        /*
         * The two zones a wildcard is actually for. `app` is one host and
         * `assets` is one host, so neither needs one; listing them would make
         * two thirds of this check noise.
         */
        foreach (['docs' => true, 'preview' => false] as $key => $required) {
            $origin = config('docup.origins.'.$key);

            if (! is_string($origin) || $origin === '') {
                continue;
            }

            $host = parse_url(str_contains($origin, '//') ? $origin : '//'.$origin, PHP_URL_HOST);
            $apex = strtolower(trim(is_string($host) ? $host : $origin, '.'));
            $label = ucfirst($key).' DNS wildcard';

            if ($apex === '') {
                continue;
            }

            /*
             * 🛑 `*.localhost` resolves to the loopback by convention on every
             * platform the development compose file targets, and the shipped
             * defaults are `*.localhost` names. Reporting a missing wildcard
             * record for them would make `doctor` red on a correct first-run
             * installation, which is the one moment §4.3/8 says decides
             * everything.
             */
            if ($apex === 'localhost' || str_ends_with($apex, '.localhost')) {
                $this->recordPass(
                    $label,
                    "{$apex} is a .localhost name; every label under it resolves to the loopback by convention, so no record is needed.",
                    'SPEC 8.1.9',
                );

                continue;
            }

            $resolvers = config('domains.resolvers');

            if (! is_array($resolvers) || $resolvers === []) {
                $this->recordWarn(
                    $label,
                    "cannot check: no DNS-over-HTTPS resolvers are configured, so nothing can ask whether *.{$apex} exists. Set DOCUP_DNS_RESOLVERS.",
                    'SPEC 8.1.9',
                );

                continue;
            }

            // A name nobody created. Random per run, so a cached answer from a
            // previous run cannot make a missing wildcard look present.
            $probe = 'docup-doctor-'.bin2hex(random_bytes(6)).'.'.$apex;

            try {
                /*
                 * Through the container, so a test can substitute the pair
                 * without reaching into the DoH client. The binding below
                 * defaults to `fromConfig()`, which stays the one place the
                 * resolver list is built (§8.10.7 needs the verifier and the
                 * issuance endpoint asking the same resolvers, and two places
                 * reading `domains.resolvers` is two places that can disagree).
                 */
                $answer = app(AgreeingResolvers::class)->addresses($probe);
            } catch (\Throwable $caught) {
                $this->recordWarn($label, 'cannot check: '.$caught->getMessage(), 'SPEC 8.1.9');

                continue;
            }

            if ($answer->outcome === Outcome::Answered && $answer->values !== []) {
                $this->recordPass(
                    $label,
                    "*.{$apex} answers for a name nobody created (".implode(', ', array_slice($answer->values, 0, 4)).').',
                    'SPEC 8.1.9',
                );

                continue;
            }

            /*
             * 🛑 Only ONE of the three outcomes is proof, and only proof may be
             * a failure. `Answered` with an empty set is the realistic
             * misconfiguration — the zone exists, the apex has records, and a
             * random label under it has no address — and it is the one this
             * check is for. `Unresolvable` and `Disagreed` mean a resolver had
             * a bad minute or a change is half propagated, which are not facts
             * about this installation at all. Failing on them would make
             * `doctor` red for somebody else's outage, and a report that goes
             * red for things the operator cannot fix is one they learn to
             * ignore — including the time it is right.
             */
            if ($answer->outcome !== Outcome::Answered) {
                $this->recordWarn(
                    $label,
                    $answer->outcome === Outcome::Unresolvable
                        ? "cannot confirm `*.{$apex}`: fewer than two resolvers answered for a random label under it."
                        : "cannot confirm `*.{$apex}`: the configured resolvers disagree about a random label under it, which is what a half-propagated change looks like.",
                    'SPEC 8.1.9',
                );

                continue;
            }

            $detail = "no wildcard record: a random label under {$apex} resolves to nothing";

            if ($required) {
                $this->recordFail(
                    $label,
                    $detail.'. Every project created under this apex is unreachable at DNS until `*.'.$apex.'` exists.',
                    'SPEC 8.1.9',
                );

                continue;
            }

            $this->recordWarn(
                $label,
                $detail.'. Pull-request previews will not resolve until `*.'.$apex.'` exists.',
                'SPEC 8.1.9',
            );
        }
    }

    /**
     * 🛑 §15.4: "NTP is a requirement, not an assumption … `doctor` MUST
     * check clock skew."
     *
     * What this measures and what it cannot, stated plainly, because a clock
     * check that is read as more than it is is worse than none.
     *
     * It measures the skew between the **two clocks this installation actually
     * uses to decide things**: PHP writes a grant's `expires_at` and a SAML
     * assertion's validity window, and MySQL compares them. Those two drifting
     * apart expires sessions early, accepts assertions late, and presents as
     * users being logged out at random — with every component reporting
     * healthy. That pair is checkable from here, deterministically, with no
     * network and no new egress surface.
     *
     * It cannot detect an installation where both clocks are wrong **together**,
     * which is what an unsynchronised host looks like. No check inside the host
     * can: a second opinion has to come from outside it. So the pass detail
     * names NTP as the operator's job rather than implying it has been
     * verified, and the backwards-jump signal below is the one symptom of a
     * shared wrong clock that is visible from in here.
     *
     * The thresholds are §8.12.18's SAML window, not round numbers: 120
     * seconds is where assertions start being refused, so it is a failure, and
     * 2 seconds is far enough past normal jitter to be a real finding.
     */
    private function checkClockSkew(): void
    {
        $appZone = (string) config('app.timezone');

        if (strtoupper($appZone) !== 'UTC') {
            $this->recordFail(
                'Clock',
                "app.timezone is '{$appZone}', not UTC. Every stored timestamp and every comparison against one assumes UTC (§9.1).",
                'SPEC 15.4',
            );

            return;
        }

        try {
            /*
             * One round trip, and the application's clock read on both sides
             * of it, so the measurement includes the query latency rather than
             * attributing it to skew. Half the round trip is the best estimate
             * of when the server's answer was true.
             */
            $before = microtime(true);
            $server = (float) DB::scalar('SELECT UNIX_TIMESTAMP(NOW(3))');
            $after = microtime(true);

            $skew = $server - (($before + $after) / 2);

            /*
             * 🛑 Resolved through `SYSTEM`, which is MySQL's default and what
             * this installation reports. A check that printed `SYSTEM` would
             * be telling an operator the name of a lookup rather than its
             * answer, and the answer is the thing that can be wrong.
             */
            $session = (string) DB::scalar('SELECT @@session.time_zone');
            $zone = strtoupper($session) === 'SYSTEM'
                ? (string) DB::scalar('SELECT @@system_time_zone')
                : $session;
        } catch (\Throwable $caught) {
            $this->recordFail('Clock', 'cannot read the database clock: '.$caught->getMessage(), 'SPEC 15.4');

            return;
        }

        $magnitude = abs($skew);
        $reading = sprintf('%+.3fs between this process and the database', $skew);

        /*
         * 🛑 A separate finding from skew, because the two fail differently
         * and the epoch arithmetic above cannot see this one: `UNIX_TIMESTAMP(NOW())`
         * converts out of the session zone and back, so it is correct whatever
         * the zone is. What is NOT correct is a raw `NOW()` compared against a
         * DATETIME column — Eloquent writes those as UTC strings and MySQL
         * stores them verbatim, so a session zone of `Europe/London` makes
         * every retention sweep and partition boundary an hour wrong for half
         * the year, in the direction of deleting data early.
         */
        if (! in_array(strtoupper($zone), ['UTC', '+00:00', 'Z'], true)) {
            $this->recordFail(
                'Clock',
                "the database session time zone is {$zone}, not UTC. Timestamps are stored as UTC DATETIME strings, so "
                .'every raw `NOW()` comparison — retention sweeps, partition boundaries — is wrong by that offset, '
                ."and wrong in the direction of deleting data early. {$reading}.",
                'SPEC 15.4',
            );

            return;
        }

        if ($magnitude >= self::SKEW_FAIL_SECONDS) {
            $this->recordFail(
                'Clock',
                $reading.'. §8.12.18 refuses a SAML assertion past '.self::SKEW_FAIL_SECONDS
                .'s of skew, and grant expiry is written by one of these clocks and compared by the other.',
                'SPEC 15.4',
            );

            return;
        }

        if ($magnitude >= self::SKEW_WARN_SECONDS) {
            $this->recordWarn(
                'Clock',
                $reading.'. Past normal jitter; the two clocks are drifting and will reach §8.12.18\'s '
                .self::SKEW_FAIL_SECONDS.'s window if nothing synchronises them.',
                'SPEC 15.4',
            );

            return;
        }

        /*
         * 🛑 The one symptom of a clock that is wrong on BOTH sides which is
         * visible from inside the host: an audit event in the future. §8.22.1's
         * events are append-only and written with the application's clock, so
         * a row dated after now means the clock went backwards since it was
         * written — a leap correction, a restored snapshot, or a host that was
         * never synchronised and has just been.
         */
        $future = $this->newestAuditEventAhead();

        if ($future !== null && $future >= self::SKEW_WARN_SECONDS) {
            $this->recordWarn(
                'Clock',
                sprintf(
                    'the newest audit event is %.0fs in the future, so this clock has gone backwards since it was written. '
                    .'%s now, but §8.22.1\'s chain is ordered by a clock that moved.',
                    $future,
                    $reading,
                ),
                'SPEC 15.4',
            );

            return;
        }

        $this->recordPass(
            'Clock',
            $reading.", session zone {$zone}. This compares the two clocks DocUp decides with; "
            .'an unsynchronised host where both are wrong together is only visible to NTP, which stays the operator\'s job.',
            'SPEC 15.4',
        );
    }

    /**
     * How far ahead of now the newest audit event is, in seconds, or null.
     *
     * Null rather than zero for an installation with no events yet, so a fresh
     * install is not reported as having a healthy signal it has not produced.
     */
    private function newestAuditEventAhead(): ?float
    {
        try {
            $newest = DB::scalar('SELECT MAX(occurred_at) FROM `audit_events`');
        } catch (\Throwable) {
            // The table may not exist yet on a half-migrated installation, and
            // `checkPartitions()` is the check that says so.
            return null;
        }

        if (! is_string($newest) || $newest === '') {
            return null;
        }

        return max(0.0, Carbon::parse($newest, 'UTC')->getTimestamp() - (float) time());
    }

    /** 🛑 A weak framework default, not a DocUp one - which is why it is checked. */
    private function checkArgon(): void
    {
        $memory = (int) config('hashing.argon.memory');

        if ($memory < 19456) {
            $this->recordFail(
                'Password hashing',
                "Argon2id memory is {$memory} KiB, below the OWASP floor of 19456 KiB. Laravel's "
                .'own default is 1024, so this is a configuration that must be set, not inherited.',
                'SPEC 8.12.16',
            );

            return;
        }

        $this->recordPass('Password hashing', "Argon2id m={$memory} KiB, t=".(int) config('hashing.argon.time'), 'SPEC 8.12.16');
    }

    /**
     * 🛑 Somebody must be able to create the first organisation.
     *
     * §12 gives `installation.organisation.create` to `installation_owner`
     * alone and §8.13.6 forbids any bearer token from holding it, so an
     * installation with no owner cannot be bootstrapped — not through the
     * dashboard, not through the API, not at all. Phase 33 found that
     * `docup:install` had never written the role, so every installation created
     * before this check was in exactly that state while reporting healthy.
     *
     * A **failure** rather than a warning. A warning is for a configuration
     * that is worse than it could be; this is a product that cannot be used,
     * and §4.3/8's "a self-hoster's first ten minutes decide everything" is
     * the argument for saying so in the loudest register available.
     */
    private function checkInstallationOwner(): void
    {
        if (! class_exists(RoleAssignment::class)) {
            return;
        }

        /*
         * 🛑 The same class `docup:install` writes through. Two queries would
         * be two definitions of "owned", and the one that drifts is the one in
         * the check nobody reads until something is already wrong.
         */
        $owners = app(InstallationOwners::class)->count();

        if ($owners > 0) {
            $this->recordPass(
                'Installation owner',
                $owners === 1 ? 'one installation owner' : $owners.' installation owners',
                'SPEC 12',
            );

            return;
        }

        $this->recordFail(
            'Installation owner',
            'no user holds the installation_owner role, so nobody can create the first '
                .'organisation - installation.organisation.create belongs to that role alone '
                .'and SPEC 8.13.6 forbids any API token from holding it. Run docup:install to '
                .'create the first administrator, or grant the role to an existing account.',
            'SPEC 12',
        );
    }

    /**
     * 🛑 §8.13.2: "On a fresh single-operator install the owner holds both,
     * and `doctor` MUST surface the combination as a finding." (RM-131.)
     *
     * Two warnings and no failure. Holding both is legitimate on a
     * single-operator installation — the specification says so — and nobody
     * holding the security role leaves identity-provider configuration and
     * the audit export without an owner, which is worse than it could be but
     * not broken. Counts, never names: a doctor report gets pasted into
     * issues, and a list of who holds the keys does not belong in one.
     */
    /**
     * §8.12.2's installable drivers (RM-133): which were admitted, and which
     * the registry refused and why. A refused driver is otherwise silent — it
     * simply does not exist — and the operator who installed it would find
     * out from a reader who cannot sign in.
     */
    private function checkThirdPartyDrivers(): void
    {
        $problems = DriverRegistry::thirdPartyProblems();
        $admitted = DriverRegistry::thirdPartyTypes();

        if ($problems !== []) {
            $this->recordWarn('Third-party drivers', 'refused: '.implode('; ', $problems), 'SPEC 8.12.2');

            return;
        }

        if ($admitted === []) {
            // Reported either way, so the number of checks `doctor` prints —
            // which the README states and FirstRunTest asserts — does not
            // depend on what a test or an installation happens to register.
            $this->recordPass('Third-party drivers', 'none registered: only the shipped drivers are in use.', 'SPEC 8.12.2');

            return;
        }

        $this->recordPass(
            'Third-party drivers',
            'admitted: '.implode(', ', $admitted).'. Each is off until DOCUP_PERMITTED_AUTH_TYPES names it.',
            'SPEC 8.12.2',
        );
    }

    private function checkSeparationOfDuty(): void
    {
        if (! class_exists(RoleAssignment::class)) {
            return;
        }

        $duty = app(SeparationOfDuty::class);
        $admins = $duty->securityAdmins();

        if ($admins === 0) {
            $this->recordWarn(
                'Separation of duty',
                'nobody holds installation_security_admin, so installation identity providers and the '
                    .'audit export have no holder. Grant it with docup:roles:assign <email> '
                    .'installation_security_admin.',
                'SPEC 8.13.2',
            );

            return;
        }

        $combined = $duty->combined();

        if ($combined > 0) {
            $this->recordWarn(
                'Separation of duty',
                ($combined === 1 ? 'one person holds' : $combined.' people hold')
                    .' both installation_owner and installation_security_admin. Expected on a '
                    .'single-operator installation; otherwise grant installation_security_admin to '
                    .'someone else with docup:roles:assign and remove it from the owner with '
                    .'docup:roles:revoke.',
                'SPEC 8.13.2',
            );

            return;
        }

        $this->recordPass(
            'Separation of duty',
            ($admins === 1 ? 'one security administrator' : $admins.' security administrators')
                .', none of them an installation owner',
            'SPEC 8.13.2',
        );
    }

    private function checkDevelopmentServices(): void
    {
        if (! app()->environment('production')) {
            $this->recordPass('Development services', 'not a production environment; MailPit and phpMyAdmin are expected', 'SPEC 8.1.3');

            return;
        }

        $reachable = [];

        foreach (['mailpit' => 8025, 'phpmyadmin' => 80] as $host => $port) {
            $socket = @fsockopen($host, $port, $errno, $errstr, 0.3);

            if ($socket !== false) {
                fclose($socket);
                $reachable[] = $host;
            }
        }

        if ($reachable !== []) {
            $this->recordFail(
                'Development services',
                'reachable in production: '.implode(', ', $reachable)
                .'. These must not exist in a production deployment.',
                'SPEC 8.1.3',
            );

            return;
        }

        $this->recordPass('Development services', 'not reachable', 'SPEC 8.1.3');
    }

    /**
     * 🛑 SPEC 8.18.5: doctor MUST test mail delivery, because a self-hoster with
     * no working SMTP otherwise gets silent failure on exactly the notification
     * that matters most - the build-failure email.
     */
    private function checkMail(): void
    {
        $mailer = (string) config('mail.default');

        if (in_array($mailer, ['log', 'array'], true)) {
            $this->recordWarn(
                'Mail delivery',
                "the [{$mailer}] mailer is configured, so no mail leaves this installation. "
                .'Build-failure notifications will be written to the log and nowhere else.',
                'SPEC 8.18.5',
            );

            return;
        }

        try {
            Mail::raw('DocUp doctor connectivity check.', static function ($message): void {
                $message->to('doctor@localhost')->subject('DocUp doctor');
            });

            $this->recordPass('Mail delivery', "sent a test message via [{$mailer}]", 'SPEC 8.18.5');
        } catch (\Throwable $e) {
            $this->recordFail('Mail delivery', $e->getMessage(), 'SPEC 8.18.5');
        }
    }

    /**
     * Checks SPEC 8.1.9 requires that this phase cannot yet perform.
     *
     * Reported rather than omitted: a doctor command that silently lacks half
     * its checks reads as a clean bill of health.
     */
    /**
     * §8.1.9's "an unsandboxed build runtime", plus everything else §8.5.9
     * and §8.5.12 give an operator to get wrong.
     *
     * 🛑 **Four separate findings rather than one "sandbox ok".** Each has
     * a different fix and a different severity, and collapsing them would
     * mean an operator with a perfectly good proxy and no isolation
     * declaration reading one red line that does not say which.
     */
    /**
     * 🛑 §8.22.1: the anchor is only independent if it is stored somewhere
     * the database cannot reach.
     *
     * A warning, not a failure, because an installation with no digest still
     * has a verifying chain — it just cannot prove the chain was not rewritten
     * wholesale by somebody holding both the database and `k_audit`. Promoting
     * it to a failure would stop the dead-simple single-host install that most
     * operators begin with, and §8.1.9's contract is that `doctor` tells the
     * truth about the posture rather than refusing to run until it is perfect.
     *
     * An unwritable configured path IS close to a failure in effect: the
     * operator asked for the independent store and is not getting one, and
     * `docup:audit:anchor` will carry on succeeding while the digest silently
     * stays empty. It is reported with the directory named so the fix is one
     * `chown` away.
     */
    private function checkAuditAnchorDigest(): void
    {
        $digest = app(AnchorDigest::class);
        $path = $digest->path();

        if ($path === null) {
            $this->recordWarn(
                'Audit anchor digest',
                'DOCUP_AUDIT_ANCHOR_DIGEST is not set, so `docup:audit:verify` compares the database '
                .'with itself; set it to a path on storage the database server cannot write',
                'SPEC 8.22.1',
            );

            return;
        }

        $directory = dirname($path);

        if (! is_dir($directory)) {
            // Not yet created is not yet broken: the first anchor run makes it.
            // Reported anyway, because an operator who typed the path into .env
            // and never ran `docup:audit:anchor` has no digest and does not
            // know it.
            $this->recordWarn(
                'Audit anchor digest',
                $directory.' does not exist; it is created by the first `docup:audit:anchor` run',
                'SPEC 8.22.1',
            );

            return;
        }

        if (! is_writable(is_file($path) ? $path : $directory)) {
            $this->recordWarn(
                'Audit anchor digest',
                $path.' is not writable by the application user, so anchors are recorded in the '
                .'database and nowhere else',
                'SPEC 8.22.1',
            );

            return;
        }

        $broken = $digest->brokenLines();

        if ($broken !== []) {
            $this->recordFail(
                'Audit anchor digest',
                count($broken).' line(s) of '.$path.' no longer chain to their predecessor; the '
                .'digest file has been edited. Run `docup:audit:verify` for the detail.',
                'SPEC 8.22.1',
            );

            return;
        }

        $this->recordPass(
            'Audit anchor digest',
            count($digest->entries()).' anchor(s) recorded independently at '.$path,
            'SPEC 8.22.1',
        );
    }

    private function checkBuildSandbox(): void
    {
        $policy = SandboxPolicy::fromConfig();

        if (! $policy->buildsEnabled) {
            $this->recordPass(
                'Build sandbox',
                'hosting-only mode: no repository code runs on this installation',
                'SPEC 8.1.7',
            );

            return;
        }

        /*
         * A failure rather than a warning in production, because that is
         * what §8.5.11 makes it: the application refuses to boot. Reporting
         * it as a warning here would describe an installation that will not
         * start as merely imperfect.
         */
        if ($policy->isolation === null) {
            $this->recordFail(
                'Build isolation declaration',
                'DOCUP_BUILD_ISOLATION is unset. Production boot is refused without it, because '
                .'builds execute code from the repositories you connect and the choice of what '
                .'separates that code from this host is not one DocUp makes for you. Set gvisor '
                .'(recommended) or runc.',
                'SPEC 8.5.11',
            );
        } elseif ($policy->isolation === 'runc') {
            $this->recordWarn(
                'Build isolation declaration',
                'hardened runc: builds share this host kernel. gVisor (runsc) is the documented '
                .'production recommendation; runc is supported and is the default for '
                .'compatibility reasons, not security ones.',
                'SPEC 8.5.11',
            );
        } else {
            $this->recordPass('Build isolation declaration', $policy->isolation, 'SPEC 8.5.11');
        }

        if ($policy->egress->isUnrestricted()) {
            $this->recordWarn(
                'Build egress',
                'unrestricted: builds can reach any address this host can. The §8.5.9 allowlist '
                .'and the nftables backstop are both off.',
                'SPEC 8.5.9',
            );
        } else {
            $allowlist = EgressAllowlist::load();

            if ($allowlist->isEmpty()) {
                $this->recordFail(
                    'Build egress allowlist',
                    'no hosts could be read from '.$allowlist->path.'. The proxy refuses to start on '
                    .'an unreadable allowlist, so builds have no network at all - including the '
                    .'fetcher, which cannot reach a git host.',
                    'SPEC 8.5.9',
                );
            } else {
                $this->recordPass(
                    'Build egress allowlist',
                    count($allowlist->hosts).' hosts',
                    'SPEC 8.5.9',
                );
            }
        }

        /*
         * 🛑 Read from the spool, because this process has no runtime
         * socket and cannot run the self-test itself (§8.5.13). A missing
         * verdict is reported as missing rather than as unknown: no runner
         * has started since this spool existed, so nothing has checked.
         */
        $verdict = app(Spool::class)->readSelfTest();

        if ($verdict === null) {
            $this->recordFail(
                'Build network isolation self-test',
                'no verdict in the spool. The runner writes one at start-up (§8.5.12); if the '
                .'runner is running and this is empty, it is not sharing this spool directory.',
                'SPEC 8.5.12',
            );
        } elseif (! $verdict['passed']) {
            $this->recordFail('Build network isolation self-test', $verdict['summary'], 'SPEC 8.5.12');
        } else {
            $this->recordPass(
                'Build network isolation self-test',
                'passed '.(int) ((time() - $verdict['at']) / 60).' minutes ago',
                'SPEC 8.5.12',
            );
        }
    }

    /**
     * §8.16's engine: its limits, its reachability, and §8.16.1's threshold.
     *
     * 🛑 Four findings, and the first is a **pass** that exists to be read
     * rather than to be green. §8.16.2 requires the default engine's limits to
     * be stated in the product UI, and ADR 0004 gives the reason: "Why can't I
     * find `go`?" is the real first support question. An operator running
     * `doctor` on a report of broken search needs the answer in front of them,
     * not a link to it.
     *
     * The numbers come from {@see SearchEngine::limits()}, which reads the
     * running server — `innodb_ft_min_token_size` is a server variable, and a
     * `doctor` printing the specification's 3 while the server said 4 would be
     * confidently wrong about the one number being asked about.
     */
    /**
     * §8.17's analytics, and the three numbers an operator can believe are in
     * force when they are not.
     *
     * 🛑 Every branch here is a PASS or a WARNING, never a failure. An
     * installation with analytics off is correct — it is the shipped default
     * — and an installation whose configured retention was clamped is working
     * as specified. What makes these worth printing is that each one is a
     * number an operator may have written into a privacy notice: the clamp is
     * silent at runtime, and the value they typed is the value they will quote.
     */
    private function checkAnalytics(): void
    {
        $enabled = config('analytics.enabled') === true;

        if (! $enabled) {
            $this->recordPass(
                'Analytics',
                'off (DOCUP_ANALYTICS_ENABLED). §8.17.1 ships it off; no project switch can turn it on.',
                'SPEC 8.17.1',
            );

            return;
        }

        $mode = config('analytics.consent.mode') === 'assumed' ? 'assumed' : 'required';

        if ($mode === 'assumed') {
            /*
             * 🛑 A warning, and the wording is careful. §8.17.1 forbids this
             * product from claiming that cookieless analytics is consent-free,
             * so `assumed` does not mean DocUp thinks no consent is needed — it
             * means the operator has asserted a lawful basis established
             * elsewhere. Printing it is how an operator who inherited the
             * installation finds out that assertion was made on their behalf.
             */
            $this->recordWarn(
                'Analytics consent',
                'mode `assumed`: measurement is recorded without checking a consent signal, '
                .'on the operator\'s assertion of a lawful basis established elsewhere. DocUp makes no '
                .'consent-exemption claim. Set DOCUP_ANALYTICS_CONSENT_MODE=required to enforce a signal.',
                'SPEC 8.17.1',
            );
        } else {
            $signal = config('analytics.consent.signal');

            /*
             * 🛑 This row is the one an operator reads when they need a
             * compliance answer to be true, so it has been wrong twice in two
             * different directions and both are worth remembering.
             *
             * It first said "nothing is recorded unless window.X === true",
             * which over-claimed: {@see \App\Analytics\AnalyticsGate::decide()}
             * consulted no consent signal at all, and the search-query rollup
             * was written without one. It was then corrected to *describe* that
             * boundary — accurate, and an admission that a mode named
             * `required` governed two of three visitor-linked writes.
             *
             * §8.17.1's scope was amended on 2026-12-06 and the behaviour
             * changed to match it: every visitor-linked write now requires a
             * client assertion. So the row says what is governed and names the
             * one thing that is not, because "all measurement" would be the
             * third wrong version of this sentence — broken-link records are
             * deliberately outside, and an operator who assumed otherwise would
             * be surprised by a table that fills with no consent anywhere.
             *
             * 🛑 And the fourth wrong version, caught in review before it
             * shipped: the unset-signal case used to read "so nothing
             * visitor-linked records", which the SERVER cannot promise. It
             * never reads the signal name — `AddonsPayload` drops it from the
             * payload, so DocUp's own chrome asserts nothing, and that is the
             * true statement. A hand-made request is a different matter and
             * {@see \App\Analytics\AnalyticsGate} says so at length. Every
             * sentence in this row is therefore about what a reader's browser
             * does, which is the only thing this configuration decides.
             */
            $this->recordPass(
                'Analytics consent',
                sprintf(
                    'mode `required`: every visitor-linked write needs a consent assertion from the client. '
                    .'Page views and page feedback are sent only when window.%s === true in the reader\'s '
                    .'browser; a search query is recorded only when the search request asserts that same '
                    .'consent, which the chrome does from the document\'s own origin and only then (a '
                    .'search still answers in full either way, so a caller that asserts nothing is answered '
                    .'and not counted). Broken-link records are outside consent by §8.17.1\'s amended '
                    .'scope: they carry no visitor identifier, and they follow the two analytics switches '
                    .'alone.',
                    is_string($signal) && $signal !== '' ? $signal : '(unset — so this installation\'s chrome asserts nothing and no reader\'s browser records)',
                ),
                'SPEC 8.17.1',
            );
        }

        /* §8.17.5's floor, which cannot be configured downward. */
        $reports = app(AnalyticsReports::class);
        $configuredK = (int) config('analytics.k_anonymity');

        if ($configuredK !== $reports->threshold()) {
            $this->recordWarn(
                'Analytics k-anonymity',
                sprintf(
                    'configured %d, in force %d. §8.17.5\'s floor is %d: a threshold below it is the '
                    .'feature switched off while the configuration still says it is on.',
                    $configuredK,
                    $reports->threshold(),
                    AnalyticsReports::MIN_K,
                ),
                'SPEC 8.17.5',
            );
        } else {
            $this->recordPass(
                'Analytics k-anonymity',
                sprintf(
                    '%d distinct visitors before a search query is displayed. A visitor is one truncated '
                    .'network per day (a /24, or a /64 for IPv6), not a person: one reader on several '
                    .'networks counts several times, and one office behind a single address counts once.',
                    $reports->threshold(),
                ),
                'SPEC 8.17.5',
            );
        }

        /* §20.3's 25-month ceiling, clamped rather than honoured. */
        $retention = app(AnalyticsRetention::class);

        if ($retention->clamped()) {
            $this->recordWarn(
                'Analytics retention',
                sprintf(
                    'configured %d days, in force %d. §20.3 bounds these classes to %d–%d days '
                    .'(25 months is the audience-measurement ceiling §8.17.2 documents), so the '
                    .'configured value is clamped — do not quote it in a privacy notice.',
                    app(Retention::class)->configured(RetentionClass::PageViews) ?? 0,
                    $retention->retentionDays(),
                    AnalyticsRetention::MIN_DAYS,
                    AnalyticsRetention::MAX_DAYS,
                ),
                'SPEC 20.3',
            );
        } else {
            $this->recordPass(
                'Analytics retention',
                sprintf('%d days, purged nightly on a UTC day boundary', $retention->retentionDays()),
                'SPEC 8.17.4',
            );
        }

        /*
         * 🛑 The salt, by AGE and never by value. A rotation that stopped
         * leaves days of salts in place, and the symptom — rollups that can
         * all be re-linked to each other — is invisible from every other
         * angle.
         *
         * This check used to be `count() > 2`, reasoning that more than two is
         * more than today and yesterday. The reasoning holds; the converse
         * does not, and the converse is what a PASS asserts. An installation
         * whose scheduler stopped after one busy day and whose traffic resumed
         * a week later stores exactly two rows — one a week old, one today\'s
         * — so the count said two and the check said PASS while a week-old
         * day\'s rollups were still re-linkable from a known address. Review
         * found it.
         *
         * Yesterday is permitted because the purge runs at 03:50 UTC: between
         * midnight and then, yesterday\'s salt is expected to still be there
         * and warning about it would train an operator to ignore the check.
         * Anything older than yesterday is a stopped rotation whatever the
         * count.
         */
        $saltStore = app(DailySalt::class);
        $salts = $saltStore->count();
        $oldest = $saltStore->oldestDay();
        $yesterday = CarbonImmutable::now('UTC')->startOfDay()->subDay();

        if ($oldest !== null && $oldest->lessThan($yesterday)) {
            $this->recordWarn(
                'Analytics salt rotation',
                sprintf(
                    'the oldest stored salt is for %s, %d days before yesterday, with %d stored in all. '
                    .'Rotation destroys all but today\'s, so a salt older than yesterday means '
                    .'docup:analytics-retention has not run — and §8.17.3\'s "yesterday\'s salt cannot '
                    .'re-link today\'s visitors" does not currently hold for those days.',
                    $oldest->toDateString(),
                    $oldest->diffInDays($yesterday),
                    $salts,
                ),
                'SPEC 8.17.3',
            );
        } else {
            $this->recordPass(
                'Analytics salt rotation',
                sprintf(
                    '%d stored, none older than yesterday; rotated nightly and DESTROYED, not archived',
                    $salts,
                ),
                'SPEC 8.17.3',
            );
        }
    }

    private function checkSearch(): void
    {
        /** @var SearchEngine $engine */
        $engine = app(SearchEngine::class);
        $limits = $engine->limits();

        $this->recordPass(
            'Search engine',
            sprintf(
                '%s; shortest indexed word %d character%s, %d stopwords, no stemming%s. '
                .'A two-character term such as `go` is not in the index at all.',
                $engine->driver()->label(),
                $limits->minTokenSize,
                $limits->minTokenSize === 1 ? '' : 's',
                $limits->stopwordCount,
                $limits->typoTolerance ? ', typo tolerance on' : ', no typo tolerance',
            ),
            'SPEC 8.16.2',
        );

        /*
         * 🛑 Reachability, as a FAILURE for the optional engine only.
         *
         * §8.16.1 makes the default engine serviceless precisely so that the
         * optional one's outage is survivable — and the default engine is the
         * database this command is already talking to, so it cannot be
         * unreachable without everything else having failed first. An
         * unreachable Meilisearch, though, means every search returns nothing
         * while every page still renders, which is the kind of outage nobody
         * notices for a week.
         */
        if ($engine->driver()->needsAService() && ! $engine->isReachable()) {
            $this->recordFail(
                'Search engine reachable',
                $engine->driver()->label().' is configured and not answering. Search returns nothing.',
                'SPEC 8.16.1',
            );
        }

        /* 🛑 §8.16.1's "doctor warning at the threshold". */
        $threshold = config('docup.search.meilisearch_recommended_above_sections');
        $threshold = is_numeric($threshold) ? (int) $threshold : 200_000;
        $sections = $engine->sectionCount();

        /*
         * 🛑 The figures in this message were measured, replaced once, and
         * are the reason this row exists at all — so they are worth guarding.
         *
         * It used to say "p95 80 ms against 10 ms unfiltered at that size",
         * taken from §8.16.11's measurement at ~200,000 sections. Phase 37 ran
         * §9.2's own scale (`docup:perf:seed`, 500,004 sections) and found the
         * **`MATCH` predicate alone costs ~199 ms** there - a bare `COUNT(*)`
         * over the corpus for a rare term, no ranking, no scope filter, no
         * rows returned. §9.2's whole 200 ms budget goes on the index lookup.
         * The shipped query, with §8.16.3's three-level boost, measured 774 ms.
         *
         * 🛑 Narrowing the scope does not recover it: the same term over one
         * project's 10,000 sections measured 195.56 ms, and five builds against
         * twenty were indistinguishable. The cost tracks the corpus, not the
         * reader's reach, which is why this row is about the driver and not
         * about how much a reader may see.
         *
         * An operator reads this row to decide whether to run another service.
         * Quoting 80 ms where the floor is 199 ms is not a stale number, it is
         * advice that would keep somebody on a driver that cannot meet the
         * budget at this size. §18.4's consequence column pre-decided this
         * case, and this is it being applied.
         */
        if ($engine->driver() === SearchDriver::MysqlFulltext && $sections > $threshold) {
            $this->recordWarn(
                'Search index size',
                sprintf(
                    'about %s sections, above the %s at which Meilisearch is recommended. '
                    .'Measured at 500,004 sections: the full-text index lookup alone costs about '
                    .'199 ms there - before ranking, before the reader scope, before PHP - which is '
                    .'the whole of the 200 ms search budget in SPEC 9.2. The ranked query measured '
                    .'774 ms. Reducing what a reader may search does not help: one project of '
                    .'10,000 sections measured the same as the whole corpus, because the cost '
                    .'tracks the index rather than the scope. Above this threshold Meilisearch is '
                    .'the recommended driver, not an alternative one: set '
                    .'DOCUP_SEARCH_DRIVER=meilisearch.',
                    number_format($sections),
                    number_format($threshold),
                ),
                'SPEC 8.16.1',
            );
        } else {
            $this->recordPass(
                'Search index size',
                sprintf('about %s sections, below the %s threshold', number_format($sections), number_format($threshold)),
                'SPEC 8.16.1',
            );
        }

        /*
         * 🛑 §8.12.21's gate, per project, as a WARNING.
         *
         * "A project's search MUST be disabled while its search generation lags
         * its policy generation" — a condition that persists until a reindex
         * runs and looks like an empty corpus from every other angle. A warning
         * rather than a failure: the installation is working as specified and
         * failing closed, which is correct behaviour and not a fault. What is
         * wrong is nobody knowing, which is what this line is for.
         */
        $stale = DB::table('projects')
            ->whereColumn('search_policy_generation', '<', 'policy_generation')
            ->where('search_generation', '>', 0)
            ->count();

        if ($stale > 0) {
            $this->recordWarn(
                'Search generation gate',
                sprintf(
                    '%d project%s ha%s search DISABLED because its index predates the current policy. '
                    .'Disabled rather than stale, because stale results would be documents the new policy '
                    .'refuses. Run `docup:search-index` to re-enable.',
                    $stale,
                    $stale === 1 ? '' : 's',
                    $stale === 1 ? 's' : 've',
                ),
                'SPEC 8.12.21',
            );
        } else {
            $this->recordPass('Search generation gate', 'no project has search disabled', 'SPEC 8.12.21');
        }

        /*
         * §8.16.11's measured 28%: "50 republish cycles grew the index by 28%
         * and it plateaued there rather than reclaiming, with only
         * `OPTIMIZE TABLE` recovering the space." Reported because it does not
         * get better on its own and §10.9 puts the rebuild in a maintenance
         * window an application cannot choose.
         */
        $footprint = app(SearchRetention::class)->tableFootprint();

        if ($footprint['free_ratio'] >= 0.20) {
            $this->recordWarn(
                'Search index reclaimable space',
                sprintf(
                    '%.0f%% of search_documents is reclaimable. §8.16.11 measured this plateauing near 28%% '
                    .'rather than recovering; only OPTIMIZE TABLE returns it, and it locks the table. '
                    .'Run `docup:search-retention --optimize` in a maintenance window.',
                    $footprint['free_ratio'] * 100,
                ),
                'SPEC 8.16.11',
            );
        } else {
            /*
             * Reported either way (Phase 46: the README is true of the code). Absent below the
             * threshold, the number of checks `doctor` prints depended on how
             * fragmented this database's index happened to be: a fresh CI
             * database printed one fewer than a long-lived one, against a
             * README that states the count and a test that asserts it.
             */
            $this->recordPass(
                'Search index reclaimable space',
                sprintf(
                    '%.0f%% of search_documents is reclaimable, under the 20%% at which a rebuild is worth its lock.',
                    $footprint['free_ratio'] * 100,
                ),
                'SPEC 8.16.11',
            );
        }
    }

    /**
     * 🛑 The dashboard's compiled front-end assets exist (SPEC 8.1.9).
     *
     * Found in Phase 36 by following the README verbatim on a clean clone,
     * which is what the fifteen-minute exit criterion is for: `public/build`
     * is gitignored, so a fresh `git clone` has no Vite manifest and every
     * dashboard page renders a blank body with one console error. Nothing
     * else in the installation notices — the documentation serving path does
     * not touch Vite, so an operator can pass every other check, serve
     * documentation correctly, and still be unable to sign in and administer
     * any of it.
     *
     * A blank page is the worst possible failure mode for a first-run
     * experience, because it looks like the application is broken rather than
     * unbuilt. SPEC 4.3/8 is explicit that a self-hoster's first ten minutes
     * decide everything, so this says what to run.
     *
     * 🛑 There is deliberately no equivalent check for `vendor/`: without the
     * autoloader this command cannot run at all, so a check for it could
     * never report. The README's ordering is the only thing that can prevent
     * that one, which is why the dependency step comes first there.
     */
    /**
     * 🛑 TLS issuance can actually complete (SPEC 8.10.13, SPEC 8.10.18).
     *
     * TLS is mandatory on every serving host, so a misconfiguration here does
     * not degrade the installation — it makes every new hostname unreachable.
     * The two failures below are both silent from inside the application,
     * which is what puts them in a report rather than in a log.
     *
     * 🛑 Port 80 is the one that costs people days. An ACME `http-01`
     * validation reaches a hostname that has no certificate yet, so it arrives
     * on 80. Publish only 443 and every public issuance fails at the CA with
     * NOTHING logged on this side: the installation looks healthy, existing
     * certificates keep serving, and new domains simply never work.
     *
     * The `https`-on-a-served-hostname deadlock is deliberately NOT checked
     * here — SPEC 8.10.12 makes the application refuse to boot on it, so by
     * the time this command runs it cannot be true. A check for an
     * impossibility reads as reassurance and is worth nothing.
     */
    private function checkTlsIssuance(): void
    {
        /*
         * The published HTTP port, as Compose interpolates it. A front proxy
         * may map 80 to something else, which is why an unexpected value warns
         * rather than fails: this is advice the operator can overrule, and a
         * report that goes red for a supported topology is one they learn to
         * ignore.
         *
         * 🛑 Read from config, never `env()`. `env()` returns null once
         * `config:cache` has run, so an `env()` call here would report a PASS
         * on every production installation — including the ones that really
         * are unreachable on 80. Larastan caught it; see `config/tls.php`.
         */
        $http = config('tls.published_http_port');
        $http = is_scalar($http) ? (string) $http : '';

        if ($http !== '' && $http !== '80') {
            $this->recordWarn(
                'ACME http-01 reachability',
                "DOCUP_HTTP_PORT is {$http}, so this installation is not on port 80. An http-01 "
                .'validation reaches a hostname that has no certificate yet, so it arrives on 80 — '
                .'if nothing in front maps 80 here, every public issuance fails at the CA with '
                .'nothing logged on this side.',
                'SPEC 8.10.18',
            );
        } else {
            $this->recordPass(
                'ACME http-01 reachability',
                'port 80 is published, so an http-01 validation can reach a hostname with no certificate yet',
                'SPEC 8.10.18',
            );
        }

        /*
         * 🛑 An ACME directory with no registered account. §8.10.14 requires
         * an operator-supplied account — nothing is auto-registered, because
         * an ACME account is an agreement to a CA's terms and a rate budget
         * that is the operator's to spend. So configuring the directory and
         * stopping there is a half-finished state the application will not
         * finish for them, and the symptom is an issuance that fails at the
         * first order rather than at startup.
         */
        $directory = config('tls.acme.directory');

        if (! is_string($directory) || trim($directory) === '') {
            $this->recordPass(
                'ACME account',
                'no ACME directory configured, so the proxy obtains certificates on demand (SPEC 8.10.11)',
                'SPEC 8.10.14',
            );

            return;
        }

        if (AcmeAccount::query()->count() === 0) {
            $this->recordFail(
                'ACME account',
                "DOCUP_ACME_DIRECTORY is set to {$directory} but no ACME account is registered, so "
                .'every issuance will fail at its first order. Run `php artisan docup:tls:account`. '
                .'🛑 Nothing registers one for you: an ACME account is an agreement to that CA'."'".'s '
                .'terms and a rate budget that is yours to spend.',
                'SPEC 8.10.14',
            );

            return;
        }

        $this->recordPass(
            'ACME account',
            'an ACME account is registered for the configured directory',
            'SPEC 8.10.14',
        );
    }

    /**
     * 🛑 The application key is EFFECTIVE, not merely written down (SPEC 8.1.9).
     *
     * Found in Phase 36 by following the README verbatim, and it is the
     * nastiest of the first-run failures because every artefact looks right:
     * `docup:install` reports "APP_KEY generated", `.env` holds the key, and
     * the dashboard answers 500 with "No application encryption key has been
     * specified."
     *
     * The cause is a compose ordering nobody can see from inside the
     * container. `compose.yaml` passes `APP_KEY: ${APP_KEY}` into the app,
     * worker and scheduler, and Compose interpolates that from the host `.env`
     * **when the container is created**. `docup:install` writes the key after
     * the containers already exist, so they hold `APP_KEY=""` — and an empty
     * environment variable wins, because Laravel's dotenv loader does not
     * override variables the environment already defines.
     *
     * 🛑 `docker compose restart` does NOT fix it. Restart reuses the existing
     * container with its existing environment; only `up` re-reads `.env` and
     * recreates. Telling an operator to restart is worse than telling them
     * nothing, because it looks like a remedy and leaves the fault in place.
     *
     * Documentation serving never encrypts anything, so it keeps working
     * perfectly throughout — the same asymmetry as the compiled assets below,
     * and the reason both of these are checks rather than README prose alone.
     */
    private function checkApplicationKey(): void
    {
        $effective = config('app.key');
        $effective = is_string($effective) ? trim($effective) : '';

        $written = '';
        $envFile = base_path('.env');

        if (is_file($envFile) && preg_match('/^APP_KEY=(.*)$/m', (string) file_get_contents($envFile), $matches) === 1) {
            $written = trim($matches[1], " \t\"'");
        }

        if ($effective !== '') {
            $this->recordPass(
                'Application key',
                'APP_KEY is set in this process, so encryption, sessions and stored provider secrets work',
                'SPEC 15.2',
            );

            return;
        }

        if ($written !== '') {
            $this->recordFail(
                'Application key',
                '.env holds an APP_KEY but this process does not: these containers were created before '
                .'the key was written, and Compose interpolates APP_KEY when a container is created. '
                .'Run `docker compose up -d` — NOT `docker compose restart`, which reuses the existing '
                .'environment. Until then the dashboard answers 500 while documentation serves normally.',
                'SPEC 15.2',
            );

            return;
        }

        $this->recordFail(
            'Application key',
            'no APP_KEY anywhere: run `php artisan docup:install`, then `docker compose up -d` so the '
            .'containers pick it up. 🛑 Back it up before you serve anything — SPEC 15.2: losing it makes '
            .'every stored provider secret unrecoverable.',
            'SPEC 15.2',
        );
    }

    private function checkCompiledAssets(): void
    {
        $manifest = public_path('build/manifest.json');

        if (! is_file($manifest)) {
            $this->recordFail(
                'Compiled dashboard assets',
                'no Vite manifest at public/build/manifest.json: the dashboard will render blank. '
                .'Run `npm ci && npm run build` (or the containerised form in the README), '
                .'then reload. Documentation serving is unaffected, which is why nothing else fails.',
                'SPEC 8.1.9',
            );

            return;
        }

        $decoded = json_decode((string) file_get_contents($manifest), true);

        if (! is_array($decoded) || $decoded === []) {
            $this->recordFail(
                'Compiled dashboard assets',
                'public/build/manifest.json is present but not a usable manifest, which is what a '
                .'half-finished or interrupted asset build leaves behind. Rebuild it.',
                'SPEC 8.1.9',
            );

            return;
        }

        /*
         * 🛑 Assert the entry points the layout actually asks for, not merely
         * that a manifest exists. A manifest from an older build with
         * different entry names satisfies file_exists() and still renders a
         * blank page, and that failure is far harder to diagnose than a
         * missing file because everything looks built.
         */
        foreach (['resources/css/app.css', 'resources/js/app.js'] as $entry) {
            if (! isset($decoded[$entry])) {
                $this->recordFail(
                    'Compiled dashboard assets',
                    "the Vite manifest has no entry for `{$entry}`, which the dashboard layout "
                    .'requests: this manifest was built from different sources. Rebuild it.',
                    'SPEC 8.1.9',
                );

                return;
            }
        }

        $this->recordPass(
            'Compiled dashboard assets',
            'the Vite manifest has both entry points the dashboard layout requests',
            'SPEC 8.1.9',
        );
    }

    private function notePending(): void
    {
        /*
         * 🛑 §8.1.9's DNS wildcard is no longer pending: Phase 36 ships
         * `checkDnsWildcard()` above, which resolves a random label under each
         * wildcard zone — a name only a wildcard record can answer for.
         * Removed from this list rather than left beside the real check, for
         * the reason the two notes below give: a "pending" line next to a
         * working check is how an operator concludes the working one is about
         * something else.
         *
         * §8.1.9's list is now complete. This method is kept because the next
         * phase to defer a check needs somewhere honest to say so, and
         * deleting it would make the next deferral invisible.
         */
        /*
         * 🛑 The §8.12.22 containment probe is no longer pending: Phase 22
         * ships it as `deploy/containment-self-test.sh` and `checkContainment()`
         * above reports its verdict. Removed from this list rather than left
         * beside the real check, because an entry that says "arrives with the
         * authorisation kernel" next to a check from the authorisation kernel is
         * how an operator concludes the real one is something else.
         */
        /*
         * 🛑 §8.16.1's threshold is no longer pending: Phase 29 ships the
         * index and `checkSearch()` above reports the measured section count
         * against it. Removed from this list rather than left beside the real
         * check, for the reason the §8.12.22 note gives one entry up — a
         * "pending" line next to a working check is how an operator concludes
         * the working one is about something else.
         */
    }

    private function render(): void
    {
        $icons = ['pass' => '<fg=green>  ok  </>', 'warn' => '<fg=yellow> warn </>', 'fail' => '<fg=red> FAIL </>', 'pending' => '<fg=gray>  --  </>'];

        $this->newLine();
        $this->line('  <options=bold>DocUp doctor</>');
        $this->newLine();

        foreach ($this->results as $result) {
            $this->line(sprintf(
                '  %s  %-34s %s',
                $icons[$result['status']],
                $result['check'],
                "<fg=gray>{$result['ref']}</>",
            ));

            if ($result['status'] !== 'pass') {
                $this->line('          <fg=gray>'.wordwrap($result['detail'], 96, "\n          ").'</>');
            }
        }

        $this->newLine();

        $counts = array_count_values(array_column($this->results, 'status'));

        $this->line(sprintf(
            '  %d ok, %d warnings, %d failures, %d pending',
            $counts['pass'] ?? 0,
            $counts['warn'] ?? 0,
            $counts['fail'] ?? 0,
            $counts['pending'] ?? 0,
        ));
        $this->newLine();
    }
}
