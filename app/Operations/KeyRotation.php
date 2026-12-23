<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use App\Auth\Providers\Bindings;
use App\Credentials\CredentialKind;
use App\Credentials\EnvelopeCipher;
use App\Credentials\SealedSecret;
use App\Credentials\SealedText;
use App\Readers\Grants\GrantKeys;
use App\Tls\Acme\AcmeAccountKey;
use App\Tls\CertificateStore;
use Illuminate\Support\Facades\DB;

/**
 * Re-wraps every sealed record's data key under the current KEK. §15.2.
 *
 * §15.2 asks for a documented answer to "does `docup:keys:rotate` re-wrap data
 * keys online?" This class is the answer, and it is yes: the installation keeps
 * serving throughout, because a rotation touches 60 bytes per record and never
 * the payload. §9.1.7 is why that is possible — the data key is sealed
 * separately from the data it protects, so the KEK can change without the
 * ciphertext changing.
 *
 * 🛑 **Nothing here can decrypt a payload, and that is load-bearing.**
 * {@see EnvelopeCipher::rewrap()} has no code path to the plaintext, so
 * §9.1.7's "`installation_security_admin` may rotate but never read" is
 * implemented as an absent capability rather than as a rule somebody is
 * trusted to follow. A rotation written the obvious way — open, then seal
 * again — would produce every secret in the installation in plaintext, in one
 * process, in one minute. That is the single most attractive moment in the
 * whole product for an attacker, and it does not exist.
 *
 * The flow an operator follows is in `docs/operator/docs/keys.md`: generate a
 * new `APP_KEY`, move the old one to the FRONT of `APP_PREVIOUS_KEYS`, run this
 * with `--confirm`, and only then retire the old key. 🛑 Retiring it before the
 * rotation reports zero stranded records is what makes a loss permanent.
 */
final readonly class KeyRotation
{
    /** @param  EnvelopeCipher  $cipher  seals each secret at rest, and opens it (§9.1.7) */
    public function __construct(private EnvelopeCipher $cipher) {}

    /** Built from the installation's configured keys. */
    public static function fromConfig(): self
    {
        return new self(EnvelopeCipher::fromConfig());
    }

    /**
     * Walk every family and re-wrap what is not already current.
     *
     * @param  bool  $commit  false reports what would change and writes nothing
     * @return array{
     *     fingerprint: string,
     *     committed: bool,
     *     rows: int,
     *     current: int,
     *     rewrapped: int,
     *     stranded: int,
     *     contended: int,
     *     families: list<array{
     *         family: string, table: string, holds: string, section: string,
     *         rows: int, current: int, rewrapped: int, stranded: int,
     *         contended: int, reentry: string
     *     }>
     * }
     */
    public function run(bool $commit): array
    {
        $families = [];
        $totals = ['rows' => 0, 'current' => 0, 'rewrapped' => 0, 'stranded' => 0, 'contended' => 0];

        foreach (SealedRecord::cases() as $family) {
            $report = $this->family($family, $commit);
            $families[] = $report;

            foreach (array_keys($totals) as $key) {
                $totals[$key] += $report[$key];
            }
        }

        return [
            'fingerprint' => $this->cipher->currentFingerprint(),
            'committed' => $commit,
            ...$totals,
            'families' => $families,
        ];
    }

    /**
     * One family.
     *
     * @return array{
     *     family: string, table: string, holds: string, section: string,
     *     rows: int, current: int, rewrapped: int, stranded: int,
     *     contended: int, reentry: string
     * }
     */
    private function family(SealedRecord $family, bool $commit): array
    {
        $current = $this->cipher->currentFingerprint();
        $counts = ['rows' => 0, 'current' => 0, 'rewrapped' => 0, 'stranded' => 0, 'contended' => 0];

        $columns = array_values(array_unique([
            'id',
            $family->identifierColumn(),
            ...$family->aadColumns(),
            ...$this->envelopeColumns($family),
        ]));

        /*
         * 🛑 A thousand at a time rather than get(), and not a cursor, which
         * the driver reads whole into memory (RM-471): a large installation holds tens of
         * thousands of component variables, and a rotation that needs the whole
         * table in memory is a rotation an operator cannot run during business
         * hours — which defeats the point of it being online.
         */
        foreach (DB::table($family->table())->select($columns)->lazyById(1_000) as $record) {
            /*
             * An array rather than the query builder's stdClass, so every
             * lookup below is a column NAME from the enum rather than a dynamic
             * property. A typo then fails here instead of silently reading null
             * and reporting the record as having no envelope.
             *
             * @var array<string, mixed> $row
             */
            $row = (array) $record;
            $aad = $this->aad($family, $row);

            foreach ($this->held($family, $row) as $column => $sealed) {
                $counts['rows']++;

                /*
                 * A value sealed by the framework's own encrypter, which the
                 * upgrade could not convert because no key opened it. The key
                 * that does is still needed, so it counts as stranded.
                 */
                if ($sealed === null) {
                    $counts['stranded']++;

                    continue;
                }

                if (hash_equals($current, $sealed->kekFingerprint)) {
                    $counts['current']++;

                    continue;
                }

                try {
                    $rewrapped = $this->cipher->rewrap($sealed, $aad);
                } catch (\RuntimeException) {
                    /*
                     * No configured key opens this envelope. §15.2's re-entry
                     * procedure is the only way back, and the row is left
                     * EXACTLY as it was: an operator who finds the old key in
                     * an escrow envelope tomorrow can still recover it, which
                     * a half-written row would have prevented.
                     */
                    $counts['stranded']++;

                    continue;
                }

                if (! $commit) {
                    $counts['rewrapped']++;

                    continue;
                }

                /*
                 * 🛑 The old wrapped key is part of the WHERE clause, not just
                 * the id. A rotation runs while the installation serves, so a
                 * credential can be re-sealed by a user between the read above
                 * and this write — and a blind update would put our wrapped
                 * key, which unwraps the OLD data key, beside their NEW
                 * ciphertext. The record would then open under no key at all,
                 * and the rotation would report it as a success. Losing the
                 * race is counted and reported instead; the next run picks it
                 * up, because by then it is sealed under the current KEK.
                 */
                $affected = DB::table($family->table())
                    ->where('id', $row['id'] ?? null)
                    ->where($column, $row[$column] ?? null)
                    ->update($this->columns($family, $column, $rewrapped));

                if ($affected === 1) {
                    $counts['rewrapped']++;
                } else {
                    $counts['contended']++;
                }
            }
        }

        return [
            'family' => $family->value,
            'table' => $family->table(),
            'holds' => $family->holds(),
            'section' => $family->section(),
            ...$counts,
            'reentry' => $family->reentry(),
        ];
    }

    /**
     * The envelopes one row holds, each under the column a write is guarded by.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, SealedSecret|null> null for a value that is not an envelope
     */
    private function held(SealedRecord $family, array $row): array
    {
        $held = [];

        foreach ($family->packedColumns() as $column) {
            $text = $this->text($row[$column] ?? null);

            if ($text !== '') {
                $held[$column] = SealedText::unpack($text);
            }
        }

        foreach ($family->envelopes() as $envelope) {
            $wrapped = $this->text($row[$envelope['wrapped']] ?? null);
            $ciphertext = $row[$envelope['ciphertext']] ?? null;

            if ($wrapped === '' || ! is_string($ciphertext)) {
                continue;
            }

            $held[$envelope['wrapped']] = new SealedSecret(
                version: (int) $this->text($row[$envelope['version']] ?? EnvelopeCipher::VERSION),
                kekFingerprint: $this->text($row[$envelope['fingerprint']] ?? null),
                wrappedKey: $wrapped,
                ciphertext: $ciphertext,
            );
        }

        return $held;
    }

    /**
     * What a re-wrapped envelope writes back. Never a ciphertext that differs
     * from the one read: {@see EnvelopeCipher::rewrap()} returns it unchanged.
     *
     * @param  string  $guard  the column {@see held()} gave the envelope under
     * @return array<string, int|string>
     */
    private function columns(SealedRecord $family, string $guard, SealedSecret $rewrapped): array
    {
        foreach ($family->envelopes() as $envelope) {
            if ($envelope['wrapped'] === $guard) {
                return [
                    $envelope['version'] => $rewrapped->version,
                    $envelope['fingerprint'] => $rewrapped->kekFingerprint,
                    $envelope['wrapped'] => $rewrapped->wrappedKey,
                ];
            }
        }

        return [$guard => SealedText::pack($rewrapped)];
    }

    /**
     * Every envelope column this family reads.
     *
     * @return list<string>
     */
    private function envelopeColumns(SealedRecord $family): array
    {
        $columns = $family->packedColumns();

        foreach ($family->envelopes() as $envelope) {
            $columns[] = $envelope['version'];
            $columns[] = $envelope['fingerprint'];
            $columns[] = $envelope['wrapped'];
            $columns[] = $envelope['ciphertext'];
        }

        return $columns;
    }

    /**
     * The AAD for one row, built by the family's own derivation.
     *
     * 🛑 Each arm calls the SAME static the sealing path calls, rather than
     * re-spelling the format here. A rotation whose AAD differs by one
     * character from the sealing path's cannot unwrap anything, so it would
     * report every record in the installation as stranded — and an operator
     * reading that would conclude the keys were lost and begin re-entering
     * secrets that were never in danger.
     *
     * @param  array<string, mixed>  $row
     */
    private function aad(SealedRecord $family, array $row): string
    {
        return match ($family) {
            SealedRecord::RepositoryCredentials => EnvelopeCipher::aad(
                $this->text($row['id'] ?? null),
                $this->text($row['organisation_id'] ?? null),
                CredentialKind::from($this->text($row['kind'] ?? null)),
            ),
            SealedRecord::ComponentVariables => EnvelopeCipher::variableAad(
                $this->text($row['id'] ?? null),
                $this->text($row['organisation_id'] ?? null),
                $this->text($row['component_id'] ?? null),
                $this->text($row['name'] ?? null),
            ),
            SealedRecord::WebhookIntegrations => EnvelopeCipher::webhookAad(
                $this->text($row['id'] ?? null),
                $this->text($row['organisation_id'] ?? null),
                $this->text($row['repository_id'] ?? null),
            ),
            SealedRecord::WebhookEndpoints => EnvelopeCipher::outgoingWebhookAad(
                $this->text($row['id'] ?? null),
                $this->text($row['organisation_id'] ?? null),
            ),
            SealedRecord::Certificates => CertificateStore::aad(
                $this->text($row['host'] ?? null),
                $this->text($row['fingerprint'] ?? null),
            ),
            SealedRecord::AcmeAccounts => AcmeAccountKey::aad($this->text($row['id'] ?? null)),
            SealedRecord::GrantSigningKeys => GrantKeys::aad($this->text($row['kid'] ?? null)),
            SealedRecord::AuthProviderBindings => Bindings::aad($this->text($row['id'] ?? null)),
            SealedRecord::TwoStepSignIn => EnvelopeCipher::twoFactorAad(),
            SealedRecord::DirectoryEntries => EnvelopeCipher::directoryEntryAad($this->text($row['id'] ?? null)),
        };
    }

    /** A column value as the AAD derivations want it: a string, or an empty one. */
    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
