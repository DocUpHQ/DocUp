<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\DogfoodPlan;
use App\Operations\SealedRecord;
use Tests\TestCase;

/**
 * 🛑 §9.1.7's key policy and inventory (ASVS 5.0.0 V11.1.1 and V11.1.2).
 *
 * The page covers the three environment-held keys with what each protects
 * and what losing it costs, escrow, the rotation procedure, and the ten
 * sealed families a rotation pass covers. What it did not have, until the
 * ASVS matrix asked, is anything keeping it true.
 *
 * So the tests here are the two bindings that matter rather than a reading of
 * the prose: every key variable the page names is one the application reads,
 * and every sealed family the application has is one the page lists. A key
 * inventory that omits a family is the specific failure the page's own
 * tripwire paragraph describes — a rotation reports success, the operator
 * retires the old key, and those records are gone.
 */
final class KeysPageTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/keys.md';

    /**
     * The three environment-held keys, each with its purpose and its loss
     * consequence.
     *
     * 🛑 "What losing it costs" is the column that makes this an operator
     * document rather than a list of variable names, and it is the column a
     * tidy-up deletes.
     */
    public function test_the_page_documents_every_key(): void
    {
        $page = $this->page();

        foreach (['APP_KEY', 'APP_PREVIOUS_KEYS', 'DOCUP_AUDIT_KEY'] as $variable) {
            $this->assertStringContainsString(
                '`'.$variable.'`',
                $page,
                $variable.' is not in the key inventory',
            );
        }

        $this->assertStringContainsString('What losing it costs', $page);

        // 🛑 V11.1.2's "where keys can and cannot be used".
        $this->assertStringContainsString('the KEK every data key is wrapped under', $page);
        $this->assertStringContainsString('k_audit', $page);
    }

    /**
     * 🛑 The oversharing clause, which V11.1.1 states and which this
     * installation satisfies by construction rather than by procedure.
     *
     * The audit key is not derived from the application key, so one stolen
     * secret cannot both read the credentials and re-chain the log that
     * records the theft. The page has to say that, because an operator who
     * assumed one key could generate the other would escrow only one.
     */
    public function test_the_page_states_that_the_audit_key_is_independent(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('not** derived from `APP_KEY`', $page);
        $this->assertStringContainsString('re-chain the log that records', $page);
    }

    /**
     * 🛑 Every sealed family is in the rotation inventory.
     *
     * Asserted against the application's own credential kinds, so an eleventh
     * family fails this test as well as the CI tripwire the page describes.
     * Two mechanisms for one invariant is deliberate here: the cost of
     * missing it is unrecoverable data.
     */
    public function test_the_page_lists_every_sealed_family(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('All ten sealed families', $page);

        $this->assertCount(
            10,
            SealedRecord::cases(),
            'the number of sealed families has changed; the page says ten and a rotation that '
            .'misses one reports success',
        );

        /*
         * Read from the register rather than listed here, so an eleventh family
         * fails this test as well as the CI tripwire the page describes. Two
         * mechanisms for one invariant is deliberate: what it costs to miss
         * is unrecoverable data.
         */
        foreach (SealedRecord::cases() as $family) {
            $this->assertStringContainsString(
                '`'.$family->table().'`',
                $page,
                $family->table().' is sealed and is not in the rotation inventory',
            );

            $this->assertStringContainsString(
                $family->holds(),
                $page,
                $family->table().' is listed without saying what it holds',
            );
        }
    }

    /**
     * 🛑 RM-755 (§8.12.11): after a lost APP_KEY, the grant signing key is
     * replaced by running the rotation twice. The first run only publishes a
     * pending key and the lost one keeps signing, so an operator told to run
     * it once believed sign-in was restored while it still failed.
     */
    public function test_the_grant_key_remedy_says_to_run_the_rotation_twice(): void
    {
        $this->assertMatchesRegularExpression('/`docup:readers:rotate` twice/', $this->page());
        $this->assertStringContainsString('run it again', SealedRecord::GrantSigningKeys->reentry());
        $this->assertStringContainsString('--status', SealedRecord::GrantSigningKeys->reentry());
    }

    /**
     * The rotation path cannot read what it rotates, which is §9.1.7's
     * "rotate but never read" and the property that makes a security
     * administrator role possible at all.
     */
    public function test_the_page_states_that_rotation_produces_no_plaintext(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('no code path that produces a plaintext', $page);
        $this->assertStringContainsString('docup:keys:rotate', $page);

        // And what to do when a key is genuinely gone, which is the other
        // half of a lifecycle and the half nobody writes.
        $this->assertStringContainsString('When `APP_KEY` is genuinely gone', $page);
        $this->assertStringContainsString('When `DOCUP_AUDIT_KEY` is gone', $page);
    }

    /** Registered in all four places a page has to be declared. */
    public function test_the_page_is_registered_everywhere(): void
    {
        $this->assertFileExists(base_path(self::PAGE));

        $this->assertStringContainsString(
            'keys.html',
            (string) file_get_contents(base_path('docs/operator/.docup.yaml')),
        );
        $this->assertStringContainsString(
            'keys.md',
            (string) file_get_contents(base_path('docs/operator/mkdocs.yml')),
        );
        $this->assertStringContainsString(
            'operator/docs/keys.md',
            (string) file_get_contents(base_path('mkdocs.yml')),
        );
        $this->assertContains(self::PAGE, DogfoodPlan::sourcePages());
    }

    private function page(): string
    {
        return (string) file_get_contents(base_path(self::PAGE));
    }
}
