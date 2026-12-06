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
     * 🛑 The consent row may not claim that nothing is recorded.
     *
     * It used to read "nothing is recorded unless window.X === true", and
     * {@see AnalyticsGate::decide()} never consults that signal
     * at all: it is enforced in the page chrome, so it governs the beacon and
     * nothing else. Search queries are written when a search answers and
     * broken links when a 404 happens — server-side, never through the
     * reader's browser, so neither can see the signal.
     *
     * An operator reading the old line would have told their regulator that
     * consent gated all measurement. This asserts the absence of that
     * sentence, not merely the presence of a better one, because the defect
     * was the claim rather than the omission.
     */
    public function test_the_consent_row_does_not_claim_that_nothing_is_recorded(): void
    {
        $report = $this->row('Analytics consent');

        $this->assertSame('pass', $report['status'], $report['detail']);
        $this->assertStringNotContainsString('nothing is recorded', $report['detail']);
        $this->assertStringContainsString('browser-sent', $report['detail']);
        $this->assertStringContainsString('Search queries', $report['detail']);
        $this->assertStringContainsString('docupAnalyticsConsent', $report['detail']);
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
