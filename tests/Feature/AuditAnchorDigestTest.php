<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\ActorType;
use App\Audit\AnchorDigest;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The independently stored anchor digest (§8.22.1), Phase 35's exit criterion
 * "the audit anchor verifies against an independently stored digest".
 *
 * 🛑 Why a second store at all, when §8.22.1 already signs the head: every
 * other check in `docup:audit:verify` reads the database and asks whether the
 * database is internally consistent. An attacker holding the database **and**
 * `k_audit` makes it consistent — they rewrite the events, re-chain the hashes
 * and re-sign the anchor with the real key, and the verifier finds nothing. The
 * append-only triggers refuse the APPLICATION; they do not refuse somebody who
 * can drop a trigger.
 *
 * A copy of each anchor written to storage the database server cannot reach is
 * the one artefact that attacker cannot reconcile. These tests are therefore
 * about DISAGREEMENT between two stores, not about either store's own validity.
 */
final class AuditAnchorDigestTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private string $digestPath;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Digest Fixture',
            'slug' => 'digest-'.bin2hex(random_bytes(4)),
        ]);

        /*
         * A real file, not a fake: the whole point of the digest is that it
         * lives outside the database, and a test double for the filesystem
         * would verify the comparison against a store that cannot be rewritten
         * behind the application's back — which is the thing being modelled.
         */
        $this->digestPath = storage_path('framework/anchor-digest-'.bin2hex(random_bytes(6)).'.jsonl');
        config()->set('docup.audit.anchor_digest', $this->digestPath);
    }

    protected function tearDown(): void
    {
        if (is_file($this->digestPath)) {
            unlink($this->digestPath);
        }

        Carbon::setTestNow();
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** Record events as though they happened on a day that is now finished. */
    private function recordYesterday(Organisation $organisation, int $count = 2): void
    {
        Carbon::setTestNow(now('UTC')->subDay()->setTime(10, 0));

        for ($i = 0; $i < $count; $i++) {
            Audit::record(
                action: 'project.created',
                actorType: ActorType::System,
                organisationId: $organisation->id,
            );
        }

        Carbon::setTestNow();
    }

    private function anchor(): int
    {
        return Artisan::call('docup:audit:anchor');
    }

    /** @return array{0: int, 1: string} */
    private function verify(): array
    {
        $exit = Artisan::call('docup:audit:verify');

        return [$exit, Artisan::output()];
    }

    /** @return list<string> the digest file's lines, header included */
    private function lines(): array
    {
        $lines = file($this->digestPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertNotFalse($lines, 'the digest file could not be read');

        return $lines;
    }

    /** @param  list<string>  $lines */
    private function rewrite(array $lines): void
    {
        file_put_contents($this->digestPath, implode(PHP_EOL, $lines).PHP_EOL);
    }

    public function test_an_anchor_run_records_the_head_in_both_stores(): void
    {
        $this->recordYesterday($this->organisation, 3);

        $this->assertSame(0, $this->anchor());

        $digest = app(AnchorDigest::class);
        $reference = bin2hex($this->organisation->id).':'.now('UTC')->subDay()->format('Y-m-d');

        $entries = $digest->entries();
        $stored = $digest->stored();

        $this->assertArrayHasKey($reference, $entries, 'the anchor run wrote no digest line');
        $this->assertArrayHasKey($reference, $stored, 'the anchor run wrote no database row');

        $this->assertSame($stored[$reference]['head'], $entries[$reference]['head']);
        $this->assertSame($stored[$reference]['signature'], $entries[$reference]['signature']);
        $this->assertSame(3, $entries[$reference]['sequence']);
        $this->assertSame(3, $entries[$reference]['events']);
    }

    /** The header line states what the file is, for whoever finds it in a backup. */
    public function test_the_file_opens_with_a_header_and_chains_each_line(): void
    {
        $this->recordYesterday($this->organisation);
        $this->anchor();

        $lines = $this->lines();

        $this->assertStringContainsString('docup_anchor_digest', $lines[0]);
        $this->assertSame([], app(AnchorDigest::class)->brokenLines());

        /** @var array<string, mixed> $second */
        $second = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(hash('sha256', $lines[0]), $second['prev']);
    }

    public function test_verify_reports_that_the_two_stores_agree(): void
    {
        $this->recordYesterday($this->organisation);
        $this->anchor();

        [$exit, $output] = $this->verify();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('agree with the independent digest', $output);
    }

    /**
     * 🛑 THE exit criterion, stated as a failure: when one store's head no
     * longer matches the other's, verification fails.
     *
     * Constructed by rewriting the digest line's head, because the database
     * side is unreachable from the application — `audit_anchors` refuses UPDATE
     * (AuditAnchorTest proves the application cannot even DELETE one), and that
     * refusal is the protection working rather than a gap in the test. The
     * comparison is symmetric: `hash_equals` of the two heads does not care
     * which store was rewritten, and the scenario it is built for is the other
     * direction — the database rewritten and re-signed while an off-box copy of
     * the digest still holds the original head.
     */
    public function test_verify_fails_when_the_two_stores_name_different_heads(): void
    {
        $this->recordYesterday($this->organisation);
        $this->anchor();

        $lines = $this->lines();
        $last = count($lines) - 1;

        /** @var array<string, mixed> $entry */
        $entry = json_decode($lines[$last], true, 512, JSON_THROW_ON_ERROR);
        $entry['head'] = bin2hex(random_bytes(32));
        $lines[$last] = (string) json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        // The LAST line, so the file's own prev-chain stays intact and the
        // head comparison is what catches it rather than the chain check.
        $this->rewrite(array_values($lines));

        $this->assertSame([], app(AnchorDigest::class)->brokenLines());

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, 'two stores naming different heads verified clean:'.PHP_EOL.$output);
        $this->assertStringContainsString('anchor disagrees with the digest', $output);
    }

    /**
     * 🛑 A digest an attacker can prune is a list, not evidence.
     *
     * Each line names the previous line's hash, so removing the line for the
     * day they edited leaves a file that agrees with the database everywhere it
     * still speaks — and fails here.
     */
    public function test_verify_fails_when_a_digest_line_is_removed(): void
    {
        $other = Organisation::query()->create([
            'name' => 'Second Chain',
            'slug' => 'digest-two-'.bin2hex(random_bytes(4)),
        ]);

        // Two chains, so the removed line has a successor whose `prev` no
        // longer matches. Removing the final line of a file is detectable only
        // against the database, which the next test covers.
        $this->recordYesterday($this->organisation);
        $this->recordYesterday($other);
        $this->anchor();

        $lines = $this->lines();
        $this->assertCount(3, $lines, 'expected a header and two anchors');

        unset($lines[1]);
        $this->rewrite(array_values($lines));

        $this->assertNotSame([], app(AnchorDigest::class)->brokenLines());

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, 'a pruned digest verified clean:'.PHP_EOL.$output);
        $this->assertStringContainsString('digest chain broken', $output);
    }

    /**
     * 🛑 RM-739 (§8.22.1): a second line for a day already anchored, even one
     * correctly chained to the file, is a broken line. The last line for a
     * key won, so appending one replaced that day's head and verify passed.
     */
    public function test_a_second_anchor_for_the_same_day_is_refused(): void
    {
        $this->recordYesterday($this->organisation);
        $this->anchor();

        $lines = $this->lines();
        /** @var array<string, mixed> $anchor */
        $anchor = json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);
        $anchor['head'] = str_repeat('f', 64);
        $anchor['prev'] = hash('sha256', (string) end($lines));
        $lines[] = (string) json_encode($anchor, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->rewrite($lines);

        $this->assertNotSame([], app(AnchorDigest::class)->brokenLines(), '🛑 a day anchored twice, differently, was accepted');

        [$exit, $output] = $this->verify();
        $this->assertSame(1, $exit, 'a re-anchored day verified clean:'.PHP_EOL.$output);
    }

    /**
     * An anchor the database holds and the digest does not.
     *
     * Ordinarily benign — it is what an installation that enabled the digest
     * yesterday looks like — and reported anyway, because the other thing it
     * looks like is an anchor inserted straight into the table.
     */
    public function test_verify_reports_an_anchor_that_is_not_in_the_digest(): void
    {
        $this->recordYesterday($this->organisation);
        $this->anchor();

        $head = random_bytes(32);
        $anchoredOn = now('UTC')->subDays(2)->format('Y-m-d');

        DB::insert(
            'INSERT INTO `audit_anchors`
                (`id`, `chain_key`, `anchored_on`, `head_hash`, `head_sequence`, `event_count`,
                 `signature`, `created_at`, `updated_at`)
             VALUES (UUID_TO_BIN(UUID()), ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))',
            [
                $this->organisation->id,
                $anchoredOn,
                $head,
                1,
                1,
                Audit::anchorSignature($head, $this->organisation->id, $anchoredOn, Audit::key()),
            ],
        );

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('anchor not in the digest', $output);
    }

    /**
     * 🛑 RM-519: a digest set up after anchoring began. The next anchor run
     * writes the earlier anchor into it, marked backfilled, and verify passes
     * with a note instead of failing until retention retires the anchor.
     */
    public function test_a_digest_set_up_later_is_caught_up_and_verify_notes_it(): void
    {
        $this->recordYesterday($this->organisation);
        config()->set('docup.audit.anchor_digest', null);
        $this->assertSame(0, $this->anchor());
        config()->set('docup.audit.anchor_digest', $this->digestPath);

        [$exit, $output] = $this->verify();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('anchor not in the digest', $output);

        $this->assertSame(0, $this->anchor(), 'the run that catches up must pass');
        $reference = bin2hex($this->organisation->id).':'.now('UTC')->subDay()->format('Y-m-d');
        $entry = app(AnchorDigest::class)->entries()[$reference] ?? null;
        $this->assertNotNull($entry, 'the earlier anchor was not written to the digest');
        $this->assertTrue($entry['backfilled']);
        $this->assertSame([], app(AnchorDigest::class)->brokenLines());

        [$exit, $output] = $this->verify();
        $this->assertSame(0, $exit, '🛑 a second run in one process reported the first run\'s findings:'.PHP_EOL.$output);
        $this->assertStringContainsString('written to the digest late', $output);
    }

    /**
     * 🛑 RM-518: a digest that cannot be written stops no chain being
     * anchored; the run fails at the end, and the next good run fills the
     * gap rather than skipping the day as already anchored.
     */
    public function test_an_unwritable_digest_still_anchors_every_chain_and_a_later_run_fills_the_gap(): void
    {
        $other = Organisation::query()->create(['name' => 'Second', 'slug' => 'second-'.bin2hex(random_bytes(4))]);
        $this->recordYesterday($this->organisation);
        $this->recordYesterday($other);

        // A path whose folder is a file: no user can create it.
        file_put_contents($this->digestPath, 'not a folder');
        config()->set('docup.audit.anchor_digest', $this->digestPath.'/anchors.jsonl');

        $this->assertSame(1, $this->anchor(), 'a digest that cannot be written must fail the run');
        $day = now('UTC')->subDay()->format('Y-m-d');
        foreach ([$this->organisation, $other] as $organisation) {
            $this->assertNotNull(
                DB::selectOne('SELECT 1 AS present FROM `audit_anchors` WHERE `chain_key` = ? AND `anchored_on` = ?', [$organisation->id, $day]),
                '🛑 a broken digest left a chain unanchored',
            );
        }

        unlink($this->digestPath);
        config()->set('docup.audit.anchor_digest', $this->digestPath);

        $this->assertSame(0, $this->anchor());
        $entries = app(AnchorDigest::class)->entries();
        $this->assertArrayHasKey(bin2hex($this->organisation->id).':'.$day, $entries);
        $this->assertArrayHasKey(bin2hex($other->id).':'.$day, $entries);

        [$exit, $output] = $this->verify();
        $this->assertSame(0, $exit, $output);
    }

    /**
     * 🛑 The direction that means an anchor was DELETED.
     *
     * `audit_anchors` refuses DELETE for the application, and does not refuse
     * somebody who can drop the trigger. The digest is what notices.
     */
    public function test_verify_reports_a_digest_line_with_no_anchor(): void
    {
        $this->recordYesterday($this->organisation);
        $this->anchor();

        app(AnchorDigest::class)->append(
            chainKey: $this->organisation->id,
            anchoredOn: now('UTC')->subDays(3)->format('Y-m-d'),
            headHash: random_bytes(32),
            headSequence: 1,
            eventCount: 1,
            signature: random_bytes(32),
        );

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, 'a deleted anchor went unreported:'.PHP_EOL.$output);
        $this->assertStringContainsString('anchor missing from the database', $output);
    }

    /**
     * No digest configured is a NOTE, not an error — and it is said out loud.
     *
     * An operator reading "the chain verifies" is entitled to know whether that
     * means the database agrees with an independent store, or only with itself.
     */
    public function test_an_unconfigured_digest_verifies_and_says_so(): void
    {
        config()->set('docup.audit.anchor_digest', null);

        $this->recordYesterday($this->organisation);
        $this->anchor();

        [$exit, $output] = $this->verify();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('no independent digest', $output);
        $this->assertFileDoesNotExist($this->digestPath);
    }

    public function test_doctor_passes_when_the_digest_is_written(): void
    {
        $this->recordYesterday($this->organisation);
        $this->anchor();

        $finding = $this->doctorFinding();

        $this->assertSame('pass', $finding['status']);
        $this->assertStringContainsString('recorded independently', $finding['detail']);
    }

    /**
     * An installation with no independent store is told so by `doctor`, as a
     * warning: the chain still verifies, it just cannot prove it was not
     * rewritten wholesale. A failure here would refuse to run the single-host
     * install most operators begin with.
     *
     * Its own test rather than a second `doctor` call in the one above:
     * `Illuminate\Console\Application` caches command instances, so a second
     * in-process run appends to the first run's `$results`.
     */
    public function test_doctor_warns_when_no_digest_is_configured(): void
    {
        config()->set('docup.audit.anchor_digest', null);

        $finding = $this->doctorFinding();

        $this->assertSame('warn', $finding['status']);
        $this->assertStringContainsString('DOCUP_AUDIT_ANCHOR_DIGEST is not set', $finding['detail']);
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function doctorFinding(): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if ($result['check'] === 'Audit anchor digest') {
                return $result;
            }
        }

        $this->fail('docup:doctor reported no anchor-digest finding');
    }
}
