<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Console\Commands\ErrorReportingTestCommand;
use App\Console\Doctor\Checks\ErrorReportingCheck;
use App\Console\Doctor\DoctorReport;
use App\Credentials\SecretRedactor;
use App\Egress\SentryTransport;
use App\Logging\SentryEvents;
use App\Support\Uuid;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\PendingCommand;
use Monolog\Level;
use Monolog\LogRecord;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request as SentryRequest;
use Sentry\HttpClient\Response;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Stacktrace;
use Sentry\State\HubInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\LoopbackHttpServer;
use Tests\Support\SentryProbeJob;
use Tests\TestCase;

/**
 * Error reporting to Sentry, end to end (SPEC 15.1, RM-375).
 *
 * 🛑 The listener is a real HTTP server on loopback, not a fake client:
 * the claim under test is what leaves the installation, and only the bytes
 * that arrive on a socket show that. Every case reads the envelope the
 * server received.
 *
 * What it proves:
 * - an error in a web request, a queued job and a console command (which is
 *   how the scheduler runs one) each arrives as an event;
 * - 🛑 none of the secrets a request can carry arrives with it: a share token
 *   in the query, a code in the path, a password in the body, a bearer
 *   token, a cookie, an email address, a forwarded IP, a GitHub token in an
 *   exception message;
 * - 🛑 with no DSN, nothing is sent at all;
 * - the transport follows no redirect, and `doctor` says where events go.
 */
final class SentryReportingTest extends TestCase
{
    use DatabaseTransactions;

    private ?LoopbackHttpServer $server = null;

    /** Where the listener appends each request it receives. */
    private string $received = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->received = (string) tempnam(sys_get_temp_dir(), 'docup-sentry');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        @unlink($this->received);

        // Leave no DSN behind for the next test's hub.
        config(['sentry.dsn' => null]);
        $this->rebuildHub();

        parent::tearDown();
    }

    // ---------------------------------------------------------------- arrives

    /** 🛑 A request's error arrives, and none of the request's secrets do. */
    public function test_a_request_error_arrives_without_the_request_secrets(): void
    {
        $this->reportToListener();

        /*
         * 🛑 Every secret is made here, at run time. Sentry sends a few lines
         * of source around each stack frame, and this test's frames are in
         * this file, so a secret written out as a literal would "leave" in
         * the source line that sends it and fail for the wrong reason.
         */
        $secrets = [
            'code' => 'invite'.bin2hex(random_bytes(6)),
            'share' => 'share'.bin2hex(random_bytes(6)),
            'password' => 'pw'.bin2hex(random_bytes(6)),
            'bearer' => 'bearer'.bin2hex(random_bytes(6)),
            'cookie' => 'cookie'.bin2hex(random_bytes(6)),
            'email' => 'person'.bin2hex(random_bytes(3)).'@example.com',
            'ip' => '203.0.113.'.random_int(10, 250),
            'github' => 'ghp_'.bin2hex(random_bytes(18)),
            'agent' => 'device'.bin2hex(random_bytes(4)),
        ];

        Route::post('/_sentry-probe/{code}', static function () use ($secrets): never {
            throw new \RuntimeException('could not invite '.$secrets['email'].' with '.$secrets['github']);
        });

        $this->withHeaders([
            'Authorization' => 'Bearer '.$secrets['bearer'],
            'X-Forwarded-For' => $secrets['ip'],
            'User-Agent' => 'Probe/1.0 ('.$secrets['agent'].')',
        ])->withUnencryptedCookie('docup_session', $secrets['cookie'])
            ->post('/_sentry-probe/'.$secrets['code'].'?share='.$secrets['share'], ['password' => $secrets['password']])
            ->assertStatus(500);

        $sent = $this->sent();

        $this->assertStringContainsString('RuntimeException', $sent);
        $this->assertStringContainsString('_sentry-probe/{code}', $sent, 'the route template names where it broke');
        $this->assertStringContainsString('could not invite '.SentryEvents::EMAIL, $sent);

        foreach ($secrets as $what => $secret) {
            $this->assertStringNotContainsString($secret, $sent, 'the '.$what.' left the installation');
        }
    }

    /** A queued job that fails on the worker arrives. */
    public function test_a_failing_queued_job_arrives(): void
    {
        $this->reportToListener();
        config(['queue.default' => 'database']);

        dispatch(new SentryProbeJob)->onQueue('sentry-probe');

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'sentry-probe', '--once' => true, '--tries' => 1]);

        $this->assertStringContainsString('queued job failed on purpose', $this->sent());
    }

    /**
     * A console command that fails arrives. The scheduler runs each task as
     * `php artisan <command>`, through the console kernel this drives.
     */
    public function test_a_failing_console_command_arrives(): void
    {
        $this->reportToListener();

        Artisan::command('sentry-probe:fail', function (): never {
            throw new \RuntimeException('console command failed on purpose');
        });

        app(Kernel::class)->handle(new ArgvInput(['artisan', 'sentry-probe:fail']), new BufferedOutput);

        $this->assertStringContainsString('console command failed on purpose', $this->sent());
    }

    /** 🛑 §8.22.12: with no DSN, an error sends nothing anywhere. */
    public function test_nothing_is_sent_without_a_dsn(): void
    {
        /*
         * A spy in the transport's place, where every send goes whatever the
         * address: with no DSN the old listener had no address anybody could
         * send to, so it could not hear a client built anyway (RM-769,
         * B58-6). The control sets a DSN and the spy is called.
         */
        $spy = new class implements HttpClientInterface
        {
            public int $calls = 0;

            public function sendRequest(SentryRequest $request, Options $options): Response
            {
                $this->calls++;

                return new Response(200, [], '');
            }
        };

        $this->app->extend(ClientBuilder::class, static fn (ClientBuilder $builder): ClientBuilder => $builder->setHttpClient($spy));

        Route::get('/_sentry-probe-quiet', static function (): never {
            throw new \RuntimeException('nobody should hear this');
        });

        config(['sentry.dsn' => null]);
        $this->rebuildHub();
        $this->get('/_sentry-probe-quiet')->assertStatus(500);
        SentrySdk::getCurrentHub()->getClient()?->flush();

        $this->assertSame(0, $spy->calls, '🛑 §8.22.12: an error was sent with no DSN configured');

        config(['sentry.dsn' => 'http://publickey@127.0.0.1:9/42']);
        $this->rebuildHub();
        $this->get('/_sentry-probe-quiet')->assertStatus(500);
        SentrySdk::getCurrentHub()->getClient()?->flush();

        $this->assertGreaterThan(0, $spy->calls, 'the control: with a DSN the spy is what sends');
    }

    // ------------------------------------------------------- what is cleaned

    /** 🛑 A stack frame's arguments are removed: for `login()` one is a password. */
    public function test_function_arguments_never_leave(): void
    {
        $frame = new Frame('login', 'app/Auth/Login.php', 10, null, null, ['password' => 'hunter2']);
        $exception = new ExceptionDataBag(new \RuntimeException('x'), new Stacktrace([$frame]));
        $event = Event::createEvent();
        $event->setExceptions([$exception]);

        SentryEvents::scrub($event);

        $this->assertSame([], $frame->getVars());
    }

    /**
     * 🛑 RM-667 (§15.1): a database error leaves with its SQLSTATE and none
     * of its values, to Sentry and to the log. Its message listed every bound
     * value, and MySQL's own text quotes them, so a failed write sent names,
     * password hashes and session ids out.
     */
    public function test_a_database_errors_values_never_leave(): void
    {
        $marker = 'leak-'.bin2hex(random_bytes(6)).'@example.test';
        DB::table('users')->insert(['id' => Uuid::v7(), 'name' => 'A', 'email' => $marker, 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        try {
            DB::table('users')->insert(['id' => Uuid::v7(), 'name' => 'B', 'email' => $marker, 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('the duplicate was not refused');
        } catch (QueryException $failure) {
            $this->assertStringContainsString('values (?, ?, ?', $failure->getMessage(), 'the connection does not mask its bindings');

            $event = Event::createEvent();
            $event->setExceptions([new ExceptionDataBag($failure)]);
            SentryEvents::scrub($event);
            $this->assertStringNotContainsString($marker, (string) json_encode(array_map(static fn (ExceptionDataBag $bag): string => $bag->getValue(), $event->getExceptions())), '🛑 Sentry was sent a value');

            $record = (new SecretRedactor)(new LogRecord(new \DateTimeImmutable, 'app', Level::Error, $failure->getMessage(), ['exception' => $failure]));
            $this->assertStringNotContainsString($marker, $record->message.json_encode($record->context), '🛑 the log was given a value');
            $this->assertStringContainsString('SQLSTATE[23000]', $record->message);
        }
    }

    /** A breadcrumb's message and data are redacted like everything else. */
    public function test_breadcrumbs_are_redacted(): void
    {
        $breadcrumb = SentryEvents::scrubBreadcrumb(new Breadcrumb(
            Breadcrumb::LEVEL_INFO,
            Breadcrumb::TYPE_DEFAULT,
            'probe',
            'mail to bob@example.org',
            ['detail' => 'pushed with '.($token = 'ghp_'.bin2hex(random_bytes(18)))],
        ));

        $this->assertSame('mail to '.SentryEvents::EMAIL, $breadcrumb->getMessage());
        $this->assertStringNotContainsString($token, (string) json_encode($breadcrumb->getMetadata()));
    }

    /** With no route matched there is no template, so no URL is sent. */
    public function test_an_unmatched_path_is_not_sent(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['method' => 'GET', 'url' => 'https://docs.example/invitations/SECRET?x=1', 'query_string' => 'x=1']);

        SentryEvents::scrub($event);

        $this->assertSame(['method' => 'GET'], $event->getRequest());
    }

    /** The test command sends through the same path a real error takes. */
    public function test_the_test_command_sends_through_the_real_path(): void
    {
        $this->reportToListener();

        $pending = $this->artisan('docup:error-reporting:test');
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->assertSuccessful()->run();

        $this->assertStringContainsString(ErrorReportingTestCommand::MESSAGE, $this->sent());
    }

    /** With no DSN the test command sends nothing and fails, saying why. */
    public function test_the_test_command_refuses_without_a_dsn(): void
    {
        $this->server = $this->listener()->start();
        config(['sentry.dsn' => null]);
        $this->rebuildHub();

        $pending = $this->artisan('docup:error-reporting:test', ['--json' => true]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsOutputToContain('"sent": false')->assertFailed()->run();

        $this->assertSame('', (string) file_get_contents($this->received));
    }

    // ------------------------------------------------------------- transport

    /** No redirect is followed: a redirect is a destination nobody set. */
    public function test_the_transport_follows_no_redirect(): void
    {
        $this->server = $this->listener(redirect: true)->start();
        config(['sentry.dsn' => $this->dsn()]);
        $this->rebuildHub();

        SentrySdk::getCurrentHub()->captureException(new \RuntimeException('redirected'));

        $this->assertSame(1, substr_count((string) file_get_contents($this->received), "--request--\n"));
    }

    /** The DSNs the transport will send to, and the ones it will not. */
    public function test_only_an_http_or_https_dsn_has_an_origin(): void
    {
        $this->assertSame('https://o1.ingest.sentry.io', SentryTransport::originOf('https://key@o1.ingest.sentry.io/42'));
        $this->assertSame('http://sentry.internal:9000', SentryTransport::originOf('http://key@sentry.internal:9000/7'));
        $this->assertNull(SentryTransport::originOf('not a dsn'));
        $this->assertNull(SentryTransport::originOf('ftp://key@sentry.example/1'));
        $this->assertNull(SentryTransport::originOf('https://sentry.example/1'), 'a DSN needs its key');
    }

    // ---------------------------------------------------------------- doctor

    /** `doctor`: off passes, a bad DSN fails, silence warns, an answer passes. */
    public function test_doctor_says_whether_errors_reach_sentry(): void
    {
        $this->assertSame(['pass', 'off'], $this->doctor(null));
        $this->assertSame(['fail', 'DOCUP_SENTRY_DSN'], $this->doctor('not a dsn'));

        $gone = (new LoopbackHttpServer('<?php'))->start();
        $gone->stop();
        $this->assertSame(['warn', 'nothing answers'], $this->doctor('http://key@127.0.0.1:'.$gone->port().'/1'));

        $this->server = $this->listener()->start();
        $this->assertSame(['pass', 'on: unhandled errors are sent to http://127.0.0.1:'.$this->server->port()], $this->doctor($this->dsn()));
    }

    // ---------------------------------------------------------------- helpers

    /** Start the listener and point a freshly built hub at it. */
    private function reportToListener(): void
    {
        $this->server = $this->listener()->start();
        config(['sentry.dsn' => $this->dsn()]);
        $this->rebuildHub();
    }

    /**
     * The hub is a singleton built from configuration when first asked for,
     * so a DSN set after the application booted needs a new one.
     */
    private function rebuildHub(): void
    {
        $this->app->forgetInstance(HubInterface::class);
        SentrySdk::setCurrentHub($this->app->make(HubInterface::class));
    }

    private function dsn(): string
    {
        return 'http://publickey@127.0.0.1:'.$this->server?->port().'/42';
    }

    /** A listener that records each request's path and body, or answers every one with a redirect. */
    private function listener(bool $redirect = false): LoopbackHttpServer
    {
        $received = var_export($this->received, true);
        $answer = $redirect
            ? "header('Location: /elsewhere', true, 302);"
            : "header('Content-Type: application/json'); echo '{\"id\":\"0\"}';";

        return new LoopbackHttpServer(<<<PHP
            <?php
            file_put_contents({$received}, "--request--\\n".\$_SERVER['REQUEST_URI']."\\n".file_get_contents('php://input')."\\n", FILE_APPEND);
            {$answer}
            PHP);
    }

    /**
     * Everything the listener received, after at least one request arrived,
     * with JSON's escaped slashes read back as slashes so a search for a
     * path or a secret is a search for what a reader of the event would see.
     */
    private function sent(): string
    {
        $sent = str_replace('\\/', '/', (string) file_get_contents($this->received));

        $this->assertStringContainsString('/api/42/envelope/', $sent, 'no event reached the listener');

        return $sent;
    }

    /**
     * The doctor row for a DSN: its status, and the start of its detail.
     *
     * @return array{0: string, 1: string}
     */
    private function doctor(?string $dsn): array
    {
        config(['sentry.dsn' => $dsn]);
        $report = new DoctorReport;
        (new ErrorReportingCheck)->run($report);
        $row = $report->results()[0];

        foreach (['off', 'DOCUP_SENTRY_DSN', 'nothing answers', 'on: unhandled errors are sent to '.($this->server === null ? '' : 'http://127.0.0.1:'.$this->server->port())] as $phrase) {
            if (str_contains($row['detail'], $phrase)) {
                return [$row['status'], $phrase];
            }
        }

        return [$row['status'], $row['detail']];
    }
}
