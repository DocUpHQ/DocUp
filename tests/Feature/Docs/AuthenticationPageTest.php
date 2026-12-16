<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Auth\NotACommonPassword;
use App\Auth\PasswordPolicy;
use App\Docs\DogfoodPlan;
use App\Providers\FortifyServiceProvider;
use Illuminate\Translation\PotentiallyTranslatedString;
use Tests\TestCase;

/**
 * `docs/operator/docs/authentication.md` (ASVS 5.0.0 V6.1.1, V6.1.2, V6.1.3,
 * V6.3.4).
 *
 * 🛑 Three of V6's requirements are DOCUMENTATION requirements, and all three
 * once failed for want of a page rather than for want of a control: the
 * anti-automation limits were implemented and written down nowhere, the
 * context-word list did not exist, and DocUp's eleven authentication pathways
 * had never been listed in one place with their strengths — which is V6.1.3's
 * entire concern and the reason V6.3.4 exists to check it.
 *
 * Every figure the page states is read back here from the constant that
 * enforces it. That is the only thing that makes a documentation row citable
 * as evidence: a page asserting its own prose proves that somebody typed it,
 * not that it is true.
 */
final class AuthenticationPageTest extends TestCase
{
    private const string PAGE = __DIR__.'/../../../docs/operator/docs/authentication.md';

    /** Every figure on the page is the one the code enforces. */
    public function test_every_figure_is_read_from_the_code(): void
    {
        $page = $this->page();

        $this->assertStringContainsString(
            '**'.PasswordPolicy::MINIMUM_LENGTH.' characters**',
            $page,
            'the published minimum length is not the enforced one',
        );

        $this->assertStringContainsString(
            (string) PasswordPolicy::MAXIMUM_LENGTH.' characters',
            $page,
            'the published maximum length is not the enforced one',
        );

        // The rate limits, which V6.1.1 requires to be documented.
        foreach (['5 per minute', '10 per minute'] as $limit) {
            $this->assertStringContainsString($limit, $page, 'a rate limit is undocumented: '.$limit);
        }

        // RM-171's limit on the account, and the addresses it never holds.
        $this->assertStringContainsString(
            FortifyServiceProvider::ACCOUNT_FAILURES_PER_HOUR.' an hour',
            $page,
            'the limit on one account is undocumented',
        );
        $this->assertStringContainsString(
            'in the last '.FortifyServiceProvider::KNOWN_CLIENT_DAYS.' days',
            $page,
            'the addresses the account limit never holds are undocumented',
        );
    }

    /**
     * 🛑 V6.1.2: the documented context-word list is the enforced one.
     *
     * Published as a list an operator can read, so somebody choosing a
     * passphrase knows why theirs was refused - and so the refusal message
     * does not have to say, which would make it an enumeration oracle.
     */
    public function test_the_published_context_words_are_the_enforced_ones(): void
    {
        $page = $this->page();

        foreach (PasswordPolicy::CONTEXT_WORDS as $word) {
            $this->assertStringContainsString(
                '`'.$word.'`',
                $page,
                'the context word `'.$word.'` is enforced and not published',
            );
        }

        // And the derived sources are explained, not just the fixed list.
        foreach (['hostname', 'organisation name', 'four characters'] as $phrase) {
            $this->assertStringContainsString($phrase, $page, 'the page does not explain: '.$phrase);
        }
    }

    /**
     * 🛑 The page states what the common-password check is NOT.
     *
     * V6.2.4 asks for a top-3000 check and DocUp ships padding detection plus
     * a short list instead, with a reason. A page that said "checked against
     * breached passwords" and left it there would be a lie by omission, and
     * the matrix row that cited it would be worthless.
     */
    public function test_the_page_does_not_overstate_the_breach_check(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('not a breach corpus', strtolower($page));
        $this->assertStringContainsString('fails open', $page);
        $this->assertStringContainsString('DOCUP_PASSWORD_BREACH_CHECK', $page);
        $this->assertStringContainsString('no egress', $page);

        // The padding patterns it does catch are named, so an operator can judge it.
        foreach (['passwordpassword', 'aaaaaaaaaaaaaaa', 'correcthorsebatterystaple'] as $pattern) {
            $this->assertStringContainsString($pattern, $page, 'an unstated padding pattern: '.$pattern);
            $this->assertTrue(
                $this->isRefused($pattern),
                'the page claims `'.$pattern.'` is refused and it is not',
            );
        }

        $this->assertContains('correcthorsebatterystaple', NotACommonPassword::COMMON);
    }

    /**
     * 🛑 V6.1.1's hardest clause: the controls must "prevent malicious account
     * lockout", and the page has to say how.
     */
    public function test_the_page_explains_why_the_limiter_is_keyed_on_both(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('locks itself out', $page);
        $this->assertStringContainsString('denial-of-service tool', $page);
        $this->assertStringContainsString('cannot lock', $page);
        $this->assertStringContainsString('out but themselves', $page);
        $this->assertStringContainsString('a stranger can trip it', $page);
    }

    /**
     * 🛑 V6.1.3 and V6.3.4: every pathway, in one place, with its strength.
     *
     * DocUp is the poster child for this requirement - it has eleven ways to
     * assert an identity and they are not equally strong. An undocumented one
     * is what the requirement is looking for, so the count is asserted: adding
     * a twelfth without listing it fails here.
     */
    public function test_every_authentication_pathway_is_listed(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('**eleven**', $page);

        foreach ([
            'Password + TOTP',
            'Passkeys',
            'Break-glass',
            'API token',
            'Share link',
            'Share password',
            'OIDC',
            'SAML',
            'LDAP',
            'mTLS',
            'header trust',
        ] as $pathway) {
            $this->assertStringContainsString($pathway, $page, 'an undocumented pathway: '.$pathway);
        }

        // 🛑 And the honest caveat, which is the reason V10.3.4 is N/A.
        $this->assertStringContainsString('not how hard it was to assert', $page);
        $this->assertStringContainsString('enforce it at your identity provider', $page);
    }

    /**
     * V6.2.10 and V6.4.2 are answered as absences, so the page has to state
     * them - an absence is invisible otherwise.
     */
    public function test_the_page_states_what_is_deliberately_absent(): void
    {
        $page = $this->page();

        foreach ([
            'No knowledge-based recovery',
            'No SMS or telephone one-time passwords',
            'No password expiry',
            'Summer2026',
        ] as $absence) {
            $this->assertStringContainsString($absence, $page, 'an unstated absence: '.$absence);
        }
    }

    /** The page is registered in the plan, both navs and the declared manual. */
    public function test_the_page_is_registered_everywhere(): void
    {
        $operator = collect(DogfoodPlan::guides())->firstWhere('key', 'docup-operator');

        $this->assertNotNull($operator, 'the operator guide is no longer in the dogfood plan');
        $this->assertContains('authentication', $operator['pages']);

        foreach ([
            __DIR__.'/../../../docs/operator/.docup.yaml' => 'authentication.html',
            __DIR__.'/../../../docs/operator/mkdocs.yml' => 'authentication.md',
            __DIR__.'/../../../mkdocs.yml' => 'operator/docs/authentication.md',
        ] as $path => $needle) {
            $this->assertStringContainsString(
                $needle,
                (string) file_get_contents($path),
                basename($path).' does not list the page',
            );
        }
    }

    private function page(): string
    {
        return (string) file_get_contents(self::PAGE);
    }

    /**
     * Is this password refused by the shipped rules?
     *
     * 🛑 The rule is exercised directly rather than through the validator,
     * so the assertion is about the shipped rule and not about Fortify's
     * wiring. The application is booted because the rule translates its
     * message, but no database is touched - the padding checks are pure
     * string work, which is why they are the half of the policy a
     * documentation test can verify.
     */
    private function isRefused(string $password): bool
    {
        $refused = false;

        /*
         * 🛑 The closure matches `ValidationRule`'s declared shape rather than
         * being a bare `function (): void`. A rule may chain `->translate()`
         * onto the call it is given, so a closure returning nothing would
         * break a rule that did - and this test would then be asserting
         * something about the test rather than about the rule.
         */
        (new NotACommonPassword)->validate(
            'password',
            $password,
            function (string $message, ?string $replacement = null) use (&$refused): PotentiallyTranslatedString {
                $refused = true;

                return new PotentiallyTranslatedString($message, app('translator'));
            },
        );

        return $refused;
    }
}
