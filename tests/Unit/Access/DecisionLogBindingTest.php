<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Access\AccessDecision;
use App\Access\AccessLeaf;
use App\Access\AccessReason;
use App\Access\DecisionLog;
use App\Access\PolicyRule;
use App\Access\Requirement;
use App\Auth\AccessLevel;
use App\Support\Uuid;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.22.2's binding id: which provider binding a decision row names
 * (D2-08).
 *
 * The question it has to answer is the one an investigator brings: "this
 * reader signed in — through which binding, and did the rule count it?" Each
 * case is one shape of that question.
 */
final class DecisionLogBindingTest extends TestCase
{
    private string $employees;

    private string $customers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employees = Uuid::toText(Uuid::v7());
        $this->customers = Uuid::toText(Uuid::v7());
    }

    /** An allow names the binding that admitted the reader: §8.12.25's "satisfied by binding X". */
    public function test_an_allow_names_the_binding_that_admitted_the_reader(): void
    {
        $rule = $this->rule(['any' => [
            ['leaf' => 'binding', 'driver' => 'oidc', 'binding_id' => $this->employees],
            ['leaf' => 'binding', 'driver' => 'saml', 'binding_id' => $this->customers],
        ]]);

        $this->assertSame(
            Uuid::toBytes($this->customers),
            DecisionLog::bindingId($this->allow($rule, AccessLeaf::Binding), [Uuid::toText(Uuid::v7()), $this->customers]),
            'the binding the rule counted, not merely the first the reader holds',
        );
    }

    /**
     * 🛑 "I signed in and was still refused": the denial names the binding the
     * reader came through, which the rule did not accept.
     */
    public function test_a_denial_names_the_binding_the_reader_came_through(): void
    {
        $rule = $this->rule(['leaf' => 'binding', 'driver' => 'oidc', 'binding_id' => $this->employees]);

        $this->assertSame(
            Uuid::toBytes($this->customers),
            DecisionLog::bindingId($this->denial($rule), [$this->customers]),
        );
    }

    /**
     * A binding the rule counted comes before the reader's first: a rule asking
     * for a binding and a network refuses a reader who has the binding, and the
     * row should say which binding was not enough.
     */
    public function test_a_denial_names_the_binding_the_rule_counted_first(): void
    {
        $rule = $this->rule(['all' => [
            ['leaf' => 'binding', 'driver' => 'oidc', 'binding_id' => $this->employees],
            ['leaf' => 'gate', 'driver' => 'ip_allowlist'],
        ]]);

        $this->assertSame(
            Uuid::toBytes($this->employees),
            DecisionLog::bindingId($this->denial($rule), [$this->customers, $this->employees]),
        );
    }

    /** An anonymous reader came through no binding, whatever the rule names. */
    public function test_an_anonymous_reader_names_no_binding(): void
    {
        $rule = $this->rule(['leaf' => 'binding', 'driver' => 'oidc', 'binding_id' => $this->employees]);

        $this->assertNull(DecisionLog::bindingId($this->denial($rule), []));
    }

    /**
     * An allow a share link satisfied names no binding, even for a reader who
     * also holds one: `satisfied_by` says what admitted them, and the binding
     * did not.
     */
    public function test_an_allow_by_a_share_link_names_no_binding(): void
    {
        $rule = $this->rule(['any' => [
            ['leaf' => 'binding', 'driver' => 'oidc', 'binding_id' => $this->employees],
            ['leaf' => 'share', 'driver' => 'shared_link'],
        ]]);

        $this->assertNull(DecisionLog::bindingId($this->allow($rule, AccessLeaf::Share), [$this->customers]));
    }

    /** @param  array<string, mixed>  $tree */
    private function rule(array $tree): PolicyRule
    {
        return new PolicyRule(
            id: Uuid::toText(Uuid::v7()),
            position: 1,
            label: 'readers',
            allow: true,
            requirement: Requirement::parse($tree),
        );
    }

    private function allow(PolicyRule $rule, AccessLeaf $satisfiedBy): AccessDecision
    {
        return new AccessDecision(
            allowed: true,
            reason: AccessReason::Allowed,
            status: 200,
            required: AccessLevel::Authenticated,
            established: AccessLevel::Authenticated,
            rule: $rule,
            satisfiedBy: $satisfiedBy,
        );
    }

    private function denial(PolicyRule $rule): AccessDecision
    {
        return new AccessDecision(
            allowed: false,
            reason: AccessReason::RequirementUnsatisfied,
            status: 404,
            required: AccessLevel::Authenticated,
            established: AccessLevel::Authenticated,
            rule: $rule,
        );
    }
}
