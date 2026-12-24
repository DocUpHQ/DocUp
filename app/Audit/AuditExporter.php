<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit;

use App\Support\StreamedRows;
use Illuminate\Support\Carbon;

/**
 * §8.22.1's audit export, as NDJSON: a metadata line, the events in chain
 * order, then the signed anchors.
 *
 * One writer for both surfaces (RM-131 C-11): `docup:audit:export`
 * on the host, and the dashboard download that §8.13.2's
 * `installation.audit.export` now gates. Two writers would be two formats,
 * and a verifier that accepts one would sooner or later meet the other.
 *
 * NDJSON rather than a JSON array: a 400-day log does not fit in a parser's
 * memory as one document, and a truncated array is invalid JSON whereas a
 * truncated NDJSON file is a valid prefix of itself.
 */
final class AuditExporter
{
    /**
     * Write the export to an open stream.
     *
     * @param  resource  $handle
     * @param  string|null  $organisation  one organisation's chain only, as a UUID
     * @return array{events: int, anchors: int}
     */
    public function export($handle, ?Carbon $from, ?Carbon $to, ?string $organisation = null, bool $anchors = true): array
    {
        $this->writeHeader($handle, $from, $to, $organisation);
        $events = $this->writeEvents($handle, $from, $to, $organisation);

        return ['events' => $events, 'anchors' => $anchors ? $this->writeAnchors($handle, $from, $to, $organisation) : 0];
    }

    /**
     * A leading metadata line, so a consumer knows what it is holding.
     *
     * Deliberately NOT signed, and deliberately not part of any chain: it
     * describes the export rather than the evidence. Signing it would imply the
     * export itself is attested, which it is not — the per-event hashes and the
     * anchors are the attestation, and they are verifiable without trusting
     * this line at all.
     *
     * @param  resource  $handle
     */
    private function writeHeader($handle, ?Carbon $from, ?Carbon $to, ?string $organisation): void
    {
        $this->writeLine($handle, [
            'type' => 'export_metadata',
            'format' => 'docup-audit-ndjson',
            'format_version' => 1,
            'exported_at' => now('UTC')->format('Y-m-d\TH:i:s.v\Z'),
            'from' => $from?->format('Y-m-d'),
            'to' => $to?->format('Y-m-d'),
            'organisation' => $organisation,
            'hash_algorithm' => 'hmac-sha256',
            'note' => 'Verify with docup:audit:verify, or independently: each event hash is '
                .'HMAC(k_audit, canonical_json || prev_hash) over the fields below.',
        ]);
    }

    /** @param  resource  $handle */
    private function writeEvents($handle, ?Carbon $from, ?Carbon $to, ?string $organisation): int
    {
        [$where, $bindings] = self::filters($from, $to, $organisation, 'organisation_id', 'occurred_at', 'Y-m-d H:i:s.v');

        $sql = 'SELECT BIN_TO_UUID(`id`) AS id, `occurred_at`, `organisation_id`, `chain_key`, `sequence`,
                       `actor_id`, `actor_type`, `action`, `subject_type`, `subject_id`, `reason_code`,
                       `rule_id`, `payload`, `prev_hash`, `hash`
                  FROM `audit_events`'
            .($where === [] ? '' : ' WHERE '.implode(' AND ', $where))
            .' ORDER BY `chain_key` ASC, `sequence` ASC';

        $count = 0;

        // Streamed: a 400-day log is large by design, and an export that needs
        // it all in memory stops working exactly when someone needs it.
        foreach (StreamedRows::of($sql, $bindings) as $row) {
            /** @var object{id: string, occurred_at: string, organisation_id: string|null, chain_key: string, sequence: int|string, actor_id: string|null, actor_type: string, action: string, subject_type: string|null, subject_id: string|null, reason_code: string|null, rule_id: string|null, payload: string, prev_hash: string|null, hash: string} $row */
            $this->writeLine($handle, [
                'type' => 'event',
                'id' => $row->id,
                'occurred_at' => $row->occurred_at,
                'organisation_id' => $row->organisation_id === null ? null : bin2hex($row->organisation_id),
                'chain_key' => bin2hex($row->chain_key),
                'sequence' => (int) $row->sequence,
                'actor_id' => $row->actor_id === null ? null : bin2hex($row->actor_id),
                'actor_type' => $row->actor_type,
                'action' => $row->action,
                'subject_type' => $row->subject_type,
                'subject_id' => $row->subject_id === null ? null : bin2hex($row->subject_id),
                'reason_code' => $row->reason_code,
                'rule_id' => $row->rule_id === null ? null : bin2hex($row->rule_id),
                'payload' => json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR),
                'prev_hash' => $row->prev_hash === null ? null : bin2hex($row->prev_hash),
                'hash' => bin2hex($row->hash),
            ]);

            $count++;
        }

        return $count;
    }

    /**
     * The anchors.
     *
     * Included by default because without them the export is only
     * self-consistent: a rewritten-and-re-hashed chain exports cleanly and
     * verifies cleanly. The anchors are what make the export evidence rather
     * than a transcript.
     *
     * 🛑 Only the chain and the days the export covers. One organisation's
     * export carried every other organisation's anchors, so it named every
     * other tenant and how active each was on each day (RM-803, B25-8). An
     * organisation's chain key is its id.
     *
     * @param  resource  $handle
     */
    private function writeAnchors($handle, ?Carbon $from, ?Carbon $to, ?string $organisation): int
    {
        [$where, $bindings] = self::filters($from, $to, $organisation, 'chain_key', 'anchored_on', 'Y-m-d');

        $sql = 'SELECT BIN_TO_UUID(`id`) AS id, `chain_key`, `anchored_on`, `head_hash`,
                       `head_sequence`, `event_count`, `signature`
                  FROM `audit_anchors`'
            .($where === [] ? '' : ' WHERE '.implode(' AND ', $where))
            .' ORDER BY `chain_key` ASC, `anchored_on` ASC';

        $count = 0;

        foreach (StreamedRows::of($sql, $bindings) as $row) {
            /** @var object{id: string, chain_key: string, anchored_on: string, head_hash: string, head_sequence: int|string, event_count: int|string, signature: string} $row */
            $this->writeLine($handle, [
                'type' => 'anchor',
                'id' => $row->id,
                'chain_key' => bin2hex($row->chain_key),
                'anchored_on' => $row->anchored_on,
                'head_hash' => bin2hex($row->head_hash),
                'head_sequence' => (int) $row->head_sequence,
                'event_count' => (int) $row->event_count,
                'signature' => bin2hex($row->signature),
            ]);

            $count++;
        }

        return $count;
    }

    /**
     * The export's organisation and dates, as conditions on one table's columns.
     *
     * @return array{0: list<string>, 1: list<string>} the conditions and their bindings
     */
    private static function filters(?Carbon $from, ?Carbon $to, ?string $organisation, string $organisationColumn, string $dateColumn, string $dateFormat): array
    {
        $where = [];
        $bindings = [];

        if ($organisation !== null && $organisation !== '') {
            $where[] = '`'.$organisationColumn.'` = UUID_TO_BIN(?)';
            $bindings[] = $organisation;
        }

        if ($from instanceof Carbon) {
            $where[] = '`'.$dateColumn.'` >= ?';
            $bindings[] = $from->format($dateFormat);
        }

        if ($to instanceof Carbon) {
            $where[] = '`'.$dateColumn.'` < ?';
            $bindings[] = $to->format($dateFormat);
        }

        return [$where, $bindings];
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $line
     */
    private function writeLine($handle, array $line): void
    {
        fwrite($handle, json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
    }
}
