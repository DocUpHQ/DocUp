<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Audit\Jobs\WriteAuditExport;
use App\Auth\TwoFactor\ConfirmTwoFactor;
use App\Auth\TwoFactor\DisableTwoFactor;
use App\Auth\TwoFactor\EnableTwoFactor;
use App\Auth\TwoFactor\RegenerateRecoveryCodes;
use App\Console\Commands\AnalyticsRetentionCommand;
use App\Console\Commands\AsvsCommand;
use App\Console\Commands\AuditAnchorCommand;
use App\Console\Commands\AuditVerifyCommand;
use App\Console\Commands\AuthListCommand;
use App\Console\Commands\BrandingReferenceCommand;
use App\Console\Commands\BrandingSyncCommand;
use App\Console\Commands\ClassifyCommand;
use App\Console\Commands\ContainmentCommand;
use App\Console\Commands\DeliverWebhooksCommand;
use App\Console\Commands\DevelopmentServicesCommand;
use App\Console\Commands\DoctorCommand;
use App\Console\Commands\ErrorReportingTestCommand;
use App\Console\Commands\GeneratedFilesCommand;
use App\Console\Commands\NotificationDigestCommand;
use App\Console\Commands\PerfAgentClientCommand;
use App\Console\Commands\PolicyShowCommand;
use App\Console\Commands\ProbeTlsCommand;
use App\Console\Commands\PruneWebhookDeliveriesCommand;
use App\Console\Commands\ReaderMaintenanceCommand;
use App\Console\Commands\RenderDocsCommand;
use App\Console\Commands\RetentionReportCommand;
use App\Console\Commands\RolesListCommand;
use App\Console\Commands\RunnerCommand;
use App\Console\Commands\SearchIndexCommand;
use App\Console\Commands\SearchRetentionCommand;
use App\Console\Commands\ShareLinkListCommand;
use App\Http\Controllers\ConfirmEmailChangeController;
use App\Http\Controllers\Readers\AuthCallbackController;
use App\Http\Controllers\Readers\OidcCallbackController;
use App\Listeners\RecordAccountEvent;
use App\Search\Jobs\IndexPublishedProject;
use App\Seo\Jobs\RegenerateGeneratedFiles;
use App\Webhooks\Outgoing\Jobs\DeliverWebhook;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Tests\Fixtures\AuditReach\DefersOnly;
use Tests\Fixtures\AuditReach\DispatchesOnly;
use Tests\Fixtures\AuditReach\Silent;
use Tests\Fixtures\AuditReach\ThroughCycle;
use Tests\Fixtures\AuditReach\ThroughInterface;
use Tests\Fixtures\AuditReach\ThroughLocal;
use Tests\Fixtures\AuditReach\ThroughProperty;
use Tests\Fixtures\AuditReach\ThroughReturnType;
use Tests\Support\AuditReach;
use Tests\TestCase;

/**
 * §8.22.4: each state-changing action emits at least one audit event.
 *
 * Tested feature by feature, gaps turn up one at a time: `VersionController`
 * and `AutomationEngine` once moved version pointers with no audit row, and
 * ArchitectureTest's one-writer test records that case. So the question is
 * put to every entry point at once (RM-194). Each of these must reach
 * `Audit::record()` or be named in {@see self::NO_AUDITED_CHANGE} with the
 * reason it needs no event:
 * - every route that accepts POST, PUT, PATCH or DELETE;
 * - every console command;
 * - every queued job.
 *
 * Putting the question to every entry point found these gaps, all now closed:
 * - Fortify's password and two-factor changes;
 * - the domain lifecycle before mounting;
 * - nine operator commands;
 * - an unused file-upload route.
 *
 * {@see AuditReach} says what "reaches" means. It is a path through the
 * code, not a run of it. That catches an action with no route to the audit
 * log at all, like the version pointers above. It cannot tell whether every
 * branch records, and that stays with each feature's own tests.
 */
final class AuditCoverageTest extends TestCase
{
    /** The verbs that change state; GET and HEAD are safe by HTTP's own definition. */
    private const array STATE_CHANGING = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * The GET routes that change state anyway, because a link in an email or
     * a provider's redirect can only be a GET (RM-760, B47-8): confirming a
     * new email address, and the two sign-in callbacks that open a session.
     * Listed by hand, because nothing in a route says it writes.
     */
    private const array STATE_CHANGING_GETS = [
        ConfirmEmailChangeController::class,
        OidcCallbackController::class,
        AuthCallbackController::class,
    ];

    /**
     * Vendor routes, and the DocUp code that records their audit event.
     *
     * The analysis reads app/ only, so it cannot see inside a Fortify
     * controller. Each entry names the DocUp method the controller reaches,
     * and how it reaches it:
     * - `binds`: Fortify takes a contract or action by injection, and the
     *   container hands it DocUp's class;
     * - `on`: Fortify's code fires an event that DocUp's listener records.
     * {@see self::test_each_vendor_route_still_reaches_the_docup_code_named_for_it()}
     * checks that each link still holds, so this map cannot drift from the
     * code.
     *
     * @var array<string, array{runs: array{class-string, string}, binds?: array{class-string, class-string}, on?: class-string}>
     */
    private const array VENDOR = [
        'Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@store' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => Login::class,
        ],
        'Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController@store' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => Login::class,
        ],
        'Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@destroy' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => Logout::class,
        ],
        'Laravel\Fortify\Http\Controllers\PasswordResetLinkController@store' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => PasswordResetLinkSent::class,
        ],
        'Laravel\Fortify\Http\Controllers\NewPasswordController@store' => [
            'runs' => [ResetUserPassword::class, 'reset'], 'binds' => [ResetsUserPasswords::class, ResetUserPassword::class],
        ],
        'Laravel\Fortify\Http\Controllers\PasswordController@update' => [
            'runs' => [UpdateUserPassword::class, 'update'], 'binds' => [UpdatesUserPasswords::class, UpdateUserPassword::class],
        ],
        'Laravel\Fortify\Http\Controllers\ProfileInformationController@update' => [
            'runs' => [UpdateUserProfileInformation::class, 'update'],
            'binds' => [UpdatesUserProfileInformation::class, UpdateUserProfileInformation::class],
        ],
        'Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController@store' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => TwoFactorAuthenticationEnabled::class,
            'binds' => [EnableTwoFactorAuthentication::class, EnableTwoFactor::class],
        ],
        'Laravel\Fortify\Http\Controllers\ConfirmedTwoFactorAuthenticationController@store' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => TwoFactorAuthenticationConfirmed::class,
            'binds' => [ConfirmTwoFactorAuthentication::class, ConfirmTwoFactor::class],
        ],
        'Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController@destroy' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => TwoFactorAuthenticationDisabled::class,
            'binds' => [DisableTwoFactorAuthentication::class, DisableTwoFactor::class],
        ],
        'Laravel\Fortify\Http\Controllers\RecoveryCodeController@store' => [
            'runs' => [RecordAccountEvent::class, 'handle'], 'on' => RecoveryCodesGenerated::class,
            'binds' => [GenerateNewRecoveryCodes::class, RegenerateRecoveryCodes::class],
        ],
    ];

    /**
     * Entry points that change nothing the audit log covers, each with why.
     *
     * 🛑 Not a place to put a gap. Every entry says what the entry point does
     * instead of changing managed state:
     * - it reads and reports;
     * - it rebuilds data derived from changes that were audited when made;
     * - it enforces a retention period;
     * - it delivers what an audited setting asked for.
     * An entry that starts to reach the audit log fails
     * {@see self::test_no_exemption_outlives_its_reason()} and has to go.
     *
     * @var array<string, string> a route action or a class => the reason
     */
    private const array NO_AUDITED_CHANGE = [
        // Queued work.
        RegenerateGeneratedFiles::class => 'rewrites robots.txt, llms.txt and the sitemaps from what is already true (§8.17); the binding change that queued it is audited itself',
        IndexPublishedProject::class => 'rebuilds a search index from what is published (§8.16.5); the publish that queued it is audited itself',

        // Routes.
        'Illuminate\Broadcasting\BroadcastController@authenticate' => 'signs a private-channel subscription for the signed-in user and writes nothing',
        // §8.24.4: the MCP server is read-only; POST carries a JSON-RPC read.
        'App\Http\Controllers\Mcp\McpController' => 'answers JSON-RPC reads over POST and changes nothing in DocUp (§8.24.4); there is no MCP method that writes',
        'App\Http\Controllers\Readers\SharePasswordController@store' => 'adds the proof of a typed share-link password to the reader\'s own cookie (RM-505); no row changes, and the attempt is rate-limited per link and address as the driver\'s was',
        'Laravel\Fortify\Http\Controllers\ConfirmablePasswordController@store' => 'stamps the session with the time of a step-up (§8.13.5); nothing outside the session changes, and what the step-up unlocks is audited itself',

        // Commands that read and report.
        AsvsCommand::class => 'checks the ASVS matrix against the standard and the suite, and reports (§9.3.1)',
        AuditVerifyCommand::class => 'recomputes the audit chains and their anchors, and reports (§8.22.1)',
        AuthListCommand::class => 'lists authentication bindings (§8.12.2)',
        ClassifyCommand::class => 'checks that every column carries a data classification, and reports (§8.22.7)',
        DoctorCommand::class => 'checks the installation for misconfiguration, and reports (§8.1.9)',
        ErrorReportingTestCommand::class => 'sends one test event to the Sentry project the operator configured, and reports (§15.1); nothing in the installation changes',
        PerfAgentClientCommand::class => "makes one simulated agent's calls for docup:perf:measure, and reports how long each took",
        PolicyShowCommand::class => "shows a project's reader policy and rules (§8.12.9)",
        RetentionReportCommand::class => 'reports the retention table in force (§20.3)',
        RolesListCommand::class => 'lists role assignments (§8.13.1)',
        ShareLinkListCommand::class => "lists a project's share links and reader tokens (§8.12.16)",

        // Commands that rebuild what audited changes imply, or record what they observed.
        BrandingReferenceCommand::class => "writes §8.14.14's reference payload into the repository's files; nothing in the database changes",
        BrandingSyncCommand::class => "copies §8.14.1's token registry from the code into token_definitions; the release is the record of what the registry holds",
        DevelopmentServicesCommand::class => 'looks for two development tools and keeps what it found (§8.1.3); an observation, not a change anyone made',
        ContainmentCommand::class => "runs §8.12.22's containment self-test and keeps its verdict; a check, not a change",
        GeneratedFilesCommand::class => 'rebuilds robots.txt, sitemap.xml and the llms files from what is published (§8.11.6); the publishes were audited',
        ProbeTlsCommand::class => 'records what a TLS handshake observed: expiry, issuer, error (§8.10.17); an observation, not a change anyone made',
        RenderDocsCommand::class => "renders the generated blocks of DocUp's own documentation into the repository; nothing in the database changes",
        SearchIndexCommand::class => 'rebuilds the search index from published versions (§8.16); the publishes were audited',

        // Commands that enforce a retention period or an expiry set when a row was made.
        AnalyticsRetentionCommand::class => 'removes analytics rollups past retention and destroys rotated visitor salts, as §8.17.3, §8.17.4 and §20.3 require',
        PruneWebhookDeliveriesCommand::class => 'removes webhook delivery records past their retention window (§20.3)',
        ReaderMaintenanceCommand::class => 'removes expired reader sessions and handoff codes, and retires grant keys past the retirement authz.grant_key.rotated set',
        SearchRetentionCommand::class => 'removes search document generations no version points at any more (§8.16.11)',

        // Commands and jobs that deliver or execute what an audited change asked for.
        AuditAnchorCommand::class => 'writes the daily signed anchors over the audit chains (§8.22.1); an anchor is itself the record, and an event about anchoring would be a chain entry about the chain',
        DeliverWebhooksCommand::class => 'queues the webhook deliveries that are due; the endpoint changes that decide what is sent are audited (webhook.endpoint.*)',
        DeliverWebhook::class => 'sends one webhook delivery and records the attempt in webhook_deliveries, which is that attempt\'s record',
        NotificationDigestCommand::class => 'sends the digests that are due (§8.18.4); the subscriptions that ask for them are audited (notification.subscription.*)',
        RunnerCommand::class => 'runs the build containers the spool holds (§8.5.13); each build was admitted and audited as build.requested',
        WriteAuditExport::class => 'writes the export that `audit.exported` recorded when it was asked for, before the job was queued (§8.22.1)',
    ];

    /** Parsed once per class; released in {@see self::tearDownAfterClass()}. */
    private static ?AuditReach $reach = null;

    /**
     * Release the analysis's syntax trees, before PresetsTest parses its own in the same process.
     */
    public static function tearDownAfterClass(): void
    {
        self::$reach = null;
        gc_collect_cycles();

        parent::tearDownAfterClass();
    }

    /**
     * Every route that changes state reaches an audit event.
     */
    public function test_every_state_changing_route_reaches_an_audit_event(): void
    {
        $missing = [];

        foreach ($this->stateChangingRoutes() as $action => $uri) {
            if ($action === 'Closure') {
                $missing[] = $uri.' is a closure, which the analysis cannot read; give it a controller';

                continue;
            }

            if (array_key_exists($action, self::NO_AUDITED_CHANGE)) {
                continue;
            }

            [$class, $method] = self::VENDOR[$action]['runs'] ?? self::split($action);

            if (! $this->reach()->reaches($class, $method)) {
                $missing[] = $action.' ('.$uri.')';
            }
        }

        $this->assertSame([], $missing, '§8.22.4: these routes change state and reach no Audit::record(). '
            .'Record the change in the transaction that makes it, or, if the route changes nothing the audit '
            .'log covers, name it in NO_AUDITED_CHANGE with why: '.implode('; ', $missing));
    }

    /**
     * Every console command reaches an audit event, or says why it changes nothing.
     */
    public function test_every_command_reaches_an_audit_event_or_says_why_not(): void
    {
        $this->assertEveryEntryPointAudits(Command::class, 'handle', 'console commands');
    }

    /**
     * Every queued job reaches an audit event, or says why it changes nothing.
     */
    public function test_every_queued_job_reaches_an_audit_event_or_says_why_not(): void
    {
        $this->assertEveryEntryPointAudits(ShouldQueue::class, 'handle', 'queued jobs');
    }

    /**
     * The vendor map's links hold: each binding resolves, and each listener runs once.
     *
     * A listener registered twice writes two audit rows for one change. That
     * happened to every class in app/Listeners until listener discovery was
     * turned off in bootstrap/app.php.
     */
    public function test_each_vendor_route_still_reaches_the_docup_code_named_for_it(): void
    {
        $actions = array_keys($this->stateChangingRoutes());
        $listeners = Event::getRawListeners();

        foreach (self::VENDOR as $action => $link) {
            $this->assertContains($action, $actions, $action.' is in VENDOR but no longer serves a state-changing route; remove its entry');

            if (isset($link['binds'])) {
                [$abstract, $concrete] = $link['binds'];
                $this->assertInstanceOf($concrete, $this->app->make($abstract), $action.' takes '.$abstract
                    .' by injection, and the container no longer gives it '.$concrete.', so the audit event it records is not reached');
            }

            if (isset($link['on'])) {
                $registered = $listeners[$link['on']] ?? [];
                $registered = array_filter(is_array($registered) ? $registered : [], static fn (mixed $listener): bool => $listener === $link['runs'][0]);
                $this->assertCount(1, $registered, $link['runs'][0].' must listen to '.$link['on']
                    .' exactly once: not at all records nothing, and twice records the change twice');
            }
        }
    }

    /**
     * An exemption names an entry point that exists and still records nothing.
     */
    public function test_no_exemption_outlives_its_reason(): void
    {
        $known = array_merge(
            array_keys($this->stateChangingRoutes()),
            self::entryPoints(Command::class),
            self::entryPoints(ShouldQueue::class),
        );
        $stale = [];

        foreach (self::NO_AUDITED_CHANGE as $entry => $reason) {
            if (! in_array($entry, $known, true)) {
                $stale[] = $entry.' no longer exists';

                continue;
            }

            [$class, $method] = str_contains($entry, '@') ? self::split($entry) : [$entry, 'handle'];
            $path = $this->reach()->witness($class, $method);

            if ($path !== []) {
                $stale[] = $entry.' now reaches the audit log ('.implode(' → ', $path).')';
            }
        }

        $this->assertSame([], $stale, 'NO_AUDITED_CHANGE names entry points it no longer needs to; remove them: '.implode('; ', $stale));
    }

    /**
     * The analysis follows each kind of call it claims to, and none it must not.
     *
     * Without this, an analysis that answered "yes" to everything would pass
     * every test above.
     */
    public function test_the_analysis_follows_each_kind_of_call_and_no_deferred_one(): void
    {
        $fixtures = new AuditReach(base_path('tests/Fixtures/AuditReach'), 'Tests\\Fixtures\\AuditReach\\');

        foreach ([ThroughProperty::class, ThroughInterface::class, ThroughReturnType::class, ThroughLocal::class, ThroughCycle::class] as $reaches) {
            $this->assertTrue($fixtures->reaches($reaches, 'run'), $reaches.' records through a call the analysis claims to follow, and it did not');
        }

        foreach ([Silent::class, DefersOnly::class, DispatchesOnly::class] as $doesNot) {
            $this->assertFalse($fixtures->reaches($doesNot, 'run'), $doesNot.' records nothing in its own transaction, and the analysis said it did');
        }

        $this->assertSame(
            [ThroughProperty::class.'::run', 'Tests\Fixtures\AuditReach\RecordsDirectly::record', "Audit::record('fixture.recorded')"],
            $fixtures->witness(ThroughProperty::class, 'run'),
        );
    }

    /**
     * Each entry point of a kind reaches an audit event or is exempt with a reason.
     *
     * @param  class-string  $kind
     */
    private function assertEveryEntryPointAudits(string $kind, string $method, string $label): void
    {
        $missing = [];

        foreach (self::entryPoints($kind) as $class) {
            if (! array_key_exists($class, self::NO_AUDITED_CHANGE) && ! $this->reach()->reaches($class, $method)) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, '§8.22.4: these '.$label.' reach no Audit::record(). Record what they change, '
            .'or, if they change nothing the audit log covers, name them in NO_AUDITED_CHANGE with why: '.implode('; ', $missing));
    }

    /**
     * Every route that accepts a state-changing verb, by its action.
     *
     * @return array<string, string> action => the first URI that runs it
     */
    private function stateChangingRoutes(): array
    {
        $routes = [];

        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $changing = array_intersect($route->methods(), self::STATE_CHANGING) !== []
                || in_array(self::split(ltrim($route->getActionName(), '\\'))[0], self::STATE_CHANGING_GETS, true);

            if ($changing) {
                $routes[ltrim($route->getActionName(), '\\')] ??= implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
            }
        }

        return $routes;
    }

    /**
     * Every concrete class under app/ that is a `$kind`.
     *
     * @param  class-string  $kind
     * @return list<class-string>
     */
    private static function entryPoints(string $kind): array
    {
        $root = (string) realpath(app_path());
        $found = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = 'App\\'.str_replace(DIRECTORY_SEPARATOR, '\\', substr((string) $file->getRealPath(), strlen($root) + 1, -4));

            if (class_exists($class) && is_subclass_of($class, $kind) && ! (new \ReflectionClass($class))->isAbstract()) {
                $found[] = $class;
            }
        }

        sort($found);

        return $found;
    }

    /**
     * A route action, split into its class and method; an invokable controller runs `__invoke`.
     *
     * @return array{string, string}
     */
    private static function split(string $action): array
    {
        $parts = explode('@', $action, 2);

        return [$parts[0], $parts[1] ?? '__invoke'];
    }

    private function reach(): AuditReach
    {
        return self::$reach ??= new AuditReach;
    }
}
