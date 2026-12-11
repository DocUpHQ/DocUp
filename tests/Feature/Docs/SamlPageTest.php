<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Auth\Providers\Saml\SamlRejection;
use Tests\TestCase;

/**
 * 🛑 §8.12.18's refusals, as an operator reading the audit log can look them up.
 *
 * `saml.md` says "Each failure has **its own** audit action, so a
 * misconfiguration and an attack do not look alike", then listed sixteen of the
 * twenty-three. The seven missing included `saml.subject_confirmation_invalid`,
 * the action Phase 40's Recipient check (L-03) refuses with, and
 * `saml.config_invalid`, the one an operator can fix alone. A table that
 * describes a closed vocabulary and shows part of it reads as complete, so the
 * test is an enumeration over {@see SamlRejection}, as `AccessPageTest` is
 * over `AccessReason`.
 */
final class SamlPageTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/saml.md';

    /**
     * Every action a SAML refusal is audited under has a row.
     *
     * Asserted against the enum, not a list here, because a list here would be
     * a second vocabulary that passes forever once somebody forgets it.
     */
    public function test_the_page_has_a_row_for_every_refusal(): void
    {
        $page = (string) file_get_contents(base_path(self::PAGE));

        foreach (SamlRejection::cases() as $rejection) {
            $this->assertStringContainsString(
                '| `'.$rejection->auditAction().'` |',
                $page,
                $rejection->auditAction().' is written to the audit log and saml.md does not explain it',
            );
        }
    }
}
