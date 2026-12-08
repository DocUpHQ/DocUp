<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Credentials\SecretRedactor;
use App\Logging\CorrelationProcessor;
use App\Logging\RedactSecrets;
use App\Logging\RequestId;
use App\Logging\StructuredLogs;
use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Tests\TestCase;

/**
 * §15.1: "structured JSON logs with a request identifier".
 *
 * Driven against a real Monolog channel writing to a real file rather than
 * through `Log::spy()`, because the two things under test are a **formatter**
 * and **processor order** — and a spy replaces exactly the machinery that
 * decides both.
 */
final class StructuredLogsTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/docup-log-'.bin2hex(random_bytes(6)).'.log';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    /**
     * A channel with both taps, in the order `config/logging.php` declares
     * them. Built here rather than resolved so the test states the ordering it
     * depends on instead of inheriting it.
     */
    private function channel(): Logger
    {
        $monolog = new MonologLogger('probe', [new StreamHandler($this->path, Level::Debug)]);
        $logger = new Logger($monolog);

        (new RedactSecrets)($logger);
        (new StructuredLogs)($logger);

        return $logger;
    }

    /** @return list<array<string, mixed>> */
    private function records(): array
    {
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->path))));

        return array_map(
            /** @return array<string, mixed> */
            static function (string $line): array {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($line, true, 16, JSON_THROW_ON_ERROR);

                return $decoded;
            },
            $lines,
        );
    }

    public function test_each_record_is_one_line_of_json_carrying_the_request_identifier(): void
    {
        $this->channel()->warning('a thing happened', ['version' => 'latest']);
        $this->channel()->error('and another');

        $records = $this->records();

        $this->assertCount(2, $records, 'one JSON object per line is what makes the stream parseable');
        $this->assertSame('a thing happened', $records[0]['message'] ?? null);
        $this->assertSame('WARNING', $records[0]['level_name'] ?? null);

        /** @var array<string, mixed> $extra */
        $extra = $records[0]['extra'] ?? [];

        $this->assertSame(app(RequestId::class)->value(), $extra['request_id'] ?? null);
    }

    /**
     * 🛑 Processor order: the redactor runs LAST.
     *
     * Monolog pushes processors onto the front of its list, so the list runs
     * in order and the LAST entry is the FIRST tap applied. `RedactSecrets` is
     * declared first in `config/logging.php`, is therefore pushed first, and
     * must therefore end up at the END of this list — where it sees everything
     * every other processor added. Asserted on the object rather than inferred
     * from output, because the wrong order produces output that looks right
     * until the day a field carries a credential.
     */
    public function test_the_redactor_is_the_last_processor_to_run(): void
    {
        $monolog = $this->channel()->getLogger();

        $this->assertInstanceOf(MonologLogger::class, $monolog);

        $processors = array_values($monolog->getProcessors());

        $this->assertInstanceOf(CorrelationProcessor::class, $processors[0] ?? null);
        $this->assertInstanceOf(SecretRedactor::class, $processors[count($processors) - 1] ?? null);
    }

    /** ...and the consequence: a credential in the record is still gone. */
    public function test_a_credential_is_still_redacted_in_a_structured_record(): void
    {
        $this->channel()->info('pushing', ['token' => 'ghp_'.str_repeat('A', 36)]);

        $records = $this->records();

        /** @var array<string, mixed> $context */
        $context = $records[0]['context'] ?? [];

        $this->assertSame(SecretRedactor::MARKER, $context['token'] ?? null);
        $this->assertStringNotContainsString('ghp_', (string) file_get_contents($this->path));
    }

    /**
     * An exception keeps its trace.
     *
     * Laravel's default `LineFormatter` prints one, so without
     * `includeStacktraces` the move to structured logs would have made every
     * exception less debuggable than the text log it replaced — a regression
     * nobody notices until the first incident.
     */
    public function test_an_exception_keeps_its_stack_trace(): void
    {
        $this->channel()->error('it broke', ['exception' => new \RuntimeException('the cause')]);

        $body = (string) file_get_contents($this->path);

        $this->assertStringContainsString('the cause', $body);
        $this->assertStringContainsString('StructuredLogsTest', $body, 'the trace was dropped');
    }

    /**
     * 🛑 `DOCUP_LOG_FORMAT=text` changes the FORMATTER and nothing else.
     *
     * The knob exists for the first fifteen minutes, when somebody is reading
     * `laravel.log` by hand. It must not be able to turn §15.1's identifier
     * off — a format preference that silently disables a requirement is how a
     * requirement stops being one.
     */
    public function test_the_text_format_keeps_the_identifier(): void
    {
        config(['docup.logging.format' => 'text']);

        $logger = $this->channel();
        $logger->notice('a thing happened');

        $handler = ($logger->getLogger() instanceof MonologLogger)
            ? ($logger->getLogger()->getHandlers()[0] ?? null)
            : null;

        $this->assertInstanceOf(StreamHandler::class, $handler);
        $this->assertInstanceOf(LineFormatter::class, $handler->getFormatter());

        $body = (string) file_get_contents($this->path);

        $this->assertStringNotContainsString('{"message"', $body);
        $this->assertStringContainsString(app(RequestId::class)->value(), $body, '§15.1 is not a format preference');
    }

    /** ...and any other value means JSON, so a typo leaves the installation compliant. */
    public function test_an_unrecognised_format_still_produces_json(): void
    {
        config(['docup.logging.format' => 'jsno']);

        $logger = $this->channel();
        $logger->notice('a thing happened');

        $handler = ($logger->getLogger() instanceof MonologLogger)
            ? ($logger->getLogger()->getHandlers()[0] ?? null)
            : null;

        $this->assertInstanceOf(StreamHandler::class, $handler);
        $this->assertInstanceOf(JsonFormatter::class, $handler->getFormatter());
        $this->assertTrue(StructuredLogs::wantsJson());
    }

    /**
     * A channel whose logger cannot carry a processor fails loudly at boot.
     *
     * Quietly skipping would leave one channel unstructured and unredacted,
     * which is the hole the architecture tests exist to close.
     */
    public function test_a_non_monolog_channel_is_refused(): void
    {
        $logger = new Logger(new class implements LoggerInterface
        {
            use LoggerTrait;

            /** @param  array<array-key, mixed>  $context */
            public function log($level, \Stringable|string $message, array $context = []): void {}
        });

        $this->expectException(\LogicException::class);

        (new StructuredLogs)($logger);
    }
}
