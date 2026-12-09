<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 Is the database link encrypted? (§9.3, ASVS 5.0.0 V12.3.1.)
 *
 * Phase 36's exit criterion names "a non-TLS database link" as one of the
 * seven conditions `docup:doctor` must catch, and Phase 36's build log
 * recorded all seven as present by name. **This one was not there.** The
 * check that looked like it — "Database version" — reads `SELECT VERSION()`,
 * which is a different fact about the same connection. Phase 37's ASVS matrix
 * found it while mapping V12.3.1, which is what a matrix is for: it asks the
 * question from the outside, in somebody else's words, and that is how a
 * criterion that was ticked off against the wrong evidence comes apart.
 *
 * The check reads the session's own `Ssl_cipher`, and the second test here is
 * the one that matters: a configuration naming a CA bundle says what was
 * **asked for**, and only the cipher says what **happened**. A path that does
 * not resolve, a server built without TLS, and a client that quietly ignored
 * `require_secure_transport` all look correct in a configuration file.
 */
final class DatabaseTransportTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The link this suite runs over is unencrypted, and the check says so
     * rather than passing in silence.
     *
     * 🛑 A warning, not a failure, and the detail has to say why: §11's
     * profile is one host where every hop is a Docker bridge, so a failure on
     * the shipped default would be a red doctor on a correct installation —
     * the output operators learn to scroll past. It must also say which
     * configuration turns it into a must-fix, or the warning is just noise.
     */
    public function test_an_unencrypted_link_is_reported(): void
    {
        $cipher = $this->sessionCipher();

        if ($cipher !== '') {
            $this->markTestSkipped('this suite is running over an encrypted link: '.$cipher);
        }

        $check = $this->check('Database transport');

        $this->assertSame('warn', $check['status']);
        $this->assertStringContainsString('NOT encrypted', $check['detail']);
        $this->assertStringContainsString('MYSQL_ATTR_SSL_CA', $check['detail']);
        $this->assertStringContainsString('require_secure_transport', $check['detail']);

        // The sentence that makes the warning actionable rather than ambient.
        $this->assertStringContainsString('anywhere else', $check['detail']);
    }

    /**
     * 🛑 Setting the CA path does not make the check pass.
     *
     * This is the whole point of reading the cipher. The configuration below
     * is exactly what an operator who believed they had turned TLS on would
     * have, and the link is still unencrypted — so a check that read the
     * configuration would now report a pass, and the installation would be
     * wrong and told it was right.
     */
    public function test_the_check_reads_the_session_cipher_rather_than_the_configuration(): void
    {
        if ($this->sessionCipher() !== '') {
            $this->markTestSkipped('this suite is running over an encrypted link');
        }

        $connection = (string) config('database.default');

        config()->set(
            'database.connections.'.$connection.'.options',
            [\PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/ca-certificates.crt'],
        );

        $check = $this->check('Database transport');

        $this->assertSame(
            'warn',
            $check['status'],
            'the check believed the configuration instead of the connection',
        );
    }

    /** The check is reported at all, and against the requirement it serves. */
    public function test_the_check_cites_the_requirement(): void
    {
        $this->assertSame('SPEC 9.3', $this->check('Database transport')['ref']);
    }

    private function sessionCipher(): string
    {
        /** @var object{Value?: string}|null $row */
        $row = DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");

        return trim((string) ($row->Value ?? ''));
    }

    /**
     * One row of `docup:doctor --json`.
     *
     * @return array{status: string, detail: string, ref: string}
     */
    private function check(string $name): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{check?: string, status?: string, detail?: string, ref?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if (($result['check'] ?? null) === $name) {
                return [
                    'status' => (string) ($result['status'] ?? ''),
                    'detail' => (string) ($result['detail'] ?? ''),
                    'ref' => (string) ($result['ref'] ?? ''),
                ];
            }
        }

        $this->fail('docup:doctor no longer reports on '.$name);
    }
}
