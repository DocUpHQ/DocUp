<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Models\Domain;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * 🛑 Does anything tell an operator that a serving domain has no HSTS?
 * (§8.10.19, ASVS 5.0.0 V3.4.1.)
 *
 * V3.4.1 asks for HSTS on every response with a max-age of at least a year.
 * §8.10.19 says HSTS MUST default to off, and that is the right default for
 * this product: a hostname an operator points at DocUp may also serve their
 * own application, and committing it to HTTPS-only for a year, on a product's
 * initiative, over paths the product has never seen, breaks sites DocUp is
 * not responsible for.
 *
 * Two defensible positions in direct conflict, which is what a conformance
 * matrix is for. The resolution is not to change the default and not to argue
 * the requirement away: it is that a deliberate default must be a VISIBLE
 * one. Before Phase 37 nothing in the product mentioned HSTS to an operator
 * at all - no doctor check, no report, no warning - so every installation
 * served custom domains with no HSTS, forever, and nobody would have found
 * out. That is what made the honest disposition "not met", rather than
 * "not met, with the gap reported".
 *
 * These tests are the reporting half. The matrix's compensating control for
 * V3.4.1 claims the gap is reported; this is what makes the claim true.
 */
final class HstsReportingTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * A serving custom domain with no policy is named, not counted.
     *
     * 🛑 The hostname is in the message because the hostname is the remedy's
     * argument. "3 domains have no HSTS" sends an operator to go and find a
     * list; naming them means the next thing they type is the fix.
     */
    public function test_a_serving_domain_without_a_policy_is_named(): void
    {
        $this->servingDomain('docs.acme.example', null);

        $result = $this->check('HSTS');

        $this->assertSame('warn', $result['status'], $result['detail']);
        $this->assertStringContainsString('docs.acme.example', $result['detail']);
        $this->assertStringContainsString('SPEC 8.10.19', $result['ref']);
    }

    /**
     * 🛑 A warning, never a failure, and the reason is in the check itself.
     *
     * Off is the shipped default, and a check that goes red on the shipped
     * default is a check operators learn to scroll past - at which point it
     * costs more than it finds, because it trains people to ignore the whole
     * report. The same reasoning governs the database transport check.
     */
    public function test_the_shipped_default_is_not_reported_as_a_failure(): void
    {
        $this->servingDomain('docs.globex.example', null);

        $this->assertNotSame('fail', $this->check('HSTS')['status']);
    }

    /** A domain that carries a policy is not reported. */
    public function test_a_domain_with_a_policy_is_not_named(): void
    {
        $this->servingDomain('docs.initech.example', 31_536_000);

        $result = $this->check('HSTS');

        $this->assertSame('pass', $result['status'], $result['detail']);
        $this->assertStringNotContainsString('docs.initech.example', $result['detail']);
    }

    /**
     * The detail says what the exposure actually is, and what it is not.
     *
     * 🛑 The honest statement is narrow: with the HTTPS redirect this phase
     * added, every request after the first is upgraded, so what is left
     * exposed is the FIRST visit over plaintext. An operator reading a
     * warning needs to know the size of the thing, or they will either
     * panic or ignore it.
     */
    public function test_the_warning_states_the_exposure_and_the_remedy(): void
    {
        $this->servingDomain('docs.umbrella.example', null);

        $detail = $this->check('HSTS')['detail'];

        $this->assertStringContainsString('first visit', $detail);
        $this->assertStringContainsString('max-age', $detail);
        $this->assertStringContainsString('includeSubDomains', $detail);
    }

    /** A verified, serving custom domain, with or without a policy. */
    private function servingDomain(string $host, ?int $maxAge): Domain
    {
        $organisation = Organisation::query()->firstOrCreate(
            ['slug' => 'hsts-reporting'],
            ['name' => 'HSTS Reporting'],
        );

        Domain::query()->withoutGlobalScopes()->where('host', $host)->delete();

        $domain = new Domain;
        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => Carbon::now(),
            'hsts_max_age' => $maxAge,
        ])->save();

        return $domain;
    }

    /**
     * One named row of `docup:doctor --json`.
     *
     * @return array{status: string, detail: string, ref: string}
     */
    private function check(string $name): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{check?: string, status?: string, detail?: string, ref?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if (($result['check'] ?? null) === $name) {
                return [
                    'status' => (string) ($result['status'] ?? ''),
                    'detail' => (string) ($result['detail'] ?? ''),
                    'ref' => (string) ($result['ref'] ?? ''),
                ];
            }
        }

        $this->fail('docup:doctor no longer reports on '.$name);
    }
}
