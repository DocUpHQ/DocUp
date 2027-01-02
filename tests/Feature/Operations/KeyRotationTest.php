<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Credentials\EnvelopeCipher;
use App\Credentials\SealedSecret;
use App\Operations\KeyRotation;
use App\Operations\SealedRecord;
use App\Readers\Grants\GrantKeys;
use App\Support\Uuid;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `docup:keys:rotate` re-wraps online, and never reads. §15.2, §9.1.7.
 *
 * Exercised against `grant_signing_keys`, which is a real sealed family
 * (§8.12.11) and the only one with no foreign keys — so a test can hold one
 * without constructing an organisation, a project and a repository first. The
 * rotation code is shared across every family and the per-family mapping
 * is asserted structurally by {@see SealedRecordTest}.
 */
final class KeyRotationTest extends TestCase
{
    use DatabaseTransactions;

    private const string SECRET = '-----BEGIN PRIVATE KEY-----not-really-----END PRIVATE KEY-----';

    /**
     * §15.2: data keys are re-wrapped ONLINE, and the payload still opens.
     *
     * The whole claim in one test. Seal under key A, make B current with A
     * behind it, rotate, and the secret is still readable — under B, with no
     * downtime and nothing re-entered.
     */
    public function test_a_record_sealed_under_the_previous_key_is_rewrapped_and_still_opens(): void
    {
        $a = random_bytes(32);
        $b = random_bytes(32);

        $rotated = new EnvelopeCipher($b, [$a]);
        $strandedAlready = $this->strandedBefore($rotated);

        $kid = $this->seal(new EnvelopeCipher($a));
        $before = $this->row($kid);

        $report = (new KeyRotation($rotated))->run(commit: true);

        $after = $this->row($kid);

        $this->assertSame(1, $this->familyOf($report, SealedRecord::GrantSigningKeys)['rewrapped']);
        $this->assertSame($strandedAlready, $report['stranded'], 'this record was stranded');
        $this->assertNotSame($before['wrapped_key'], $after['wrapped_key'], 'the data key was not re-wrapped');
        $this->assertSame($rotated->currentFingerprint(), $after['kek_fingerprint']);

        $opened = $rotated->open($this->sealed($after), GrantKeys::aad($kid));

        $this->assertSame(self::SECRET, $opened['private_key']->reveal());
    }

    /**
     * 🛑 The ciphertext is byte-identical afterwards.
     *
     * The observable half of §9.1.7's "rotate but never read": if the payload
     * had been decrypted and re-encrypted, the ciphertext would differ (a new
     * nonce alone guarantees it). Identical bytes mean the plaintext never
     * existed in the rotating process.
     */
    public function test_the_payload_is_not_touched(): void
    {
        $a = random_bytes(32);
        $kid = $this->seal(new EnvelopeCipher($a));
        $before = $this->row($kid);

        (new KeyRotation(new EnvelopeCipher(random_bytes(32), [$a])))->run(commit: true);

        $this->assertSame($before['ciphertext'], $this->row($kid)['ciphertext']);
        $this->assertSame($before['envelope_version'], $this->row($kid)['envelope_version']);
    }

    /**
     * 🛑 `KeyRotation` has no path to a plaintext, and the absence is asserted.
     *
     * §9.1.7 says `installation_security_admin` may rotate but never read. The
     * rotation is the one place in the product where every secret could be
     * produced in one pass, so "we chose not to" is not good enough: the
     * capability has to be absent, and a future edit that adds it has to fail
     * a test rather than pass a review nobody does.
     */
    public function test_the_rotation_cannot_decrypt_anything(): void
    {
        $source = file_get_contents(app_path('Operations/KeyRotation.php'));

        $this->assertIsString($source);
        $this->assertStringNotContainsString('->open(', $source, 'KeyRotation can now decrypt payloads (§9.1.7)');
        $this->assertStringNotContainsString('->seal(', $source, 'KeyRotation re-seals payloads instead of re-wrapping keys (§9.1.7)');
        $this->assertStringNotContainsString('reveal()', $source);
    }

    /** A record already under the current KEK is counted and left alone. */
    public function test_a_record_already_current_is_left_alone(): void
    {
        $key = random_bytes(32);
        $cipher = new EnvelopeCipher($key);
        $kid = $this->seal($cipher);
        $before = $this->row($kid);

        $report = (new KeyRotation($cipher))->run(commit: true);
        $family = $this->familyOf($report, SealedRecord::GrantSigningKeys);

        $this->assertSame(1, $family['current']);
        $this->assertSame(0, $family['rewrapped']);
        $this->assertSame($before['wrapped_key'], $this->row($kid)['wrapped_key']);
    }

    /**
     * 🛑 A record no configured key opens is STRANDED and left exactly as it was.
     *
     * The incident §15.2 exists for. An operator who replaced `APP_KEY` without
     * putting the old one in `APP_PREVIOUS_KEYS` still has the old key
     * somewhere — in a password manager, in a shell history, in yesterday's
     * deployment. A rotation that half-wrote the row would destroy that chance.
     */
    public function test_a_record_no_key_opens_is_stranded_and_untouched(): void
    {
        $rotation = new EnvelopeCipher(random_bytes(32), [random_bytes(32)]);
        $strandedAlready = $this->strandedBefore($rotation);
        $familyAlready = $this->familyOf((new KeyRotation($rotation))->run(commit: false), SealedRecord::GrantSigningKeys)['stranded'];

        $kid = $this->seal(new EnvelopeCipher(random_bytes(32)));
        $before = $this->row($kid);

        $report = (new KeyRotation($rotation))->run(commit: true);

        $this->assertSame($familyAlready + 1, $this->familyOf($report, SealedRecord::GrantSigningKeys)['stranded']);
        $this->assertSame($strandedAlready + 1, $report['stranded']);

        $after = $this->row($kid);

        $this->assertSame($before['wrapped_key'], $after['wrapped_key']);
        $this->assertSame($before['kek_fingerprint'], $after['kek_fingerprint']);
        $this->assertSame($before['ciphertext'], $after['ciphertext']);
    }

    /** A dry run reports what would change and writes nothing. */
    public function test_a_dry_run_writes_nothing(): void
    {
        $a = random_bytes(32);
        $kid = $this->seal(new EnvelopeCipher($a));
        $before = $this->row($kid);

        $report = (new KeyRotation(new EnvelopeCipher(random_bytes(32), [$a])))->run(commit: false);

        $this->assertFalse($report['committed']);
        $this->assertSame(1, $this->familyOf($report, SealedRecord::GrantSigningKeys)['rewrapped']);
        $this->assertSame($before['wrapped_key'], $this->row($kid)['wrapped_key']);
    }

    /**
     * 🛑 The write matches on the OLD wrapped key, not only on the id.
     *
     * A rotation runs while the installation serves. If a user re-seals a
     * credential between the read and the write, a blind update puts a wrapped
     * key that unwraps the OLD data key beside the NEW ciphertext — and the
     * record then opens under no key at all, while the rotation reports it as
     * a success. The extra predicate is the whole defence, so it is asserted
     * on the emitted SQL rather than inferred from behaviour.
     */
    public function test_the_write_is_guarded_by_the_old_wrapped_key(): void
    {
        $a = random_bytes(32);
        $kid = $this->seal(new EnvelopeCipher($a));
        $before = $this->row($kid);

        $updates = [];

        DB::listen(static function (QueryExecuted $query) use (&$updates): void {
            if (str_starts_with($query->sql, 'update `grant_signing_keys`')) {
                $updates[] = $query;
            }
        });

        (new KeyRotation(new EnvelopeCipher(random_bytes(32), [$a])))->run(commit: true);

        $this->assertCount(1, $updates);
        $this->assertStringContainsString('`wrapped_key` = ?', $updates[0]->sql);
        $this->assertContains($before['wrapped_key'], $updates[0]->bindings, 'the old wrapped key is not in the WHERE clause');
    }

    /**
     * 🛑 The command exits non-zero while anything is stranded.
     *
     * A zero exit is what an operator's runbook and any wrapping script read
     * before retiring the old key. Reporting partial success as success is how
     * the one key that could still have opened those records gets destroyed.
     */
    public function test_the_command_fails_while_anything_is_stranded(): void
    {
        $this->seal(new EnvelopeCipher(random_bytes(32)));

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        config(['app.previous_keys' => []]);

        $this->assertSame(1, Artisan::call('docup:keys:rotate', ['--confirm' => true]));
        $this->assertStringContainsString('opened by no configured key', Artisan::output());
    }

    /** Every family appears in the report, even the empty ones. */
    public function test_every_family_is_reported(): void
    {
        $report = (new KeyRotation(new EnvelopeCipher(random_bytes(32))))->run(commit: false);

        $this->assertCount(count(SealedRecord::cases()), $report['families']);

        foreach (SealedRecord::cases() as $family) {
            $this->assertSame($family->value, $this->familyOf($report, $family)['family']);
        }
    }

    /** Seal one grant signing key and return its kid. */
    private function seal(EnvelopeCipher $cipher): string
    {
        $kid = 'rot-'.bin2hex(random_bytes(6));
        $sealed = $cipher->seal(['private_key' => self::SECRET], GrantKeys::aad($kid));

        DB::table('grant_signing_keys')->insert([
            'id' => Uuid::v7(),
            'kid' => $kid,
            'state' => 'retired',
            'public_key' => random_bytes(32),
            'envelope_version' => $sealed->version,
            'kek_fingerprint' => $sealed->kekFingerprint,
            'wrapped_key' => $sealed->wrappedKey,
            'ciphertext' => $sealed->ciphertext,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $kid;
    }

    /** @return array<string, mixed> */
    private function row(string $kid): array
    {
        $row = DB::table('grant_signing_keys')->where('kid', $kid)->first();

        $this->assertIsObject($row);

        return (array) $row;
    }

    /** @param  array<string, mixed>  $row */
    private function sealed(array $row): SealedSecret
    {
        return new SealedSecret(
            version: (int) $row['envelope_version'],
            kekFingerprint: (string) $row['kek_fingerprint'],
            wrappedKey: (string) $row['wrapped_key'],
            ciphertext: (string) $row['ciphertext'],
        );
    }

    /**
     * 🛑 RM-823: what the rotation already strands before this test seals
     * anything, from a dry run. A test database may hold sealed rows another
     * run committed, which no key here opens; counted absolutely, they made
     * this file fail after any test that left one behind.
     */
    private function strandedBefore(EnvelopeCipher $cipher): int
    {
        return (new KeyRotation($cipher))->run(commit: false)['stranded'];
    }

    /**
     * @param  array{families: list<array<string, mixed>>}  $report
     * @return array<string, mixed>
     */
    private function familyOf(array $report, SealedRecord $family): array
    {
        foreach ($report['families'] as $reported) {
            if (($reported['family'] ?? null) === $family->value) {
                return $reported;
            }
        }

        $this->fail($family->value.' is missing from the report');
    }
}
