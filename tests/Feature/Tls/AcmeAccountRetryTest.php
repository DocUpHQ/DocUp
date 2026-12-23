<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use App\Credentials\EnvelopeCipher;
use App\Models\AcmeAccount;
use App\Support\Uuid;
use App\Tls\Acme\AcmeAccountKey;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * 🛑 RM-614 (§8.10.14): an account whose registration did not finish is
 * registered again when the command is re-run, with the key it already has.
 * The command said to re-run, then refused because the account existed.
 */
final class AcmeAccountRetryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_pending_account_is_registered_again_and_a_registered_one_is_refused(): void
    {
        $label = 'retry-'.bin2hex(random_bytes(3));
        $this->account($label, 'pending');

        // The authority is not reachable from the test, so the second attempt fails too: but it is made.
        /** @var PendingCommand $retry */
        $retry = $this->artisan('docup:tls:account', ['--label' => $label, '--directory' => 'https://acme.invalid/directory']);
        $retry->expectsOutputToContain('again, with the key it already has')->doesntExpectOutputToContain('already exists');
        $retry->run();

        $this->assertSame(1, AcmeAccount::query()->where('label', $label)->count(), 'a second key was made');

        $registered = 'done-'.bin2hex(random_bytes(3));
        $this->account($registered, 'registered');
        /** @var PendingCommand $refused */
        $refused = $this->artisan('docup:tls:account', ['--label' => $registered, '--directory' => 'https://acme.invalid/directory']);
        $refused->expectsOutputToContain('already exists')->assertFailed();

        // Run now, inside the test's transaction: left to its destructor, it ran after the rollback.
        $refused->run();
    }

    private function account(string $label, string $state): void
    {
        $id = Uuid::v7();
        [, $sealed] = (new AcmeAccountKey(app(EnvelopeCipher::class)))->create($id);

        DB::table('acme_accounts')->insert([
            'id' => $id,
            'label' => $label,
            'kind' => 'internal',
            'directory_url' => 'https://acme.invalid/directory',
            'contact' => 'ops@example.test',
            'envelope_version' => $sealed->version,
            'kek_fingerprint' => $sealed->kekFingerprint,
            'wrapped_key' => $sealed->wrappedKey,
            'ciphertext' => $sealed->ciphertext,
            'state' => $state,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
