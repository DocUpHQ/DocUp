<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Telemetry;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Egress\EgressRefused;
use App\Egress\HardenedEgressClient;
use App\Features\Feature;
use App\Features\Features;
use App\Operations\ReleaseLine;
use Illuminate\Support\Facades\Cache;

/**
 * §8.22.12's telemetry and its separately toggleable advisory check.
 *
 * 🛑 "Telemetry MUST be **off by default and opt-in** ... one documented
 * payload, one endpoint, trivially disabled, with a written promise it will
 * never gate a feature. A separately toggleable **security-advisory check**
 * MUST be offered — more valuable than telemetry — with its privacy cost
 * stated plainly: it reveals your IP and version."
 *
 * ## 🛑 The written promise, written here
 *
 * **Telemetry will never gate a feature.** No capability, no limit, no
 * warning and no nag depends on whether an installation sends it, and nothing
 * in DocUp reads the flag except this class. `TelemetryArchitectureTest`
 * enforces that: a second reader of `Feature::Telemetry` anywhere in `app/`
 * fails CI, which is what turns the promise into a property instead of a
 * sentence in a privacy policy.
 *
 * ## Two switches, not one mode
 *
 * The advisory check is more valuable than telemetry and costs something
 * different: it reveals an IP and a version to whoever serves the advisory
 * feed, and it sends no payload at all. An installation that wants to know
 * about a vulnerability in the version it runs, and wants to tell nobody
 * anything else, is the normal case — so it is two flags, and
 * {@see advisories()} does not consult the telemetry one.
 *
 * ## Both are refusals, never exceptions, when switched off
 *
 * A disabled send returns {@see TelemetryOutcome::Disabled} rather than
 * throwing. The caller is a scheduler, and a scheduled task that throws on
 * the default configuration would fill an installation's logs with the
 * consequence of a privacy default working correctly.
 */
final class Telemetry
{
    /** Where the last advisory check's result is kept for `docup:doctor` (RM-641). */
    public const string LAST_ADVISORY_CHECK = 'docup:advisories:last';

    /**
     * @param  Features  $features  the feature-flag registry (§8.22.10)
     * @param  TelemetryPayload  $payload  the one documented payload (§8.22.12)
     * @param  HardenedEgressClient  $egress  the only way out (§4.3/7)
     */
    public function __construct(
        private readonly Features $features,
        private readonly TelemetryPayload $payload,
        private readonly HardenedEgressClient $egress,
    ) {}

    /**
     * Send the payload, if and only if an operator opted in.
     *
     * @return array{outcome: TelemetryOutcome, endpoint: string|null, payload: array<string, mixed>, detail: string|null}
     */
    public function send(): array
    {
        $payload = $this->payload->build();

        if (! $this->features->enabled(Feature::Telemetry)) {
            return $this->result(TelemetryOutcome::Disabled, null, $payload, 'telemetry is off (§8.22.12 default)');
        }

        $endpoint = $this->endpoint('docup.telemetry.endpoint');

        if ($endpoint === null) {
            /*
             * 🛑 Enabled with no endpoint is reported, not silently skipped.
             * An operator who opted in and is sending nowhere has a broken
             * configuration, and the shape this phase has fixed three times is
             * a promise with nothing behind it.
             */
            return $this->result(
                TelemetryOutcome::NoEndpoint,
                null,
                $payload,
                'DOCUP_TELEMETRY_ENDPOINT is unset, so nothing is sent',
            );
        }

        $body = (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        try {
            /*
             * Through the hardened client, which is the sole egress path
             * (§4.3/7): the same scheme allowlist, resolve-then-pin, redirect
             * refusal and byte cap every other outbound request gets. A
             * telemetry endpoint is a URL an operator can change, so it is
             * exactly the kind of request that must not be made with a bare
             * HTTP client.
             */
            $response = $this->egress->post($endpoint, $body, [
                'content-type' => 'application/json',
                'accept' => 'application/json',
            ]);
        } catch (EgressRefused $refused) {
            return $this->result(TelemetryOutcome::Refused, $endpoint, $payload, $refused->getMessage());
        }

        /*
         * 🛑 Audited. An outbound disclosure about this installation is a thing
         * an operator must be able to show happened, and when. The payload is
         * recorded with it, because it holds nothing personal by construction
         * — which is the claim `TelemetryTest` checks.
         */
        Audit::record(
            action: $response->successful() ? 'telemetry.sent' : 'telemetry.rejected',
            actorType: ActorType::System,
            subjectType: 'telemetry',
            reasonCode: 'telemetry_opt_in',
            payload: [
                'status' => $response->status,
                'sent' => $payload,
            ],
        );

        return $this->result(
            $response->successful() ? TelemetryOutcome::Sent : TelemetryOutcome::Rejected,
            $endpoint,
            $payload,
            $response->successful() ? null : 'the endpoint answered '.$response->status,
        );
    }

    /**
     * The security-advisory check (§8.22.12), which sends no payload.
     *
     * 🛑 Its privacy cost, stated here as plainly as the clause asks: this
     * request reveals this installation's IP address and its release, as the
     * `release` query parameter, to whoever serves the feed. Nothing else
     * leaves — no project counts, no drivers, no identifier — and it is a GET,
     * so there is no body to inspect or to get wrong.
     *
     * Each result is kept for `docup:doctor` (RM-641): what the check found
     * was printed by the scheduled command, where nobody read it.
     *
     * @return array{outcome: TelemetryOutcome, endpoint: string|null, advisories: list<array<string, mixed>>, detail: string|null}
     */
    public function advisories(): array
    {
        $result = $this->checkAdvisories();

        Cache::forever(self::LAST_ADVISORY_CHECK, [
            'outcome' => $result['outcome']->value,
            'advisories' => array_map(
                static fn (array $advisory): string => is_string($advisory['id'] ?? null) ? $advisory['id'] : '?',
                $result['advisories'],
            ),
            'detail' => $result['detail'],
            'at' => now()->toIso8601String(),
        ]);

        return $result;
    }

    /**
     * @return array{outcome: TelemetryOutcome, endpoint: string|null, advisories: list<array<string, mixed>>, detail: string|null}
     */
    private function checkAdvisories(): array
    {
        if (! $this->features->enabled(Feature::AdvisoryCheck)) {
            return [
                'outcome' => TelemetryOutcome::Disabled,
                'endpoint' => null,
                'advisories' => [],
                'detail' => 'the advisory check is off (§8.22.12 default)',
            ];
        }

        $endpoint = $this->endpoint('docup.telemetry.advisory_endpoint');

        if ($endpoint === null) {
            return [
                'outcome' => TelemetryOutcome::NoEndpoint,
                'endpoint' => null,
                'advisories' => [],
                'detail' => 'DOCUP_ADVISORY_ENDPOINT is unset, so nothing is checked',
            ];
        }

        /*
         * 🛑 RM-641: the release goes in the query, as the privacy statement
         * says, or the feed cannot tell which advisories apply. A tree that
         * names no release cannot be matched to any, and says so rather than
         * reporting that none apply.
         */
        $release = ReleaseLine::current();

        if ($release === null) {
            return [
                'outcome' => TelemetryOutcome::Rejected,
                'endpoint' => $endpoint,
                'advisories' => [],
                'detail' => 'this tree names no release, so no advisory can be matched to it',
            ];
        }

        $endpoint .= (str_contains($endpoint, '?') ? '&' : '?').http_build_query(['release' => (string) $release]);

        try {
            $response = $this->egress->get($endpoint, ['accept' => 'application/json']);
        } catch (EgressRefused $refused) {
            return [
                'outcome' => TelemetryOutcome::Refused,
                'endpoint' => $endpoint,
                'advisories' => [],
                'detail' => $refused->getMessage(),
            ];
        }

        if (! $response->successful()) {
            return [
                'outcome' => TelemetryOutcome::Rejected,
                'endpoint' => $endpoint,
                'advisories' => [],
                'detail' => 'the feed answered '.$response->status,
            ];
        }

        $decoded = json_decode($response->body, true);

        /*
         * 🛑 RM-641: only a JSON object with an `advisories` list is an answer.
         * A parked domain's HTML page, or JSON of another shape, decoded to
         * nothing and was reported as "no advisories affect this installation".
         */
        if (! is_array($decoded) || ! is_array($decoded['advisories'] ?? null) || ! array_is_list($decoded['advisories'])) {
            return [
                'outcome' => TelemetryOutcome::Rejected,
                'endpoint' => $endpoint,
                'advisories' => [],
                'detail' => 'the feed answered, but not with a JSON object holding an advisories list',
            ];
        }

        $advisories = [];

        foreach ($decoded['advisories'] as $advisory) {
            if (is_array($advisory)) {
                /** @var array<string, mixed> $advisory */
                $advisories[] = $advisory;
            }
        }

        return [
            'outcome' => TelemetryOutcome::Sent,
            'endpoint' => $endpoint,
            'advisories' => $advisories,
            'detail' => null,
        ];
    }

    /**
     * The payload an operator can inspect without sending it.
     *
     * @return array{schema: string, release: string, php: string, mysql: string, projects: string, versions: string, drivers: array<string, string|list<string>>}
     */
    public function preview(): array
    {
        return $this->payload->build();
    }

    private function endpoint(string $key): ?string
    {
        $endpoint = config($key);

        return is_string($endpoint) && $endpoint !== '' ? $endpoint : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{outcome: TelemetryOutcome, endpoint: string|null, payload: array<string, mixed>, detail: string|null}
     */
    private function result(TelemetryOutcome $outcome, ?string $endpoint, array $payload, ?string $detail): array
    {
        return [
            'outcome' => $outcome,
            'endpoint' => $endpoint,
            'payload' => $payload,
            'detail' => $detail,
        ];
    }
}
