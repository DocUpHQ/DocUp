<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\AnchorDigest;
use App\Audit\Audit;
use App\Audit\AuditRetention;
use App\Audit\CanonicalJson;
use App\Support\StreamedRows;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `docup:audit:verify` — walk the hash chains and prove nothing changed
 * (§8.22.1).
 *
 * 🛑 Phase 02's exit criterion: after a manual row edit in the database this
 * MUST fail **and name the offending row**. "Verification failed" on a log with
 * four million rows is not a usable answer — the operator's next question is
 * always "which one", and if the tool cannot say, the answer is a weekend of
 * bisecting by hand.
 *
 * The hash is recomputed from each row's **columns** via
 * {@see Audit::canonicalEvent()}, not from a stored blob, so an edit to any
 * column is detected rather than only an edit to the hashed bytes.
 *
 * Four independent failures are checked, because they have different causes:
 *
 * - **hash mismatch** — the row's own contents were altered.
 * - **broken link** — `prev_hash` does not match the previous event's `hash`,
 *   so a row was inserted, removed or reordered.
 * - **sequence gap** — a row was deleted outright. The hashes of the survivors
 *   can all be individually valid, so only continuity catches this.
 * - **anchor mismatch** — the daily signature does not match the head it
 *   claims. This is the one that catches a thorough attacker: someone with
 *   write access and the audit key could rewrite history and recompute every
 *   hash, but without `k_audit` they cannot forge the anchor.
 */
final class AuditVerifyCommand extends Command
{
    protected $signature = 'docup:audit:verify
        {--organisation= : Verify one chain only, by organisation UUID}
        {--json : Machine-readable output}';

    protected $description = 'Verify the audit hash chains and daily anchors';

    /** @var list<array{chain: string, event: string|null, sequence: int|null, kind: string, detail: string}> */
    private array $failures = [];

    private int $eventsChecked = 0;

    private int $anchorsChecked = 0;

    /** Anchors compared against the independent digest. */
    private int $digestChecked = 0;

    /** Digest lines written after the day they anchor (RM-519); see AnchorDigest::catchUp(). */
    private int $digestBackfilled = 0;

    /**
     * Each chain's retention checkpoints, keyed by raw chain key.
     *
     * 🛑 Read before the walk and trusted only because the walk then checks
     * them. A checkpoint row is an ordinary chained event, so one forged
     * without `k_audit` fails its own hash check, and the run fails on that
     * whatever it excused. See {@see AuditRetention} for why the checkpoint
     * exists.
     *
     * @var array<string, list<array{through_sequence: int, through_hash: string|null, anchors_before: string|null}>>
     */
    private array $checkpoints = [];

    /**
     * Prefixes retention removed and a checkpoint explains.
     *
     * @var list<array{chain: string, through_sequence: int}>
     */
    private array $purged = [];

    /**
     * Events that share their place in the chain with another true event.
     *
     * @var list<array{chain: string, sequence: int, event: string}>
     */
    private array $shared = [];

    /** Verify the audit hash chains and daily anchors (§8.22.1). */
    public function handle(AnchorDigest $digest): int
    {
        if (! Audit::hasKey()) {
            $this->components->error('No audit key configured. Set DOCUP_AUDIT_KEY (§8.22.1).');

            return self::FAILURE;
        }

        /*
         * Artisan keeps one instance of a command per process, so a second
         * run in the same process (a test, a long-lived worker) would report
         * the first run's failures as its own.
         */
        $this->failures = [];
        $this->eventsChecked = 0;
        $this->anchorsChecked = 0;
        $this->digestChecked = 0;
        $this->digestBackfilled = 0;
        $this->purged = [];
        $this->shared = [];

        $key = Audit::key();
        $this->checkpoints = $this->retentionCheckpoints();

        foreach ($this->chains() as $chainKey) {
            $this->verifyChain($chainKey, $key);
            $this->verifyAnchors($chainKey, $key);
        }

        $this->verifyAgainstTheDigest($digest);

        return $this->report($digest);
    }

    /**
     * 🛑 Compare the in-database anchors with the independently stored
     * digest, in both directions.
     *
     * This is Phase 35's exit criterion — "the audit anchor verifies against an
     * independently stored digest" — and it is the only check in this command
     * that an attacker holding the database AND `k_audit` cannot satisfy by
     * recomputation. Every other check reads the database and asks whether the
     * database is internally consistent, which it will be: they rewrote the
     * events, re-chained the hashes and re-signed the anchors, and the key they
     * used was the real one.
     *
     * Four disagreements, and they mean different things:
     *
     * - **a head hash that differs** is the alarm. The same chain and day
     *   anchored two different heads, so one of the two stores was rewritten
     *   after the fact.
     * - **an anchor absent from the digest** is either an anchor inserted
     *   directly into the database, or a digest that was not being written when
     *   that day was anchored. Both are findings. The second is the ordinary
     *   one, and the next `docup:audit:anchor` writes it into the digest marked
     *   backfilled, which this reports as a note rather than a failure
     *   (RM-519). Before that change it failed every run for 400 days.
     * - **a digest line with no anchor** is an anchor DELETED from the
     *   database, which `audit_anchors`' triggers refuse for the application
     *   and do not refuse for somebody who can drop a trigger.
     * - **a broken digest chain** is the file itself edited. Each line names
     *   the previous line's hash, so pruning the line for the day you tampered
     *   with leaves a file that agrees with the database everywhere it still
     *   speaks — and fails here.
     */
    private function verifyAgainstTheDigest(AnchorDigest $digest): void
    {
        if (! $digest->isConfigured()) {
            return;
        }

        foreach ($digest->brokenLines() as $broken) {
            $this->recordFailure(
                str_repeat(chr(0), 16),
                null,
                null,
                'digest chain broken',
                'the anchor digest file has been edited: '.$broken,
            );
        }

        $entries = $digest->entries();
        $stored = $digest->stored();

        foreach ($stored as $reference => $anchor) {
            $this->digestChecked++;

            if (! array_key_exists($reference, $entries)) {
                $this->recordFailure(
                    str_repeat(chr(0), 16),
                    null,
                    $anchor['sequence'],
                    'anchor not in the digest',
                    $reference.' is anchored in the database and absent from the independent digest; '
                        .'either it was inserted directly, or the digest was not written that day. The next '
                        .'docup:audit:anchor writes it into the digest, marked backfilled',
                );

                continue;
            }

            $this->digestBackfilled += $entries[$reference]['backfilled'] ? 1 : 0;

            if (! hash_equals($entries[$reference]['head'], $anchor['head'])) {
                $this->recordFailure(
                    str_repeat(chr(0), 16),
                    null,
                    $anchor['sequence'],
                    '🛑 anchor disagrees with the digest',
                    $reference.' anchors head '.$anchor['head'].' in the database and '
                        .$entries[$reference]['head'].' in the independent digest. One of the two stores '
                        .'was rewritten after the anchor was made.',
                );
            }
        }

        foreach ($entries as $reference => $entry) {
            if (! array_key_exists($reference, $stored) && ! $this->anchorRetired($reference)) {
                $this->recordFailure(
                    str_repeat(chr(0), 16),
                    null,
                    $entry['sequence'],
                    '🛑 anchor missing from the database',
                    $reference.' is in the independent digest and no longer in `audit_anchors`; an anchor '
                        .'was deleted',
                );
            }
        }
    }

    /**
     * Every chain present in the log.
     *
     * Read from the data rather than from the organisations table on purpose:
     * §8.22.1 retains audit events after an organisation is deleted, so a chain
     * can outlive its tenant and must still be verified. Driving this from
     * `organisations` would silently stop checking exactly the history most
     * likely to be of interest after an incident.
     *
     * 🛑 And from the anchors as well as the events (RM-522). A chain whose
     * every event was deleted is otherwise absent from this list, so neither
     * its events nor its anchors were looked at and the run passed. Retention
     * always leaves a checkpoint event behind, so an anchored chain with no
     * events is never legitimate, and its anchors now fail as orphaned.
     *
     * @return list<string>
     */
    private function chains(): array
    {
        $only = $this->option('organisation');

        if (is_string($only) && $only !== '') {
            /** @var list<object{chain_key: string}> $rows */
            $rows = DB::select(
                'SELECT `chain_key` FROM `audit_events` WHERE `organisation_id` = UUID_TO_BIN(?)
                 UNION
                 SELECT `chain_key` FROM `audit_anchors` WHERE `chain_key` = UUID_TO_BIN(?)',
                [$only, $only],
            );

            /*
             * A wiped organisation and a mistyped one look the same from here,
             * and neither has been verified, so neither may pass.
             */
            if ($rows === []) {
                $this->recordFailure(
                    str_repeat(chr(0), 16),
                    null,
                    null,
                    'nothing to verify',
                    'organisation '.$only.' has no audit events and no anchors: it does not exist, '
                        .'or its whole chain has been deleted',
                );
            }
        } else {
            /** @var list<object{chain_key: string}> $rows */
            $rows = DB::select(
                'SELECT `chain_key` FROM `audit_events` UNION SELECT `chain_key` FROM `audit_anchors` ORDER BY `chain_key`',
            );
        }

        return array_map(static fn (object $row): string => (string) $row->chain_key, $rows);
    }

    private function verifyChain(string $chainKey, string $key): void
    {
        $expectedSequence = 1;

        /*
         * A place in the chain can hold more than one true event, so these are
         * the hashes at the place being read and at the one before it. Until
         * RM-440, two changes made at once could each write the same place.
         *
         * 🛑 Accepting both hides no tampering. Each must carry a hash made with
         * the audit key and link to an event at the place before, which is
         * exactly what every other event must do.
         */
        $here = [];
        $before = [];

        /*
         * Streamed rather than loaded: a 400-day log is large by design, and a
         * verification command that needs the whole chain in memory is one that
         * stops being runnable exactly when it matters. 🛑 So nothing in the
         * loop may query; the checkpoints it asks about were read before it.
         */
        $rows = StreamedRows::of(
            'SELECT BIN_TO_UUID(`id`) AS id_text, `id`, `occurred_at`, `organisation_id`, `chain_key`,
                    `sequence`, `actor_id`, `actor_type`, `action`, `subject_type`, `subject_id`,
                    `reason_code`, `rule_id`, `payload`, `prev_hash`, `hash`
               FROM `audit_events`
              WHERE `chain_key` = ?
              ORDER BY `sequence` ASC, `occurred_at` ASC',
            [$chainKey],
        );

        $first = true;

        foreach ($rows as $row) {
            $this->eventsChecked++;

            /** @var object{id_text: string, id: string, occurred_at: string, organisation_id: string|null, chain_key: string, sequence: int|string, actor_id: string|null, actor_type: string, action: string, subject_type: string|null, subject_id: string|null, reason_code: string|null, rule_id: string|null, payload: string, prev_hash: string|null, hash: string} $row */
            $sequence = (int) $row->sequence;

            /*
             * 🛑 §20.3's retention removes a chain's oldest events, so a chain
             * may legitimately start above 1. It is accepted only when a
             * retained checkpoint names exactly the sequence and the hash
             * this first survivor links back to (D2-03). Then the
             * link is checked against the checkpoint instead of against a row
             * that no longer exists. Any other missing prefix is reported as
             * a gap, as it always was.
             */
            if ($first && $sequence > 1 && $row->prev_hash !== null
                && $this->purgedThrough($chainKey, $sequence - 1, $row->prev_hash)) {
                $this->purged[] = [
                    'chain' => $chainKey === str_repeat("\x00", 16) ? 'installation' : bin2hex($chainKey),
                    'through_sequence' => $sequence - 1,
                ];
                $expectedSequence = $sequence;
                $here = [$row->prev_hash];
            }

            $shares = ! $first && $sequence === $expectedSequence - 1;
            $first = false;

            if (! $shares) {
                $before = $here;
                $here = [];
            }

            if (! $shares && $sequence !== $expectedSequence) {
                $this->recordFailure(
                    $chainKey,
                    $row->id_text,
                    $sequence,
                    'sequence gap',
                    "expected sequence {$expectedSequence} but found {$sequence}; "
                    .'a row has been deleted or inserted'
                );

                // Resynchronise so one deletion does not report every
                // subsequent row as a gap. The link check below still runs.
                $expectedSequence = $sequence;
            }

            $fields = [
                'action' => $row->action,
                'actor_id' => $row->actor_id === null ? null : bin2hex($row->actor_id),
                'actor_type' => $row->actor_type,
                'chain_key' => bin2hex($row->chain_key),
                'id' => bin2hex($row->id),
                'occurred_at' => $row->occurred_at,
                'organisation_id' => $row->organisation_id === null ? null : bin2hex($row->organisation_id),
                // 🛑 Re-canonicalised, NOT taken verbatim from the column.
                //
                // `payload` is a native MySQL JSON column, and the JSON type is
                // **not byte-preserving**: MySQL parses the document and stores
                // its own normalised form, sorting object keys by length and
                // then by bytes, and inserting a space after each colon. So
                // `{"from":"x","to":"y"}` comes back as `{"to": "y", "from":
                // "x"}` — different bytes, identical meaning.
                //
                // Hashing the stored string would therefore fail verification
                // on every event with a non-empty payload, immediately, which
                // is exactly how this was found: freshly written rows reported
                // as tampered while empty-payload rows passed.
                //
                // Decoding and re-encoding through CanonicalJson is stable
                // because that class fixes the key order itself and rejects the
                // types whose round trip is not exact (floats especially). The
                // column stays queryable with MySQL's JSON functions, which a
                // text column would have cost.
                'payload_json' => $this->canonicalPayload($row->payload),
                'reason_code' => $row->reason_code,
                'rule_id' => $row->rule_id === null ? null : bin2hex($row->rule_id),
                'sequence' => $sequence,
                'subject_id' => $row->subject_id === null ? null : bin2hex($row->subject_id),
                'subject_type' => $row->subject_type,
            ];

            $recomputed = Audit::chainHash(Audit::canonicalEvent($fields), $row->prev_hash, $key);

            /*
             * 🛑 A row written before RM-803 hashed a list of more than ten
             * items as an object (B67-1). Such a row is checked in the form it
             * was written in: the payload alone differs, so a row that matches
             * neither form is still a mismatch.
             */
            if (! hash_equals($row->hash, $recomputed)) {
                $legacy = Audit::chainHash(
                    Audit::canonicalEvent(['payload_json' => $this->canonicalPayload($row->payload, legacy: true)] + $fields),
                    $row->prev_hash,
                    $key,
                );

                $recomputed = hash_equals($row->hash, $legacy) ? $legacy : $recomputed;
            }

            // hash_equals, not ===. Comparison of a MAC is a timing-sensitive
            // operation by habit even where the attacker is not watching, and
            // habits are what survive into code where it does matter.
            if (! hash_equals($row->hash, $recomputed)) {
                $this->recordFailure(
                    $chainKey,
                    $row->id_text,
                    $sequence,
                    'hash mismatch',
                    'the row contents do not match its hash: stored '
                    .substr(bin2hex($row->hash), 0, 16).'…, recomputed '
                    .substr(bin2hex($recomputed), 0, 16).'…'
                );
            }

            $linked = $before === []
                ? $row->prev_hash === null
                : $row->prev_hash !== null && in_array($row->prev_hash, $before, true);

            if ($shares && $linked) {
                $this->shared[] = [
                    'chain' => $chainKey === str_repeat("\x00", 16) ? 'installation' : bin2hex($chainKey),
                    'sequence' => $sequence,
                    'event' => $row->id_text,
                ];
            }

            if (! $linked) {
                $this->recordFailure(
                    $chainKey,
                    $row->id_text,
                    $sequence,
                    'broken link',
                    'prev_hash does not match the preceding event; a row was inserted, '
                    .'removed or reordered'
                );
            }

            $here[] = $row->hash;
            $expectedSequence = $sequence + 1;
        }
    }

    private function verifyAnchors(string $chainKey, string $key): void
    {
        /** @var list<object{id_text: string, anchored_on: string, head_hash: string, head_sequence: int|string, signature: string}> $anchors */
        $anchors = DB::select(
            'SELECT BIN_TO_UUID(`id`) AS id_text, `anchored_on`, `head_hash`, `head_sequence`, `signature`
               FROM `audit_anchors`
              WHERE `chain_key` = ?
              ORDER BY `anchored_on` ASC',
            [$chainKey],
        );

        foreach ($anchors as $anchor) {
            $this->anchorsChecked++;

            $expected = Audit::anchorSignature(
                $anchor->head_hash,
                $chainKey,
                $anchor->anchored_on,
                $key,
            );

            if (! hash_equals($anchor->signature, $expected)) {
                $this->recordFailure(
                    $chainKey,
                    $anchor->id_text,
                    (int) $anchor->head_sequence,
                    'anchor signature mismatch',
                    "the anchor for {$anchor->anchored_on} is not signed with this key; the chain "
                    .'may have been rewritten and re-hashed'
                );

                continue;
            }

            // And that the anchor still describes the chain it anchors.
            /** @var object{hash: string}|null $atSequence */
            $atSequence = DB::selectOne(
                'SELECT `hash` FROM `audit_events` WHERE `chain_key` = ? AND `sequence` = ? ORDER BY `hash` = ? DESC LIMIT 1',
                [$chainKey, $anchor->head_sequence, $anchor->head_hash],
            );

            if ($atSequence === null && $this->retiredByRetention($chainKey, (int) $anchor->head_sequence, $anchor->head_hash)) {
                /*
                 * The anchor still stands and the event it names is gone. On a
                 * quiet chain a recent anchor can name an old head, and §20.3's
                 * retention may already have removed that head. A checkpoint
                 * at or past that sequence says so, and the hash was compared
                 * against it where the checkpoint recorded one.
                 */
                continue;
            }

            if ($atSequence === null) {
                $this->recordFailure(
                    $chainKey,
                    $anchor->id_text,
                    (int) $anchor->head_sequence,
                    'anchor orphaned',
                    "the anchor for {$anchor->anchored_on} names sequence {$anchor->head_sequence}, "
                    .'which no longer exists'
                );
            } elseif (! hash_equals($atSequence->hash, $anchor->head_hash)) {
                $this->recordFailure(
                    $chainKey,
                    $anchor->id_text,
                    (int) $anchor->head_sequence,
                    'anchor head changed',
                    "the event at sequence {$anchor->head_sequence} no longer hashes to what the "
                    ."anchor for {$anchor->anchored_on} recorded"
                );
            }
        }
    }

    /**
     * Every retention checkpoint in the log, grouped by chain.
     *
     * @return array<string, list<array{through_sequence: int, through_hash: string|null, anchors_before: string|null}>>
     *
     * @throws \JsonException when a checkpoint's payload is not JSON
     */
    private function retentionCheckpoints(): array
    {
        /** @var list<object{chain_key: string, payload: string}> $rows */
        $rows = DB::select(
            'SELECT `chain_key`, `payload` FROM `audit_events` WHERE `action` = ? ORDER BY `sequence` ASC',
            [AuditRetention::CHECKPOINT],
        );

        $checkpoints = [];

        foreach ($rows as $row) {
            $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);

            // Checked field by field rather than trusted by annotation: a row
            // with this action but another shape excuses nothing.
            if (! is_array($payload) || ! is_int($payload['through_sequence'] ?? null)) {
                continue;
            }

            $checkpoints[$row->chain_key][] = [
                'through_sequence' => $payload['through_sequence'],
                'through_hash' => is_string($payload['through_hash'] ?? null) ? $payload['through_hash'] : null,
                'anchors_before' => is_string($payload['anchors_before'] ?? null) ? $payload['anchors_before'] : null,
            ];
        }

        return $checkpoints;
    }

    /** Does a checkpoint name exactly this sequence and hash as purged? */
    private function purgedThrough(string $chainKey, int $sequence, string $hash): bool
    {
        foreach ($this->checkpoints[$chainKey] ?? [] as $checkpoint) {
            if ($checkpoint['through_sequence'] === $sequence
                && $checkpoint['through_hash'] !== null
                && hash_equals($checkpoint['through_hash'], bin2hex($hash))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Was this anchor's head removed by retention?
     *
     * Covered when a checkpoint's purge reaches the head. Where a checkpoint
     * stopped exactly at the head, its recorded hash must also match, so an
     * anchor cannot be excused for a head that was different when it was
     * purged.
     */
    private function retiredByRetention(string $chainKey, int $headSequence, string $headHash): bool
    {
        $covered = false;

        foreach ($this->checkpoints[$chainKey] ?? [] as $checkpoint) {
            if ($checkpoint['through_sequence'] === $headSequence
                && $checkpoint['through_hash'] !== null
                && ! hash_equals($checkpoint['through_hash'], bin2hex($headHash))) {
                return false;
            }

            if ($checkpoint['through_sequence'] >= $headSequence) {
                $covered = true;
            }
        }

        return $covered;
    }

    /**
     * Was a digest entry's anchor retired by retention rather than deleted?
     *
     * 🛑 The digest is append-only and never forgets an anchor, while §20.3
     * retires anchors with the events they anchor. An entry missing from the
     * database is excused only when its own chain carries a checkpoint whose
     * anchor cutoff is after the entry's day. Any other missing anchor is
     * still the deletion the digest exists to catch.
     *
     * @param  string  $reference  `chainhex:Y-m-d`, as {@see AnchorDigest} keys it
     */
    private function anchorRetired(string $reference): bool
    {
        [$chainHex, $day] = array_pad(explode(':', $reference, 2), 2, '');

        if (preg_match('/^[0-9a-f]{32}$/', $chainHex) !== 1 || $day === '') {
            return false;
        }

        foreach ($this->checkpoints[(string) hex2bin($chainHex)] ?? [] as $checkpoint) {
            if ($checkpoint['anchors_before'] !== null && $day < $checkpoint['anchors_before']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored payload, re-encoded into the canonical form that was hashed.
     *
     * @throws \JsonException
     */
    private function canonicalPayload(string $stored, bool $legacy = false): string
    {
        /** @var array<array-key, mixed> $decoded */
        $decoded = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);

        return $legacy ? CanonicalJson::encodeLegacy($decoded) : CanonicalJson::encode($decoded);
    }

    // Named recordFailure(), NOT fail(): Illuminate\Console\Command declares a
    // public fail(), so a private override is a fatal error at class-load time.
    // The mistake has been made twice, which is why the reason sits beside the
    // name.
    private function recordFailure(string $chainKey, ?string $eventId, ?int $sequence, string $kind, string $detail): void
    {
        $this->failures[] = [
            'chain' => $chainKey === str_repeat("\x00", 16) ? 'installation' : bin2hex($chainKey),
            'event' => $eventId,
            'sequence' => $sequence,
            'kind' => $kind,
            'detail' => $detail,
        ];
    }

    private function report(AnchorDigest $digest): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'events_checked' => $this->eventsChecked,
                'anchors_checked' => $this->anchorsChecked,
                'digest_checked' => $this->digestChecked,
                'digest_backfilled' => $this->digestBackfilled,
                'digest' => $digest->path(),
                'purged_by_retention' => $this->purged,
                'shared_places' => $this->shared,
                'failures' => $this->failures,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $this->failures === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();

        if ($this->failures === []) {
            $this->line(sprintf(
                '  <fg=green>ok</>    %d event%s and %d anchor%s verify.',
                $this->eventsChecked,
                $this->eventsChecked === 1 ? '' : 's',
                $this->anchorsChecked,
                $this->anchorsChecked === 1 ? '' : 's',
            ));

            /*
             * 🛑 Said either way, because "the chain verifies" means two very
             * different things with and without an independent store.
             *
             * Without one, every check above read the database and found it
             * internally consistent — which an attacker who rewrote the events
             * and re-signed the anchors with the real key would also produce.
             * An operator reading a green line is entitled to know which of
             * the two statements they just got.
             */
            foreach ($this->purged as $purged) {
                $this->line(sprintf(
                    '  <fg=yellow>note</>  chain %s starts after sequence %d, removed by retention (§20.3) and recorded in a checkpoint.',
                    $purged['chain'],
                    $purged['through_sequence'],
                ));
            }

            if ($this->shared !== []) {
                $this->line(sprintf(
                    '  <fg=yellow>note</>  %d event%s an older version wrote at the same moment as another. Each is signed and unaltered.',
                    count($this->shared),
                    count($this->shared) === 1 ? '' : 's',
                ));
            }

            if ($this->digestChecked > 0) {
                $this->line(sprintf(
                    '  <fg=green>ok</>    %d anchor%s agree with the independent digest.',
                    $this->digestChecked,
                    $this->digestChecked === 1 ? '' : 's',
                ));

                if ($this->digestBackfilled > 0) {
                    $this->line(sprintf(
                        '  <fg=yellow>note</>  %d of them %s written to the digest late, after the day %s, so %s only what the database held then.',
                        $this->digestBackfilled,
                        $this->digestBackfilled === 1 ? 'was' : 'were',
                        $this->digestBackfilled === 1 ? 'it anchors' : 'they anchor',
                        $this->digestBackfilled === 1 ? 'it records' : 'they record',
                    ));
                }
            } elseif (! $digest->isConfigured()) {
                $this->line('  <fg=yellow>note</>  no independent digest: this verified the database against');
                $this->line('        itself, which somebody holding the database and the audit key could');
                $this->line('        also make pass. Set DOCUP_AUDIT_ANCHOR_DIGEST (§8.22.1).');
            }

            $this->newLine();

            return self::SUCCESS;
        }

        $this->line(sprintf(
            '  <fg=red>FAIL</>  %d problem%s across %d event%s (§8.22.1):',
            count($this->failures),
            count($this->failures) === 1 ? '' : 's',
            $this->eventsChecked,
            $this->eventsChecked === 1 ? '' : 's',
        ));
        $this->newLine();

        // 🛑 Naming the row is the exit criterion. The event UUID is printed
        // first and in full so it can be pasted straight into a query.
        foreach ($this->failures as $failure) {
            $this->line(sprintf(
                '    <fg=red>%s</>  event <options=bold>%s</> (chain %s, sequence %s)',
                $failure['kind'],
                $failure['event'] ?? '(unknown)',
                $failure['chain'],
                $failure['sequence'] === null ? '?' : (string) $failure['sequence'],
            ));
            $this->line('      <fg=gray>'.$failure['detail'].'</>');
        }

        $this->newLine();
        $this->line('  <fg=gray>The audit log is insert-only for the application (§8.22.1), so a mismatch</>');
        $this->line('  <fg=gray>means the row was changed outside it. Treat this as a security event.</>');
        $this->newLine();

        return self::FAILURE;
    }
}
