<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Telemetry;

use Illuminate\Support\Facades\DB;

/**
 * §8.22.12's one documented payload.
 *
 * > "Telemetry MUST be **off by default and opt-in**, aggregate only (version,
 * > PHP and MySQL version, bucketed project and version counts, enabled
 * > drivers), never hostnames, domains or email addresses, one documented
 * > payload, one endpoint, trivially disabled, with a written promise it will
 * > never gate a feature."
 *
 * 🛑 That parenthesis is a CLOSED list, and this class is built so that
 * breaking it fails a test rather than shipping. {@see KEYS} is the key set,
 * `TelemetryTest` asserts the payload's keys are exactly those, and it builds
 * a fixture installation with an organisation name, a project slug, a custom
 * domain and a user's email address and asserts that none of those strings
 * appears anywhere in the encoded payload.
 *
 * ## 🛑 Why counts are bucketed and not rounded
 *
 * A bucket is not a privacy nicety. An exact project count is a fingerprint:
 * combined with a version count and a driver set it identifies a specific
 * installation among a population, which is the thing aggregate telemetry is
 * supposed not to do. §8.22.12 says "bucketed", so the payload carries
 * `"6-20"` rather than `11` — and `"1"` and `"2-5"` are deliberately narrow,
 * because the useful signal at the small end is "is anybody running more than
 * one project", not the number.
 *
 * ## What is NOT here
 *
 * No installation identifier. There is nothing to correlate two reports with,
 * so the data cannot become a time series about one site, which is a property
 * worth more than the convenience of having one.
 */
final class TelemetryPayload
{
    /**
     * 🛑 The documented key set, which is §8.22.12's parenthesis exactly.
     *
     * `schema` is the one addition and it is not data about the installation:
     * it names the payload format so a receiver can reject a version it does
     * not understand instead of guessing. Every other key maps to a phrase in
     * the clause.
     */
    public const array KEYS = [
        'schema',
        'release',
        'php',
        'mysql',
        'projects',
        'versions',
        'drivers',
    ];

    public const string SCHEMA = 'docup.telemetry/1';

    /**
     * Build the payload.
     *
     * @return array{schema: string, release: string, php: string, mysql: string, projects: string, versions: string, drivers: array<string, string|list<string>>}
     */
    public function build(): array
    {
        return [
            'schema' => self::SCHEMA,

            /*
             * The release, or `unknown`.
             *
             * 🛑 Not invented. DocUp has no release identifier at runtime until
             * §17's Phase 36 builds `docup:upgrade` and the release process
             * stamps one; reporting a number this code made up would be worse
             * than reporting that it does not know. `DOCUP_RELEASE` is read
             * when the release process sets it.
             */
            'release' => $this->release(),
            'php' => PHP_VERSION,
            'mysql' => $this->databaseVersion(),
            'projects' => $this->bucket($this->countOf('projects')),
            'versions' => $this->bucket($this->countOf('project_versions')),
            'drivers' => $this->drivers(),
        ];
    }

    /**
     * 🛑 The bucket boundaries, as §8.22.12's "bucketed" rather than a count.
     *
     * Open-ended at the top on purpose: "500+" says a large installation
     * exists without saying how large, and the difference between 900 and
     * 4,000 projects is the difference between two identifiable sites.
     */
    public function bucket(int $count): string
    {
        return match (true) {
            $count <= 0 => '0',
            $count === 1 => '1',
            $count <= 5 => '2-5',
            $count <= 20 => '6-20',
            $count <= 100 => '21-100',
            $count <= 500 => '101-500',
            default => '500+',
        };
    }

    /**
     * The drivers in use, by TYPE.
     *
     * 🛑 Types, never names or addresses. "oidc" is a driver type; the
     * binding's display name, its issuer URL and the organisation it belongs
     * to are all things an operator chose and any of them could identify the
     * installation. §8.22.12 forbids hostnames and domains, and an issuer URL
     * is both.
     *
     * @return array<string, string|list<string>>
     */
    public function drivers(): array
    {
        return [
            'search' => $this->configuredString('docup.search.driver'),
            'edge' => $this->configuredString('docup.edge.driver'),
            'isolation' => $this->configuredString('builds.sandbox.isolation'),
            'mail' => $this->configuredString('mail.default'),
            'identity' => $this->identityTypes(),
        ];
    }

    /** @return list<string> */
    private function identityTypes(): array
    {
        /** @var list<object{type: string}> $rows */
        /*
         * Active bindings only: a draft or disabled binding is a type somebody
         * tried, not a driver this installation runs on.
         */
        $rows = DB::select(
            'SELECT DISTINCT `type` FROM `auth_provider_bindings` WHERE `state` IN (?, ?)',
            ['active', 'degraded'],
        );

        $types = array_map(static fn (object $row): string => $row->type, $rows);

        sort($types);

        return $types;
    }

    private function countOf(string $table): int
    {
        /*
         * Counted with SQL rather than through Eloquent, so the organisation
         * scope does not narrow it: this is an installation-wide aggregate and
         * a tenant-scoped count would under-report every installation with
         * more than one organisation. Soft-deleted rows are excluded because
         * they are pending erasure (§8.22.6), not in service.
         */
        $count = DB::scalar('SELECT COUNT(*) FROM `'.$table.'` WHERE `deleted_at` IS NULL');

        return is_numeric($count) ? (int) $count : 0;
    }

    private function databaseVersion(): string
    {
        $version = DB::scalar('SELECT VERSION()');

        return is_string($version) ? $version : 'unknown';
    }

    private function release(): string
    {
        $release = config('docup.release');

        return is_string($release) && $release !== '' ? $release : 'unknown';
    }

    private function configuredString(string $key): string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : 'none';
    }
}
