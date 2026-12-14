<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use Tests\TestCase;

/**
 * 🛑 §15.1's log inventory (ASVS 5.0.0 V16.1.1 and V16.2.3).
 *
 * V16.1.1 wants an inventory of what is logged: the events, the format, where
 * each goes, who may read it and how long it is kept. Phase 37's matrix found
 * that DocUp had every one of those facts and had never put them in one place
 * — retention was documented on the data-protection page, the structured
 * format was asserted by three test suites, and the four separate stores were
 * each described where they were built. An operator could not answer "what
 * does this installation log, and who can read it" from the documentation.
 *
 * 🛑 The second test is the one with teeth. The retention figures on the page
 * are read back out of the registry that enforces them, because a documented
 * retention period is a claim about what is deleted and when — and a page
 * saying 90 days while the registry says 400 is a compliance statement that
 * is false in the direction that matters.
 */
final class LogInventoryPageTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/operations.md';

    /**
     * Every store the application writes a log to is in the inventory.
     *
     * The five are asserted by the table they live in rather than by prose, so
     * a store added without a row fails rather than being described in a
     * paragraph somewhere and counted as documented. The fifth, Phase 40's
     * `security_events` (C-10), is the only store holding a raw address, which
     * is the strongest reason an operator needs to know it exists.
     */
    public function test_the_inventory_lists_every_configured_channel(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('## What gets logged, and where it goes', $page);

        // The five stores, by the name of the thing they are actually in.
        foreach ([
            'Application log',
            'Audit log',
            'Decision log',
            'Security event log',
            'Build log',
        ] as $store) {
            $this->assertStringContainsString('**'.$store.'**', $page, $store.' is not in the inventory');
        }

        foreach (['audit_events', 'access_decisions', 'security_events', 'build_steps'] as $table) {
            $this->assertStringContainsString('`'.$table.'`', $page, $table.' is not named');
        }

        /*
         * 🛑 The default channel's whole path, so "where does it go" has an
         * answer an operator can act on rather than "the log".
         */
        $this->assertSame('stack', config('logging.default'));
        // The shipped stack, read from the file an installation copies: phpunit.xml pins tests to `daily` alone.
        $this->assertMatchesRegularExpression('/^LOG_STACK=daily,stderr$/m', (string) file_get_contents(base_path('.env.example')));
        $this->assertStringContainsString('`stack` → `daily,stderr`', $page);
        $this->assertStringContainsString('standard error', $page);
        $this->assertStringNotContainsString('`stdout`', $page, 'RM-59: the page said stdout while the channel wrote one unrotated file');
    }

    /**
     * 🛑 Every retention figure on the page is the one the registry enforces.
     *
     * Read from configuration, never restated here: this test exists to fail
     * when a default moves and the page does not.
     */
    public function test_every_listed_retention_matches_the_registry(): void
    {
        $page = $this->page();

        $expected = [
            'application_logs' => 'DOCUP_LOG_RETENTION_DAYS',
            'audit_events' => 'DOCUP_AUDIT_RETENTION_DAYS',
            'access_decision_denials' => 'DOCUP_ACCESS_DECISION_RETENTION_DAYS',
            'security_events' => 'DOCUP_SECURITY_EVENT_RETENTION_DAYS',
            'build_logs' => 'DOCUP_BUILD_LOG_RETENTION_DAYS',
        ];

        foreach ($expected as $class => $key) {
            $days = (int) config('retention.classes.'.$class.'.default');

            $this->assertGreaterThan(0, $days, $class.' is no longer a retention class');
            $this->assertStringContainsString(
                $days.' days (`'.$key.'`)',
                $page,
                $class.' is kept for '.$days.' days and the page says otherwise',
            );
        }

        // The audit floor, which is the one figure an operator cannot lower.
        $this->assertSame(365, (int) config('retention.classes.audit_events.min'));
        $this->assertStringContainsString('never below 365', $page);

        // 🛑 And its mirror: §20.3's ceiling on raw addresses, the one figure
        // an operator cannot raise.
        $this->assertSame(30, (int) config('retention.classes.security_events.max'));
        $this->assertStringContainsString('`DOCUP_SECURITY_EVENT_RETENTION_DAYS`), at most 30', $page);

        // And the live source, so nobody treats the table as authoritative.
        $this->assertStringContainsString('docup:retention:report', $page);
    }

    /**
     * The format, and the invariant that keeps a secret out of all four
     * stores.
     */
    public function test_the_inventory_states_the_format_and_the_redactor(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('one line of JSON', $page);
        $this->assertStringContainsString('DOCUP_LOG_FORMAT', $page);
        $this->assertStringContainsString('redactor runs last', $page);
        $this->assertStringContainsString('X-Request-Id', $page);

        // 🛑 The claim the page makes about the configuration must be true of it.
        $this->assertSame('json', config('docup.logging.format'));
    }

    /**
     * 🛑 The page says plainly that DocUp ships nothing anywhere, and what
     * that leaves the operator to do.
     *
     * V16.4.3 is accepted as a compensating control in the ASVS matrix, and
     * the whole of that control is that the operator is told. An accepted
     * control whose text exists only in the matrix is not a control.
     */
    public function test_the_inventory_states_what_is_not_shipped(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('does not ship logs anywhere', $page);
        $this->assertStringContainsString('lives and dies with the host', $page);
        $this->assertStringContainsString('does not collect it', $page);

        // And the one thing solved in-product rather than deferred.
        $this->assertStringContainsString('audit:verify', $page);
    }

    /**
     * Every channel the inventory could have to describe carries the
     * redactor, which is what makes a four-row table sufficient.
     *
     * 🛑 Asserted here as well as in the architecture tests because this page
     * makes the claim: if a channel ever ships without the tap, the page is
     * wrong and not merely incomplete.
     */
    public function test_every_configured_channel_carries_the_redactor(): void
    {
        /** @var array<string, array<string, mixed>> $channels */
        $channels = config('logging.channels');

        foreach ($channels as $name => $channel) {
            if (($channel['driver'] ?? null) === 'stack' || $name === 'null') {
                continue;
            }

            $this->assertArrayHasKey(
                'tap',
                $channel,
                'the '.$name.' channel has no tap, so a secret written to it is not redacted',
            );
        }

    }

    private function page(): string
    {
        return (string) file_get_contents(base_path(self::PAGE));
    }
}
