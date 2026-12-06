<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Analytics\AnalyticsGate;
use App\Analytics\DailySalt;
use App\Console\Commands\DoctorCommand;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Branding\AssetHostDoctorTest;
use Tests\TestCase;

/**
 * 🛑 §8.17's rows of `docup:doctor --json`, which is the command an operator
 * runs when they need a privacy answer to be true.
 *
 * {@see DoctorCommand} is not decoration here. An operator asked whether
 * consent gates their measurement, or whether salt rotation is working, reads
 * this output and believes it — so a check that reports PASS on a broken
 * installation is worse than no check at all. Both cases below were PASSING
 * and wrong until the review of this phase, and each is named for the false
 * reassurance it used to give.
 */
final class DoctorTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The memo is cross-request by design ({@see DailySalt::$memo}), so a
         * salt minted by an earlier test in this process would otherwise be
         * answered from memory and never counted here.
         */
        DailySalt::flushMemo();

        config()->set('analytics.enabled', true);
        config()->set('analytics.consent.mode', 'required');
        config()->set('analytics.consent.signal', 'docupAnalyticsConsent');
    }

    /**
     * 🛑 The case the count-based check called a PASS.
     *
     * The old check was `count() > 2`, reasoning that more than two salts is
     * more than today and yesterday. True — but a PASS asserts the converse,
     * and the converse is false. An installation whose scheduler stopped after
     * one busy day and whose traffic resumed a week later stores exactly two
     * rows: one old, one today's. Two is not more than two, so `doctor` said
     * rotation was working while that old day's rollups were still re-linkable
     * from a known address.
     *
     * Eight days, so the row is unambiguously past any purge window rather
     * than near a boundary.
     */
    public function test_a_salt_older_than_yesterday_warns_even_though_only_two_are_stored(): void
    {
        $salts = app(DailySalt::class);
        $stale = CarbonImmutable::now('UTC')->startOfDay()->subDays(8);

        /*
         * Inserted directly, because {@see DailySalt::for()} now REFUSES to
         * mint a salt for a past day — that guard is the fix for a separate
         * finding. The broken state this check exists to detect can therefore
         * only arrive from outside the minting path: a rotation that stopped,
         * a restored backup, a row that predates the guard. Writing it by hand
         * is the honest way to reproduce it.
         */
        DB::table('analytics_salts')->insert([
            'id' => Uuid::v7(),
            'day' => $stale->toDateString(),
            'salt' => random_bytes(DailySalt::BYTES),
            'created_at' => $stale,
        ]);

        $salts->for();

        $this->assertSame(2, $salts->count(), 'the scenario needs exactly the count that used to pass');

        $report = $this->row('Analytics salt rotation');

        $this->assertSame('warn', $report['status'], $report['detail']);
        $this->assertStringContainsString($stale->toDateString(), $report['detail']);
    }

    /**
     * Yesterday is permitted, and not as an oversight.
     *
     * The purge runs at 03:50 UTC, so between midnight and then yesterday's
     * salt is expected to still exist. Warning about it would fire on every
     * healthy installation for nearly four hours a day, and a check that cries
     * wolf daily is a check an operator learns to skip — which costs more than
     * the one real case it would have caught.
     */
    public function test_yesterdays_salt_is_not_a_warning_because_the_purge_runs_at_0350(): void
    {
        $salts = app(DailySalt::class);
        $yesterday = CarbonImmutable::now('UTC')->startOfDay()->subDay();

        /* Planted for the same reason as above: minting a past day is refused. */
        DB::table('analytics_salts')->insert([
            'id' => Uuid::v7(),
            'day' => $yesterday->toDateString(),
            'salt' => random_bytes(DailySalt::BYTES),
            'created_at' => $yesterday,
        ]);

        $salts->for();

        $report = $this->row('Analytics salt rotation');

        $this->assertSame('pass', $report['status'], $report['detail']);
    }

    /**
     * 🛑 The consent row must state the scope it governs, and the one thing it
     * does not.
     *
     * This row has been wrong twice, in opposite directions, and both are
     * asserted against here because both were sentences an operator would
     * have repeated to a regulator.
     *
     * It first read "nothing is recorded unless window.X === true" while
     * {@see AnalyticsGate::decide()} consulted no consent signal at all — an
     * over-claim. It was then corrected to describe that boundary honestly,
     * which left `required` governing two of three visitor-linked writes.
     * §8.17.1's scope was amended on 2026-12-06 and the behaviour changed to
     * match: every visitor-linked write needs a client assertion.
     *
     * So the row now has three obligations, and a failure of any of them is a
     * false compliance answer rather than a wording nit:
     *
     * 1. It does not claim that *nothing* is recorded — broken-link records
     *    are outside consent, deliberately.
     * 2. It names the search request, because a reader of this row needs to
     *    know the assertion travels on it.
     * 3. It says a search still answers, because the one thing an operator
     *    must not conclude is that enforcing consent withholds search results.
     */
    public function test_the_consent_row_states_what_required_governs(): void
    {
        $report = $this->row('Analytics consent');

        $this->assertSame('pass', $report['status'], $report['detail']);
        $this->assertStringNotContainsString('nothing is recorded', $report['detail']);
        $this->assertStringContainsString('every visitor-linked write', $report['detail']);
        $this->assertStringContainsString('search request', $report['detail']);
        $this->assertStringContainsString('still answers', $report['detail']);
        $this->assertStringContainsString('Broken-link', $report['detail']);
        $this->assertStringContainsString('docupAnalyticsConsent', $report['detail']);
    }

    /**
     * 🛑 The fourth wrong version of this row, caught in review before it
     * shipped: with no signal name configured, the row may not promise that
     * nothing records.
     *
     * The line read "unset — so nothing visitor-linked records", and the server
     * cannot promise that. It never reads the signal name at all: what the name
     * governs is `AddonsPayload`'s payload, so what is actually true is that
     * DocUp's own chrome asserts nothing and therefore no reader's browser
     * produces a visitor-linked event. A hand-made request is a separate matter
     * that `AnalyticsGate` documents at length.
     *
     * It is a case of its own rather than another assertion on the case above,
     * because this row's whole history is of sentences that were true of the
     * common path and false as stated — and that distinction only shows up when
     * the configuration is the degenerate one.
     */
    public function test_the_consent_row_does_not_over_claim_when_no_signal_is_configured(): void
    {
        config()->set('analytics.consent.signal', '');

        $report = $this->row('Analytics consent');

        $this->assertSame('pass', $report['status'], $report['detail']);
        $this->assertStringContainsString('unset', $report['detail']);
        $this->assertStringNotContainsString(
            'nothing visitor-linked records',
            $report['detail'],
            '🛑 the server does not read the signal name, so it cannot promise this',
        );
        $this->assertStringContainsString('chrome asserts nothing', $report['detail']);
    }

    /**
     * One named row of `docup:doctor --json`.
     *
     * 🛑 The JSON output and not the table, for the reason
     * {@see AssetHostDoctorTest} gives: the table
     * wraps its detail across lines, so a test matching wrapped text asserts
     * the terminal width as much as the finding.
     *
     * @return array{status: string, detail: string}
     */
    private function row(string $check): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{check?: string, status?: string, detail?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if (($result['check'] ?? null) === $check) {
                return [
                    'status' => (string) ($result['status'] ?? ''),
                    'detail' => (string) ($result['detail'] ?? ''),
                ];
            }
        }

        $this->fail('docup:doctor no longer reports on `'.$check.'`');
    }
}
