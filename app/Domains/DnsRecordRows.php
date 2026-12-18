<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Domains;

use App\Api\Presenter;
use App\Models\Domain;

/**
 * 🛑 §8.10.8: the DNS records a waiting domain needs, as plain rows a page
 * shows as text to copy.
 *
 * Built from {@see Presenter::dns()}, the same answer the API gives, so a
 * page and `GET /api/v3/domains/{id}` cannot tell an operator to publish two
 * different records. Shared by the project's and the organisation's domain
 * pages for the same reason.
 */
final class DnsRecordRows
{
    /**
     * The records for a domain, split into the one that proves it and the
     * ones that may stand in for it or route visitors to it.
     *
     * @param  Domain  $domain  a domain, in any state
     * @return array{apex: bool, required: list<array{type: string, name: string, value: string}>, alternatives: list<array{type: string, name: string, value: string}>}
     */
    public static function of(Domain $domain): array
    {
        $dns = Presenter::dns($domain);

        return [
            'apex' => ($dns['is_apex'] ?? false) === true,
            'required' => self::plain($dns['records'] ?? []),
            'alternatives' => self::plain($dns['alternatives'] ?? []),
        ];
    }

    /** @return list<array{type: string, name: string, value: string}> */
    private static function plain(mixed $records): array
    {
        $rows = [];

        foreach (is_array($records) ? $records : [] as $record) {
            if (is_array($record)) {
                $rows[] = [
                    'type' => is_string($record['type'] ?? null) ? $record['type'] : '',
                    'name' => is_string($record['name'] ?? null) ? $record['name'] : '',
                    'value' => is_string($record['value'] ?? null) ? $record['value'] : '',
                ];
            }
        }

        return $rows;
    }
}
