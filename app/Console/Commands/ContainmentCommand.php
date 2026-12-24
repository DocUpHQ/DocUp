<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Readers\Containment;
use Illuminate\Console\Command;

/**
 * `docup:containment` — the application's half of §8.12.22's containment proof.
 *
 * 🛑 **It does not fetch anything, and that is the design**, not a limitation.
 * §8.12.22 asks for a check that fetches "through the real edge", which means an
 * HTTP request leaving the application; §8.3.9 routes every outbound request
 * through the one `HardenedEgressClient`, which denies private and loopback
 * addresses — every address the edge has — and the architecture test enforcing
 * that allows one exemption with a note saying an allowlist growing by one
 * legitimate case per phase stops being a gate.
 *
 * So `deploy/containment-self-test.sh` does the fetching with `curl` and this
 * command is what it talks to:
 *
 *   `--plan`    prints the host and path of a known-private asset, or
 *               `state=not_applicable` when the installation has nothing
 *               private published.
 *   `--record`  stores what the probe saw and exits non-zero on a failure, so
 *               the script's exit status is the application's verdict rather
 *               than the script's own opinion.
 *
 * 🛑 Written as a plain name rather than `{@see}`, because Pint's
 * `fully_qualified_strict_types` fixer turns a `{@see}` reference into a real
 * `use` statement — and the Pest `laravel` preset then refuses a console
 * command depending on an HTTP controller, correctly. The reference is worth
 * keeping; the import is not.
 *
 * `App\Http\Controllers\Health\SelfTestController` reports the verdict at
 * §8.1.10's `/_/health/self-test`, and `docup:doctor` refuses to pass without
 * one.
 */
final class ContainmentCommand extends Command
{
    protected $signature = 'docup:containment
        {--plan : Print the host and path of a known-private asset to probe}
        {--record : Store a verdict; requires --status}
        {--status= : The status the edge answered with no credentials}
        {--host= : The host that was probed, for the verdict}
        {--negative= : The status the edge answered WITH credentials, when the probe tested both halves}
        {--derived=* : A derived surface probed with no credentials, as PATH=STATUS}
        {--json : Machine-readable output of the stored verdict}';

    protected $description = 'Plan and record the private-asset containment self-test';

    /**
     * 🛑 Statuses that mean the request never reached the application's
     * decision: curl's 0 for no response, and an edge's 502 and 504 for an
     * application behind it that did not answer.
     *
     * Not 503, which §8.12.19's degraded binding sends deliberately as a
     * refusal.
     *
     * @var list<int>
     */
    private const array NOT_ANSWERED = [0, 502, 504];

    /**
     * 🛑 The statuses an access decision refuses with, and the only ones that
     * prove containment: 401, 403 and 404 (§8.12.23), a redirect to sign-in,
     * and 503 for a degraded binding (§8.12.19).
     *
     * Any other is unproven. A 500 from an application that could not start,
     * or a 429 from the penalty box, was recorded as a refusal, and the
     * stored pass outlived the fault while no access decision had been made
     * (RM-801, B25-12).
     *
     * @var list<int>
     */
    private const array REFUSALS = [302, 303, 307, 401, 403, 404, 503];

    /** Plan and record §8.12.22's private-asset containment self-test. */
    public function handle(Containment $containment): int
    {
        if ($this->option('plan')) {
            return $this->plan($containment);
        }

        if ($this->option('record')) {
            return $this->record($containment);
        }

        /* Neither flag: report what is known, which is what an operator wants. */
        $verdict = $containment->verdict();

        /*
         * 🛑 `--json` reports and does not probe, exactly as the human output
         * does. The fetching is `deploy/containment-self-test.sh`'s, for the
         * reason in this class's docblock — §8.3.9 denies the loopback address
         * the edge listens on — and a `--json` that quietly did its own request
         * would be a second egress path dressed as an output format.
         */
        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'state' => $containment->state(),
                'verdict' => $verdict,
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->line('state='.$containment->state());

        if ($verdict !== null) {
            $this->line('status='.$verdict['status']);
            $this->line('summary='.$verdict['summary']);
            $this->line('at='.$verdict['at']);
        }

        return self::SUCCESS;
    }

    private function plan(Containment $containment): int
    {
        $plan = $containment->plan();

        if ($plan === null) {
            /*
             * 🛑 Exit **zero** with `not_applicable`. An installation serving
             * only public documentation has nothing to probe, and a non-zero
             * exit here would make the boot script fail on a correct
             * installation — which is how a self-test gets commented out.
             */
            // RM-492: private documentation exists, and none of it is served where a probe could reach.
            $this->line('state='.($containment->state() === 'unprobeable' ? 'unprobeable' : 'not_applicable'));

            return self::SUCCESS;
        }

        $this->line('host='.$plan['host']);
        $this->line('path='.$plan['path']);

        // The same asset's derived surfaces, one line each (S1-11, S1-12).
        foreach ($plan['probes'] as $probe) {
            $this->line('probe='.$probe);
        }

        return self::SUCCESS;
    }

    private function record(Containment $containment): int
    {
        $status = $this->option('status');

        if (! is_string($status) || ! is_numeric($status)) {
            $this->error('--record needs a numeric --status');

            return self::FAILURE;
        }

        $code = (int) $status;
        $host = is_string($this->option('host')) ? $this->option('host') : null;

        /*
         * 🛑 §8.12.22's own sentence: "**fails on any 200**". Not "expects a
         * 404" — a 401 or a 403 does not serve the document either, and §8.12.23
         * permits both in narrow cases. What is forbidden is the bytes.
         */
        $passed = in_array($code, self::REFUSALS, true);

        /*
         * 🛑 And a request that got no answer from the application proves
         * nothing either way (C-06). This passed until then, so an
         * edge that was down recorded a pass — the script's own comment said
         * "an unreachable edge proves nothing and must not look green", and its
         * `--status=0` was read here as a refusal. The start-up probe makes it
         * likely rather than rare: it can run before the edge answers.
         */
        $answered = ! in_array($code, self::NOT_ANSWERED, true);

        $negative = $this->option('negative');
        $summary = match (true) {
            $passed => 'anonymous request refused with '.$code,
            $code === 200 => '🛑 a known-private asset served 200 with no credentials',
            default => '🛑 the anonymous request answered '.$code.', which no access decision sends, so nothing is proven',
        };

        if (! $answered) {
            $passed = false;
            $summary = '🛑 the edge did not answer the anonymous request ('.$code.'), so nothing is proven';
        }

        /*
         * 🛑 The derived surfaces, under the same rule. The cross-
         * reference map, the inventory and the provenance document of a
         * private version answered 200 while its pages were refused (S1-11,
         * S1-12), and a self-test that probed only the page passed through all
         * of it. A 200 on any of them fails the verdict however the page
         * answered, and so does a probe the edge did not answer: unreachable
         * proves nothing, as for the page.
         */
        $derived = $this->derived();

        if ($derived === null) {
            $this->error('--derived takes PATH=STATUS with a numeric status');

            return self::FAILURE;
        }

        foreach ($derived as [$path, $derivedStatus]) {
            if (! in_array($derivedStatus, self::REFUSALS, true)) {
                $passed = false;
                $summary = match (true) {
                    $derivedStatus === 200 => '🛑 a derived surface of a known-private asset served 200 with no credentials: '.$path,
                    in_array($derivedStatus, self::NOT_ANSWERED, true) => '🛑 the edge did not answer a derived surface: '.$path,
                    default => '🛑 a derived surface answered '.$derivedStatus.', which no access decision sends: '.$path,
                };

                break;
            }
        }

        if ($passed && $derived !== []) {
            $summary .= '; '.count($derived).' derived surfaces refused';
        }

        /*
         * 🛑 The negative control, the probe's other half. A probe that only ever
         * sees a refusal cannot tell containment
         * from a broken edge: an installation whose documentation host is
         * misconfigured refuses *everything*, and the positive half would pass
         * on it forever. So the script may also fetch the same asset **with**
         * a reader session, and a 200 there is what proves the refusal was a
         * decision rather than an outage.
         */
        if (is_string($negative) && is_numeric($negative)) {
            $credentialed = (int) $negative;

            if ($credentialed !== 200) {
                $passed = false;
                $summary = '🛑 the negative control failed: a credentialed read answered '
                    .$credentialed.', so the refusal proves nothing';
            } else {
                $summary .= '; credentialed read served 200';
            }
        }

        $containment->record($passed, $code, $summary, $host);

        $this->line('state='.($passed ? 'passed' : 'failed'));
        $this->line('summary='.$summary);

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The `--derived` results, as path and status pairs.
     *
     * Null when one is malformed. A verdict built from a result this command
     * could not read would pass on nothing, so the caller refuses to record
     * one.
     *
     * @return list<array{0: string, 1: int}>|null
     */
    private function derived(): ?array
    {
        /** @var array<int, string|null> $raw an array option, as the signature declares */
        $raw = $this->option('derived');
        $results = [];

        foreach ($raw as $value) {
            $separator = is_string($value) ? strrpos($value, '=') : false;

            if (! is_string($value) || $separator === false || $separator === 0) {
                return null;
            }

            $status = substr($value, $separator + 1);

            if (! ctype_digit($status)) {
                return null;
            }

            $results[] = [substr($value, 0, $separator), (int) $status];
        }

        return $results;
    }
}
