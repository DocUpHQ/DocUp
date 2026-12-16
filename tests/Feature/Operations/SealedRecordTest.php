<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Credentials\EnvelopeEncrypter;
use App\Operations\SealedRecord;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Fortify;
use Tests\TestCase;

/**
 * §9.1.7's sealed families, and the proof that the list is complete.
 *
 * 🛑 This is the test that makes `docup:keys:rotate` trustworthy. A rotation
 * that misses a family does not fail — it succeeds, reports success, and the
 * operator retires the old `APP_KEY` believing every record has moved. The
 * family it missed is then unrecoverable, and nobody finds out until that
 * family is next READ: at certificate renewal, or at the next reader sign-in.
 *
 * So the completeness of {@see SealedRecord} is asserted against the source
 * tree rather than against a list somebody maintains by hand.
 */
final class SealedRecordTest extends TestCase
{
    /**
     * Every AAD derivation in `app/`, and the family it belongs to.
     *
     * 🛑 Adding a sealed record type means adding its derivation here AND a
     * {@see SealedRecord} case. A derivation that appears in `app/` and not
     * here fails the first test below with the reason; this map is deliberately
     * the thing you have to edit, because editing it is what makes you think
     * about rotation.
     *
     * A value of `null` means "an AAD derivation that is not a sealed record
     * family". There is one: `KeyRotation::aad()`, which is the dispatcher that
     * CALLS the others. It is recorded here rather than excluded from the scan,
     * because the exclusion would have to be spelled as a class name, and the
     * next class whose name matched would be skipped silently.
     *
     * @var array<string, SealedRecord|null>
     */
    private const array DERIVATIONS = [
        'App\Credentials\EnvelopeCipher::aad' => SealedRecord::RepositoryCredentials,
        'App\Credentials\EnvelopeCipher::variableAad' => SealedRecord::ComponentVariables,
        'App\Credentials\EnvelopeCipher::webhookAad' => SealedRecord::WebhookIntegrations,
        'App\Credentials\EnvelopeCipher::outgoingWebhookAad' => SealedRecord::WebhookEndpoints,
        'App\Credentials\EnvelopeCipher::twoFactorAad' => SealedRecord::TwoStepSignIn,
        'App\Credentials\EnvelopeCipher::directoryEntryAad' => SealedRecord::DirectoryEntries,
        'App\Models\RepositoryCredential::aad' => SealedRecord::RepositoryCredentials,
        'App\Tls\CertificateStore::aad' => SealedRecord::Certificates,
        'App\Tls\Acme\AcmeAccountKey::aad' => SealedRecord::AcmeAccounts,
        'App\Readers\Grants\GrantKeys::aad' => SealedRecord::GrantSigningKeys,
        'App\Auth\Providers\Bindings::aad' => SealedRecord::AuthProviderBindings,
        'App\Operations\KeyRotation::aad' => null,
    ];

    /**
     * 🛑 No AAD derivation exists that this test does not know about.
     */
    public function test_every_aad_derivation_is_accounted_for(): void
    {
        $found = $this->derivations();

        $this->assertNotEmpty($found, 'the scan found no AAD derivations at all, which means the scan is broken');

        foreach ($found as $identifier) {
            $this->assertArrayHasKey(
                $identifier,
                self::DERIVATIONS,
                $identifier.' seals records under an AAD this test has never seen. Add it to '
                .'SealedRecordTest::DERIVATIONS and, unless it is not a record family, add a '
                .'SealedRecord case and a KeyRotation::aad() arm — otherwise docup:keys:rotate '
                .'will skip it silently and the records become unrecoverable at the next rotation (§15.2)'
            );
        }
    }

    /**
     * 🛑 Every family has at least one derivation, so no case is a dead entry.
     *
     * The other direction. A case with no derivation behind it means the
     * rotation walks a table that nothing seals, which is harmless — but it
     * also means the mapping has drifted, and the next person to read the
     * rotation report cannot tell which of the numbers means anything.
     */
    public function test_every_family_has_a_derivation(): void
    {
        $mapped = array_filter(array_values(self::DERIVATIONS));

        foreach (SealedRecord::cases() as $family) {
            $this->assertContains(
                $family,
                $mapped,
                $family->value.' has no AAD derivation behind it'
            );
        }
    }

    /** Every family names a real table. */
    public function test_every_family_names_a_table_that_exists(): void
    {
        foreach (SealedRecord::cases() as $family) {
            $this->assertTrue(
                Schema::hasTable($family->table()),
                $family->value.' names a table that does not exist'
            );
        }
    }

    /**
     * 🛑 Every column the rotation reads exists, on every family.
     *
     * A typo here would not be caught by a rotation against an empty table —
     * which is what CI and most installations have for most families. It
     * surfaces on the one installation that actually holds those records.
     */
    public function test_every_column_the_rotation_reads_exists(): void
    {
        foreach (SealedRecord::cases() as $family) {
            $columns = [
                'id',
                $family->identifierColumn(),
                ...$family->aadColumns(),
                ...$family->packedColumns(),
            ];

            foreach ($family->envelopes() as $envelope) {
                $columns[] = $envelope['version'];
                $columns[] = $envelope['fingerprint'];
                $columns[] = $envelope['wrapped'];
                $columns[] = $envelope['ciphertext'];
            }

            foreach (array_unique($columns) as $column) {
                $this->assertTrue(
                    Schema::hasColumn($family->table(), $column),
                    $family->table().' has no column '.$column
                );
            }
        }
    }

    /**
     * 🛑 The rollover window's second envelope is rotated too.
     *
     * §8.19.4 keeps a previous outgoing-webhook secret alive so a receiver that
     * has not redeployed still verifies. Rotating only the current envelope
     * leaves that one under the retired KEK, and it breaks during exactly the
     * window the overlap exists to protect.
     */
    public function test_the_outgoing_webhook_rollover_envelope_is_rotated(): void
    {
        $this->assertCount(2, SealedRecord::WebhookEndpoints->envelopes());

        foreach (SealedRecord::cases() as $family) {
            if ($family === SealedRecord::WebhookEndpoints) {
                continue;
            }

            $this->assertCount($family->packedColumns() === [] ? 1 : 0, $family->envelopes(), $family->value.' grew a second envelope');
        }
    }

    /**
     * 🛑 §15.2's re-entry procedure exists for every family, and says replace.
     *
     * The sentence an operator reads during an incident. "Recover" is the word
     * that wastes the day: the plaintext is gone, and the only way back is a
     * new secret from whoever issued the old one.
     */
    public function test_every_family_documents_how_to_re_enter_it(): void
    {
        foreach (SealedRecord::cases() as $family) {
            $reentry = $family->reentry();

            $this->assertGreaterThan(
                60,
                strlen($reentry),
                $family->value.' has no usable re-entry instruction'
            );

            $this->assertMatchesRegularExpression(
                '/re-?(enter|issue|add|gister)|rotate|new |upload|register/i',
                $reentry,
                $family->value.' does not say what to replace the secret with'
            );
        }
    }

    /**
     * 🛑 RM-291: every column Fortify seals is one the rotation re-wraps.
     *
     * Fortify's own source is read, so an upgrade that seals a third column
     * fails here rather than at the sign-in after the next rotation.
     */
    public function test_every_column_fortify_seals_is_rotated(): void
    {
        $sealed = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('vendor/laravel/fortify/src'))) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                preg_match_all("/'(\w+)' => Fortify::currentEncrypter\(\)->encrypt\(/", (string) file_get_contents($file->getPathname()), $columns);
                $sealed = [...$sealed, ...$columns[1]];
            }
        }

        $sealed = array_values(array_unique($sealed));
        sort($sealed);
        $rotated = SealedRecord::TwoStepSignIn->packedColumns();
        sort($rotated);

        $this->assertSame($rotated, $sealed);
        $this->assertInstanceOf(EnvelopeEncrypter::class, Fortify::currentEncrypter());
    }

    /**
     * 🛑 RM-291: nothing in `app/` seals a stored value with the framework's
     * own encrypter, which no rotation can re-wrap.
     */
    public function test_nothing_else_seals_with_the_frameworks_encrypter(): void
    {
        $allowed = ['Credentials'.DIRECTORY_SEPARATOR.'EnvelopeEncrypter.php'];
        $checked = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $checked++;
            $path = substr($file->getPathname(), strlen(app_path()) + 1);
            $source = implode('', array_map(
                static fn (array|string $token): string => is_string($token) ? $token : (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]),
                token_get_all((string) file_get_contents($file->getPathname())),
            ));

            if (! in_array($path, $allowed, true)) {
                $this->assertDoesNotMatchRegularExpression(
                    "/\bCrypt::|(?<![>:\w])(?<!function )(?:en|de)crypt\(|'encrypted(?::\w+)?'/",
                    $source,
                    $path.' seals with the framework\'s encrypter; use EnvelopeEncrypter and add a SealedRecord case (§9.1.7)',
                );
            }
        }

        $this->assertGreaterThan(500, $checked);
    }

    /** Each family describes what it holds, and no two describe the same thing. */
    public function test_every_family_describes_distinct_contents(): void
    {
        $holds = array_map(static fn (SealedRecord $f): string => $f->holds(), SealedRecord::cases());

        $this->assertSame($holds, array_unique($holds), 'two families claim to hold the same thing');
    }

    /**
     * Every `aad`-shaped static or method declared under `app/`.
     *
     * @return list<string>
     */
    private function derivations(): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));

        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());

            if (! is_string($source)) {
                continue;
            }

            if (preg_match('/^namespace\s+(\S+);/m', $source, $namespace) !== 1) {
                continue;
            }

            if (preg_match('/^(?:final\s+)?(?:readonly\s+)?(?:abstract\s+)?(?:class|enum|trait|interface)\s+(\w+)/m', $source, $class) !== 1) {
                continue;
            }

            preg_match_all('/function\s+(aad|\w+Aad)\s*\(/', $source, $methods);

            foreach ($methods[1] as $method) {
                $found[] = $namespace[1].'\\'.$class[1].'::'.$method;
            }
        }

        sort($found);

        return $found;
    }
}
