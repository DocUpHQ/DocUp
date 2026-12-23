<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use Tests\Arch\ArchitectureTest;
use Tests\Feature\Access\PolicyCorpusTest;
use Tests\Feature\Auth\TokenScopeTest;
use Tests\Feature\Cli\CliInventoryTest;
use Tests\Feature\Install\InstallationOwnerTest;
use Tests\Feature\Notifications\DigestAndBounceTest;
use Tests\Feature\Notifications\NotificationDispatchTest;
use Tests\Feature\Versions\VersionVisibilityTest;
use Tests\Feature\Webhooks\OutgoingWebhookTest;
use Tests\TestCase;

/**
 * 🛑 §9.4's corpus gate for Phase 33.
 *
 * §9.4 names *authorisation* among the security-critical phases, and the API
 * surface is where authorisation is reached with a **credential** rather than a
 * session — a long-lived one, held by a script, on a path with no human to
 * notice a wrong answer. §18.23's applied consequence therefore binds: the
 * phase does not merge without a corpus case **and** a mapped proof.
 *
 * Every case in the `api` category so far records a defect that existed in
 * committed code rather than an attack nobody fell for. That is not a
 * coincidence: the first thing this phase did was read the credential path it
 * was about to build on, and the thing it found was a column written at mint
 * and read by nothing.
 *
 * 🛑 The map is read through reflection and the corpus from disk, for the
 * reason {@see PolicyCorpusTest} documents: Larastan folds constant-array
 * lookups by literal keys to literal types, so `method_exists()` over a
 * constant map is an expression the analyser evaluates — and an assertion the
 * analyser can evaluate is one that cannot fail.
 */
final class ApiCorpusTest extends TestCase
{
    /**
     * Each Phase 33 corpus case and the test that proves it.
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private const array PROVEN_BY = [
        'api-001' => [TokenScopeTest::class, 'test_a_token_scoped_to_one_project_is_refused_on_another'],
        'api-002' => [TokenScopeTest::class, 'test_a_token_scoped_to_one_project_cannot_read_another_projects_build'],
        'api-003' => [TokenScopeTest::class, 'test_a_project_scoped_token_is_refused_every_broader_action'],
        'api-004' => [ResourceApiTest::class, 'test_a_mount_scoped_to_a_preview_version_is_refused_with_422'],
        'api-005' => [ResourceApiTest::class, 'test_another_tenants_resource_and_a_malformed_reference_are_both_404'],
        'api-006' => [ResourceApiTest::class, 'test_a_service_refusal_becomes_a_422_naming_its_identifier'],
        'api-007' => [VersionVisibilityTest::class, 'test_the_automation_action_bumps_it_too'],
        'api-008' => [VersionVisibilityTest::class, 'test_a_token_holding_only_project_update_is_refused'],
        'api-009' => [OutgoingWebhookTest::class, 'test_an_external_listener_verifies_the_signature_and_rejects_a_tampered_body'],
        'api-010' => [OutgoingWebhookTest::class, 'test_a_queued_delivery_survives_the_payload_encoder'],
        'api-011' => [OutgoingWebhookTest::class, 'test_a_rotation_keeps_the_previous_secret_verifying_until_the_overlap_closes'],
        'api-012' => [OutgoingWebhookTest::class, 'test_a_mail_only_event_cannot_be_subscribed_to'],
        'api-013' => [ResourceBreadthTest::class, 'test_a_team_that_owns_a_component_cannot_be_deleted'],
        'api-014' => [ResourceBreadthTest::class, 'test_a_user_with_no_role_in_the_organisation_cannot_be_added'],
        'api-015' => [BuildConfigApiTest::class, 'test_a_visibility_flip_without_the_value_is_refused'],
        'api-016' => [BuildConfigApiTest::class, 'test_a_name_the_sandbox_owns_is_refused'],
        'api-017' => [HeaderPolicyApiTest::class, 'test_a_value_carrying_a_newline_is_refused'],
        'api-018' => [HeaderPolicyApiTest::class, 'test_a_header_that_carries_a_serving_decision_is_refused'],
        'api-019' => [RedirectApiTest::class, 'test_a_target_the_organisation_has_not_proven_is_refused'],
        'api-020' => [TokenApiTest::class, 'test_a_narrow_credential_cannot_mint_a_capability_its_holder_holds'],
        'api-021' => [TokenApiTest::class, 'test_a_rotation_is_clamped_to_the_credential_that_asks'],
        'api-022' => [RateLimitTest::class, 'test_a_credentialed_caller_is_limited_per_token_and_not_as_anonymous'],
        'api-023' => [OpenApiTest::class, 'test_every_declared_response_is_validated_against_a_body_the_kernel_produced'],
        'api-024' => [ArchitectureTest::class, 'test_no_api_controller_builds_a_resource_body_by_hand'],
        'api-025' => [DashboardParityTest::class, 'test_every_capability_the_dashboard_reaches_is_reachable_through_the_api'],
        'api-026' => [ArchitectureTest::class, 'test_only_the_notification_dispatcher_sends_a_notification'],
        'api-027' => [ArchitectureTest::class, 'test_every_catalogue_event_has_a_producer'],
        'api-028' => [NotificationDispatchTest::class, 'test_an_event_about_one_person_cannot_be_dispatched_to_an_organisation'],
        'api-029' => [OutgoingWebhookTest::class, 'test_a_chat_shaped_endpoint_is_delivered_by_the_same_signed_path'],
        'api-030' => [DigestAndBounceTest::class, 'test_a_permanent_smtp_refusal_records_a_hard_bounce_and_does_not_escape'],
        'api-031' => [DigestAndBounceTest::class, 'test_an_unsubscribe_between_the_deferral_and_the_send_stops_the_digest'],
        'api-032' => [CliInventoryTest::class, 'test_every_read_command_offers_json'],
        'api-033' => [CliInventoryTest::class, 'test_an_absent_entry_has_not_quietly_landed'],
        'api-034' => [InstallationOwnerTest::class, 'test_the_installer_grants_the_role_to_the_account_it_creates'],
        'api-035' => [InstallationOwnerTest::class, 'test_the_installer_grants_the_role_to_the_account_it_creates'],
        'api-036' => [WebhookReaderViewTest::class, 'test_a_members_token_is_given_the_host_and_no_body'],
        'api-037' => [WebhookReaderViewTest::class, 'test_the_audit_log_shows_an_auditor_the_host_and_never_the_address'],
        // RM-772 (B71-2): api-010 recorded the defect as the outcome; this says what is required.
        'api-038' => [OutgoingWebhookTest::class, 'test_a_queued_delivery_survives_the_payload_encoder'],
    ];

    /**
     * The cases that record defects reaching a commit, which stay in the corpus.
     *
     * Rule 1 of the corpus README is append-only, and these are the cases a
     * tidy-up is most tempted by: they read like notes rather than attacks.
     * They are the opposite — the only cases here with evidence behind them.
     *
     * @var list<string>
     */
    private const array SHIPPED_DEFECTS = [
        /* Round one: the token scope written at mint and read by nothing. */
        'api-001', 'api-002', 'api-003',

        /*
         * Round two: §8.20.2's 422, which Phase 32 recorded as owed to this
         * phase with the risk stated — "the risk is that Phase 33 builds the
         * endpoint without the check". It would have.
         */
        'api-004',

        /*
         * Round three: §12.3's version visibility had no API surface at all,
         * and the one writer that existed was not bumping `authz_epoch` — so
         * a version made private stayed readable from the decision caches.
         */
        'api-007',

        /*
         * Round four, and the oldest defect this phase has found: a
         * queued job carrying a raw BINARY(16) key cannot be enqueued at
         * all on any driver that serialises. Shipped in Phase 11, invisible
         * because every trigger's test faked the queue.
         */
        'api-010',

        /*
         * Round five, and the broadest of them: FOUR notification senders,
         * each choosing its own recipients, none able to consult a
         * subscription, honour an unsubscribe or reach a digest — so
         * §8.18.4's preference centre was unreachable from four-fifths of the
         * mail this installation sends. Beside it, the governor's mail and its
         * webhook naming two different events for one fact, and a
         * `TransportException` from a dead mailbox able to fail a build.
         */
        'api-026', 'api-027', 'api-030',

        /*
         * Round six: five read commands with no machine-readable output, and
         * §8.19.7 asking for `--json` on every one of them since Phase 02.
         * Recorded here rather than as a near-miss because an operator
         * monitoring TLS expiry had to scrape a table the same requirement
         * says is free to change.
         */
        'api-032',

        /*
         * Round seven, and the oldest pair this phase has found: §8.1.8's
         * first-run wizard created a `users` row with no role, so nobody could
         * create the first organisation on a fresh installation — and hashed
         * it with `bcrypt()` under §8.12.16's `argon2id` driver, so the step
         * threw rather than skipping. Shipped in Phase 01, invisible for
         * thirty-two phases because every test that needed the role inserted
         * it directly.
         */
        'api-034', 'api-035',

        /*
         * Round eight (RM-326): the webhook reads took `organisation.view`
         * and answered every member's token with each endpoint's whole
         * address, which for a chat hook is the credential that posts to its
         * channel, and with every delivery's body.
         */
        'api-036',

        /*
         * RM-515: RM-326 closed the webhook reads and left the audit log,
         * whose `webhook.endpoint.created` rows held the whole address for
         * every auditor and every `audit.read` token.
         */
        'api-037',
    ];

    /**
     * 🛑 Every case has a live proof, and every proof covers a case.
     *
     * Both directions, because they fail differently: a case with no test is a
     * promise, and a proof mapped to no case is a case somebody will write
     * again from scratch.
     */
    public function test_every_case_has_a_live_proof(): void
    {
        $missing = [];

        foreach ($this->cases() as $case) {
            $proof = self::PROVEN_BY[$case['id']] ?? null;

            if ($proof === null) {
                $missing[] = $case['id'].' has no mapped proof';

                continue;
            }

            if (! $this->methodExists($proof[0], $proof[1])) {
                $missing[] = $case['id'].' names '.$proof[0].'::'.$proof[1].', which does not exist';
            }
        }

        $this->assertSame([], $missing, implode('; ', $missing));

        $ids = array_map(static fn (array $case): string => $case['id'], $this->cases());
        $orphans = array_values(array_diff(array_keys(self::PROVEN_BY), $ids));

        $this->assertSame(
            [],
            $orphans,
            'a proof mapped to no corpus case: '.implode(', ', $orphans),
        );
    }

    /**
     * 🛑 An `api` case may not say `reject`.
     *
     * Phase 00's cases predate every identifier in the product and the corpus
     * README exempts them. An `api` case is new, so vagueness would be a
     * choice — and a corpus of vague expectations passes against almost any
     * behaviour, which is the failure mode §18.23 describes. It matters more
     * here than elsewhere: the difference between 403 and 404 on this surface
     * *is* the requirement in two of these cases.
     */
    public function test_no_case_is_coarse(): void
    {
        $coarse = [];

        foreach ($this->cases() as $case) {
            if (in_array($case['expect'], ['reject', 'refuse', 'deny', 'error', 'fail'], true)) {
                $coarse[] = $case['id'];
            }
        }

        $this->assertSame(
            [],
            $coarse,
            'a Phase 33 case must name its outcome: '.implode(', ', $coarse),
        );
    }

    /**
     * 🛑 Every case names a section this phase owns.
     *
     * A case filed under `api` that defends §8.11 is a case in the wrong
     * category, which matters because the category is how a later phase finds
     * what it must not regress.
     *
     * §8.13.6 is permitted alongside §8.18 and §8.19 because the token family
     * is defined there and §8.19.2 only points at it: a case about token scope
     * that cited §8.19.2 would send a reader to the wrong paragraph.
     *
     * 🛑 Sections from earlier phases are permitted where §8.19.1's floor
     * built the **first write path** for the resource they govern, and the
     * list names them one at a time rather than widening to a prefix. A rule
     * nothing could violate because nothing could write the row is a rule
     * whose first real test is the endpoint that can — so a case about
     * §8.7.8's owning team belongs in the `api` category, where a later phase
     * touching the API will find it, while the note carries the section a
     * later phase touching §8.7 would grep for. A stray case defending a
     * section no Phase 33 endpoint reaches still fails this test.
     */
    public function test_every_case_defends_a_phase_33_section(): void
    {
        $permitted = [
            '8.13.6',
            '8.18.1', '8.18.2', '8.18.3', '8.18.4', '8.18.5',
            '8.19.1', '8.19.2', '8.19.4', '8.19.7',
            /* §8.20.2's 422, owed to this phase by Phase 32's amendment. */
            '8.20.2',
            /* §8.19.1's floor is the first write path for all of these. */
            '8.2.3', '8.5.12', '8.7.8', '8.7.25', '8.10.22', '8.11.2',
        ];

        $stray = [];

        foreach ($this->cases() as $case) {
            if (! in_array($case['defends'], $permitted, true)) {
                $stray[] = $case['id'].' defends '.$case['defends'];
            }
        }

        $this->assertSame([], $stray, implode('; ', $stray));
    }

    /** 🛑 The cases that record shipped defects stay in the corpus. */
    public function test_the_cases_recording_shipped_defects_are_present(): void
    {
        $ids = array_map(static fn (array $case): string => $case['id'], $this->cases());

        foreach (self::SHIPPED_DEFECTS as $id) {
            $this->assertContains(
                $id,
                $ids,
                $id.' records a defect that reached a commit; the corpus is append-only (§9.4)',
            );
        }
    }

    /**
     * The `api` cases, read from disk.
     *
     * @return list<array{id: string, category: string, defends: string, expect: string, note: string}>
     */
    private function cases(): array
    {
        /** @var array{cases: list<array<string, string>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/AbuseCorpus/corpus.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $cases = [];

        foreach ($corpus['cases'] as $case) {
            if (($case['category'] ?? null) !== 'api') {
                continue;
            }

            /** @var array{id: string, category: string, defends: string, expect: string, note: string} $case */
            $cases[] = $case;
        }

        $this->assertGreaterThanOrEqual(
            35,
            count($cases),
            'Phase 33 has thirty-five `api` cases across sixteen rounds; the corpus is append-only (§9.4)',
        );

        return $cases;
    }

    /** @param  class-string  $class */
    private function methodExists(string $class, string $method): bool
    {
        $names = array_map(
            static fn (\ReflectionMethod $reflected): string => $reflected->getName(),
            (new \ReflectionClass($class))->getMethods(),
        );

        return in_array($method, $names, true);
    }
}
