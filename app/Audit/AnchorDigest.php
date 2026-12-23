<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit;

use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.22.1's anchors, stored where the database is not.
 *
 * Phase 35's exit criterion is precise: "The audit anchor verifies against an
 * **independently stored** digest." The word doing the work is *independently*,
 * and the reason is the attacker the anchors were designed for.
 *
 * ## The gap an in-database anchor leaves
 *
 * `AuditAnchorCommand` already explains why a hash chain alone is not enough:
 * an attacker with database write access and `k_audit` can rewrite history and
 * recompute every hash from the edit forward, and the result verifies
 * perfectly. The anchor closes that by fixing a day's head hash under a
 * signature.
 *
 * 🛑 But an anchor stored in `audit_anchors` is stored in the database. The
 * same attacker edits the events, recomputes the chain, recomputes the anchor
 * signature with the key they already hold, and `audit:verify` reports a clean
 * chain with consistent anchors. Every assertion in `AuditChainTest` still
 * passes. The append-only triggers refuse `UPDATE` and `DELETE` from the
 * application's user — which is the defence against an application bug, and no
 * defence at all against someone holding database credentials and the key,
 * because they can drop a trigger.
 *
 * So the anchor has to leave the database. Not as an export somebody runs, but
 * written at anchor time, every time, with no step an operator can forget.
 *
 * ## What this is, and what it is honestly not
 *
 * One append-only NDJSON file, one line per anchor, each line carrying its own
 * `prev` hash so the FILE is chained too — a truncation, a reorder or a
 * deleted line is detectable without consulting the database. `audit:verify`
 * compares the two stores and reports a disagreement in either direction.
 *
 * 🛑 Its value is exactly the independence of the storage, which is an
 * operational property rather than a cryptographic one. A digest file on the
 * same disk, writable by the same account that holds the database password, is
 * better than nothing — an attacker must now find and edit two things, and the
 * file is append-only chained so editing it is not a one-line `UPDATE` — and it
 * is not the same as off-box. {@see DIGEST_HEADER} says so in the file itself,
 * `doctor` says so to the operator, and §8.22.1's external sink remains the
 * stronger answer. Overstating this would be worse than not having it: an
 * operator who believes their anchors are tamper-proof will not ship them
 * anywhere.
 *
 * The file is never read to decide whether the chain is valid — only to decide
 * whether the two stores AGREE. That ordering matters: a digest that could
 * authorise a chain would be a second place to forge one.
 */
final class AnchorDigest
{
    /**
     * The first line of a new digest file.
     *
     * 🛑 A header rather than a bare NDJSON stream, because the person who
     * finds this file during an incident will not have the documentation open.
     * It states what the file is, what it is for, and — in as many words — what
     * it does not prove.
     */
    public const string DIGEST_HEADER = '{"docup_anchor_digest":1,"note":"Append-only. One line per daily '
        .'audit anchor (SPEC 8.22.1). Each line carries the previous line\'s hash, so a removed or reordered '
        .'line is detectable without the database. Verify with: docup:audit:verify. This file is only as '
        .'independent as its storage: if the account that can write the database can also write this file, '
        .'it is one obstacle rather than two. Copy it off-box."}';

    /**
     * Append one anchor to the digest.
     *
     * @param  string  $chainKey  raw 16 bytes
     * @param  string  $headHash  raw 32 bytes
     * @param  bool  $backfilled  written after the day it anchors, by {@see self::catchUp()}
     * @return bool whether a line was written; false when no digest is configured
     *
     * @throws \RuntimeException when a digest is configured and cannot be written
     */
    public function append(
        string $chainKey,
        string $anchoredOn,
        string $headHash,
        int $headSequence,
        int $eventCount,
        string $signature,
        bool $backfilled = false,
    ): bool {
        $path = $this->path();

        if ($path === null) {
            return false;
        }

        $this->ensureFile($path);

        $line = [
            'chain' => bin2hex($chainKey),
            'on' => $anchoredOn,
            'head' => bin2hex($headHash),
            'sequence' => $headSequence,
            'events' => $eventCount,
            'signature' => bin2hex($signature),
            'written_at' => now()->toIso8601String(),
            'prev' => $this->tailHash($path),
        ];

        // Said in the line, so verify can say it too: a late line is evidence
        // of a gap in the digest, not of the day it names.
        if ($backfilled) {
            $line['backfilled'] = true;
        }

        $encoded = json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        /*
         * 🛑 `FILE_APPEND | LOCK_EX`, and the `prev` hash read under the same
         * lock would be better still. Two anchor runs at once are not a thing
         * the scheduler produces — `withoutOverlapping()` and `onOneServer()`
         * guard the command — and the file chain makes a race detectable rather
         * than silent, which is the property that matters here.
         */
        if (file_put_contents($path, $encoded.PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Could not append to the anchor digest at '.$path);
        }

        return true;
    }

    /**
     * Every anchor the digest holds, keyed `chain:date`.
     *
     * @return array<string, array{head: string, sequence: int, events: int, signature: string, prev: string|null, line: int, backfilled: bool}>
     *
     * @throws \RuntimeException when a line cannot be read as an anchor
     */
    public function entries(): array
    {
        $path = $this->path();

        if ($path === null || ! is_file($path)) {
            return [];
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Could not read the anchor digest at '.$path);
        }

        $entries = [];
        $number = 0;

        try {
            while (($raw = fgets($handle)) !== false) {
                $number++;
                $raw = trim($raw);

                if ($raw === '') {
                    continue;
                }

                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

                // The header line, which carries no anchor.
                if (array_key_exists('docup_anchor_digest', $decoded)) {
                    continue;
                }

                $chain = $decoded['chain'] ?? null;
                $on = $decoded['on'] ?? null;

                if (! is_string($chain) || ! is_string($on)) {
                    throw new \RuntimeException(
                        'Line '.$number.' of the anchor digest is not an anchor. The file is append-only; '
                            .'a malformed line is a finding, not a thing to skip.',
                    );
                }

                $entries[$chain.':'.$on] = [
                    'head' => is_string($decoded['head'] ?? null) ? $decoded['head'] : '',
                    'sequence' => is_numeric($decoded['sequence'] ?? null) ? (int) $decoded['sequence'] : 0,
                    'events' => is_numeric($decoded['events'] ?? null) ? (int) $decoded['events'] : 0,
                    'signature' => is_string($decoded['signature'] ?? null) ? $decoded['signature'] : '',
                    'prev' => is_string($decoded['prev'] ?? null) ? $decoded['prev'] : null,
                    'line' => $number,
                    'backfilled' => ($decoded['backfilled'] ?? false) === true,
                ];
            }
        } finally {
            fclose($handle);
        }

        return $entries;
    }

    /**
     * 🛑 Verify the digest file's own chain.
     *
     * Each line names the hash of the one before it, so a deleted or reordered
     * line is detectable from the file alone. Without this the digest would be
     * a list an attacker could prune: removing the line for the day they edited
     * leaves a file that agrees with the database everywhere it still speaks.
     *
     * @return list<string> the broken lines, empty when the file is intact
     */
    public function brokenLines(): array
    {
        $path = $this->path();

        if ($path === null || ! is_file($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new \RuntimeException('Could not read the anchor digest at '.$path);
        }

        $broken = [];
        $previous = null;
        $seen = [];

        foreach ($lines as $index => $line) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            if (array_key_exists('docup_anchor_digest', $decoded)) {
                $previous = hash('sha256', $line);

                continue;
            }

            /*
             * 🛑 One anchor per chain and day (RM-739). entries() keeps the
             * last line for a key, so one correctly chained line appended for
             * a day already anchored replaced that day's head and signature,
             * and audit:verify then agreed with whatever the database held.
             * The same day again with another head, sequence or signature is
             * a broken line.
             */
            $key = (is_string($decoded['chain'] ?? null) ? $decoded['chain'] : '').':'.(is_string($decoded['on'] ?? null) ? $decoded['on'] : '');
            $claim = [$decoded['head'] ?? null, $decoded['sequence'] ?? null, $decoded['signature'] ?? null];

            if (array_key_exists($key, $seen) && $seen[$key][1] !== $claim) {
                $broken[] = sprintf('line %d anchors %s again, differently from line %d', $index + 1, $key, $seen[$key][0]);
            }

            $seen[$key] ??= [$index + 1, $claim];

            $claimed = $decoded['prev'] ?? null;
            $claimed = is_string($claimed) ? $claimed : null;

            if ($claimed !== $previous) {
                $broken[] = sprintf(
                    'line %d names a previous hash of %s; the line before it hashes to %s',
                    $index + 1,
                    $claimed ?? 'null',
                    $previous ?? 'null',
                );
            }

            $previous = hash('sha256', $line);
        }

        return $broken;
    }

    /**
     * The anchors the database holds, keyed the same way.
     *
     * @return array<string, array{head: string, sequence: int, events: int, signature: string}>
     */
    public function stored(): array
    {
        /** @var list<object{chain_key: string, anchored_on: string, head_hash: string, head_sequence: int|string, event_count: int|string, signature: string}> $rows */
        $rows = DB::select(
            'SELECT `chain_key`, `anchored_on`, `head_hash`, `head_sequence`, `event_count`, `signature`
               FROM `audit_anchors`
              ORDER BY `anchored_on` ASC',
        );

        $stored = [];

        foreach ($rows as $row) {
            $stored[bin2hex($row->chain_key).':'.$row->anchored_on] = [
                'head' => bin2hex($row->head_hash),
                'sequence' => (int) $row->head_sequence,
                'events' => (int) $row->event_count,
                'signature' => bin2hex($row->signature),
            ];
        }

        return $stored;
    }

    /**
     * Write every stored anchor the digest lacks, oldest first.
     *
     * 🛑 RM-518, RM-519. The anchor row is committed before its line is
     * written, so one failed write, or a digest set up after months of
     * anchoring, left anchors the file never caught up with: every later run
     * saw "already anchored", and `docup:audit:verify` failed on each of them
     * until retention retired it, 400 days on, hiding any real finding behind
     * the noise.
     *
     * An anchor not in `$fresh` is written as backfilled, and verify reports
     * those as written late. That is all a late line can honestly claim: it
     * records the database as it stood when the line was written. Every line
     * already in the file is still compared as before, and that comparison is
     * the one an attacker cannot satisfy.
     *
     * @param  list<string>  $fresh  references (`chain:on`) anchored by this run
     * @return array{written: list<string>, backfilled: int} what was written
     *
     * @throws \RuntimeException when the digest cannot be read or written
     */
    public function catchUp(array $fresh): array
    {
        $written = [];
        $backfilled = 0;

        if (! $this->isConfigured()) {
            return ['written' => $written, 'backfilled' => $backfilled];
        }

        $entries = $this->entries();

        foreach ($this->stored() as $reference => $anchor) {
            if (array_key_exists($reference, $entries)) {
                continue;
            }

            [$chain, $on] = explode(':', $reference, 2);
            $late = ! in_array($reference, $fresh, true);

            $this->append(
                (string) hex2bin($chain),
                $on,
                (string) hex2bin($anchor['head']),
                $anchor['sequence'],
                $anchor['events'],
                (string) hex2bin($anchor['signature']),
                $late,
            );

            $written[] = $reference;
            $backfilled += $late ? 1 : 0;
        }

        return ['written' => $written, 'backfilled' => $backfilled];
    }

    /** Whether a digest is configured at all. */
    public function isConfigured(): bool
    {
        return $this->path() !== null;
    }

    /** Where the digest lives, or null when the operator has not set one. */
    public function path(): ?string
    {
        $path = config('docup.audit.anchor_digest');

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * The hash of the file's last line, which the next line names.
     *
     * Reading the tail rather than keeping state, so a digest written by a
     * previous process — or by a previous version of this software — chains
     * correctly without a migration.
     */
    private function tailHash(string $path): ?string
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false || $lines === []) {
            return null;
        }

        return hash('sha256', (string) end($lines));
    }

    /**
     * Create the digest with its header, if it is not there yet.
     *
     * @throws \RuntimeException when the path cannot be created
     */
    private function ensureFile(string $path): void
    {
        if (is_file($path)) {
            return;
        }

        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0o750, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Could not create the anchor digest directory '.$directory);
        }

        if (file_put_contents($path, self::DIGEST_HEADER.PHP_EOL, LOCK_EX) === false) {
            throw new \RuntimeException('Could not create the anchor digest at '.$path);
        }

        /*
         * 🛑 0640, so the digest is not world-readable. An anchor reveals
         * nothing about an event's contents, but it does reveal the shape of an
         * installation's activity — how many events a day, on which chains —
         * and that is not something to publish by default.
         */
        @chmod($path, 0o640);
    }
}
