<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Credentials\SecretRedactor;
use App\Credentials\SecretRegistry;
use App\Http\Middleware\AssignRequestId;
use App\Logging\RedactSecrets;
use App\Logging\RequestId;
use App\Logging\StructuredLogs;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Phase 36's two `logging` cases from the permanent abuse corpus (§9.4).
 *
 * Both are about a log line being the weapon rather than the record: one
 * smuggles a credential out through a stack trace, the other smuggles a forged
 * record in through a header. Driven from `corpus.json` so the case text and
 * the assertion cannot drift apart.
 */
final class LoggingCorpusTest extends TestCase
{
    private const string TOKEN = 'ghp_c0rpusTOKENvalue0123456789abcdefAB';

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        SecretRegistry::flush();

        $this->path = storage_path('logs/corpus-logging-'.bin2hex(random_bytes(4)).'.log');

        config()->set('logging.channels.corpus', [
            'driver' => 'single',
            'path' => $this->path,
            'level' => 'debug',
            'replace_placeholders' => true,

            // The order `config/logging.php` declares, because one of the two
            // cases below is about that order.
            'tap' => [RedactSecrets::class, StructuredLogs::class],
        ]);
    }

    protected function tearDown(): void
    {
        SecretRegistry::flush();

        if (is_file($this->path)) {
            unlink($this->path);
        }

        parent::tearDown();
    }

    /**
     * 🛑 `logging-001` (§8.5.21): a credential cannot leave through a trace.
     */
    public function test_corpus_logging_001_a_trace_carries_no_arguments(): void
    {
        $case = $this->case('logging-001');

        $this->assertStringContainsString('8.5.21', $case['defends']);

        SecretRegistry::remember(self::TOKEN);

        try {
            self::vaultCall(self::TOKEN);
        } catch (\RuntimeException $caught) {
            Log::channel('corpus')->error('provider refused', ['exception' => $caught]);
        }

        $written = (string) file_get_contents($this->path);

        $this->assertNotSame('', $written, 'nothing was logged, so nothing is proven');

        // "the record keeps the exception class, file, line and trace"
        $this->assertStringContainsString('RuntimeException', $written);
        $this->assertStringContainsString('vaultCall', $written);
        $this->assertStringContainsString('LoggingCorpusTest.php', $written);

        // "the token appears nowhere in the line"
        $this->assertStringNotContainsString(self::TOKEN, $written);
        $this->assertStringContainsString(SecretRedactor::MARKER, $written);
    }

    /**
     * 🛑 `logging-002` (§15.1): a header cannot forge a record.
     */
    public function test_corpus_logging_002_an_inbound_header_cannot_forge_a_record(): void
    {
        $case = $this->case('logging-002');

        $this->assertStringContainsString('15.1', $case['defends']);

        $forged = "abc\n".json_encode(['level' => 'EMERGENCY', 'message' => 'disk full']);

        $id = app(RequestId::class);
        $ours = $id->value();

        $id->recordUpstream($forged);
        Log::channel('corpus')->info('a thing happened');

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->path))));

        // "produces no second log record"
        $this->assertCount(1, $lines, '§15.1: the header forged a record');

        // "refused outright and no `upstream_request_id` field is written"
        $this->assertNull($id->upstream());
        $this->assertStringNotContainsString('upstream_request_id', $lines[0]);
        $this->assertStringNotContainsString('EMERGENCY', $lines[0]);

        // "never adopted as the installation's own identifier"
        $this->assertSame($ours, $id->value());

        // ...and the same value, arriving the way it really would.
        $response = $this->withHeaders([AssignRequestId::HEADER => $forged])->get('/login');

        $returned = (string) $response->headers->get(AssignRequestId::HEADER);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $returned);
        $this->assertStringNotContainsString('EMERGENCY', $returned);
    }

    /** The frame whose argument must never reach a log. {@see SecretRedactor::frames()} */
    private static function vaultCall(string $token): never
    {
        throw new \RuntimeException('401 from the provider for '.$token);
    }

    /**
     * One case, from the file on disk.
     *
     * @return array{id: string, category: string, defends: string, input: string, expect: string, note: string}
     */
    private function case(string $id): array
    {
        /** @var array{cases: list<array<string, string>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/AbuseCorpus/corpus.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ($corpus['cases'] as $case) {
            if (($case['id'] ?? null) === $id) {
                /** @var array{id: string, category: string, defends: string, input: string, expect: string, note: string} $case */
                return $case;
            }
        }

        $this->fail('the corpus is append-only (§9.4) and case '.$id.' is missing');
    }
}
