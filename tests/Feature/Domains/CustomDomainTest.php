<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Artifacts\Publisher;
use App\Audit\Exceptions\AuditKeyMissing;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Domains\AgreeingResolvers;
use App\Domains\Challenge;
use App\Domains\DnsInstructions;
use App\Domains\DomainLedger;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Domains\HstsPolicy;
use App\Domains\Reverification;
use App\Models\Build;
use App\Models\Domain;
use App\Models\DomainEvent;
use App\Models\DomainMount;
use App\Models\DomainTombstone;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Notifications\CatalogueNotification;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Support\Uuid;
use App\Tls\PermittedHosts;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\Support\FakeDnsRecords;
use Tests\TestCase;

/**
 * 🛑 Phase 18's exit criteria.
 *
 * > "Add two domains, see the exact CNAME and TXT records, watch validation
 * > fail without the record and pass with it, then see **both serve 200**
 * > while the default subdomain also serves 200 and exactly one
 * > `rel=canonical` is emitted. Releasing a domain makes it unclaimable by
 * > another organisation until the tombstone expires, and reclaimable by the
 * > original owner only with a fresh token. A squatter's pending claim
 * > provably does **not** block the legitimate owner. 🛑 `includeSubDomains`
 * > on a shared apex is a validation error."
 *
 * The DNS is faked and nothing else is: the resolvers answer from a script
 * because §8.10.6 wants two of them to agree and no test can arrange real
 * disagreement, but the records checked are the ones
 * {@see DnsInstructions} printed, the verification is the real one, and the
 * three hostnames are served through the real route table.
 */
final class CustomDomainTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private Domains $domains;

    private string $subdomain;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-p18-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Hosted Co',
            'slug' => 'hosted-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $slug = 'manual-'.bin2hex(random_bytes(3));
        $this->subdomain = $slug.'.'.$this->docsApex();

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Manual',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->domains = new Domains;
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------- exit criterion 1

    /**
     * 🛑 Two domains, the exact records, a failing check, a passing one, and
     * three hostnames serving 200 with exactly one `rel=canonical`.
     */
    public function test_two_verified_domains_and_the_default_subdomain_all_serve(): void
    {
        $this->publishTheDefaultSubdomain();

        $first = $this->domains->add($this->organisation->id, 'docs.acme.example');
        $second = $this->domains->add($this->organisation->id, 'manual.acme.example');

        /*
         * 🛑 "see the exact CNAME and TXT records". The test reads them from
         * the instructions rather than restating them, so a change to either
         * that did not change the other fails here — which is the only way
         * "the records we showed are the records we check" can be asserted
         * rather than hoped for.
         */
        $instructions = DnsInstructions::for($first, $this->docsApex());

        $this->assertFalse($instructions->isApex);
        $this->assertSame('CNAME', $instructions->records[0]['type']);
        $this->assertSame('docs.acme.example', $instructions->records[0]['name']);
        $this->assertSame(
            Challenge::cnameTarget(Uuid::toBytes($first->id), $this->docsApex()),
            $instructions->records[0]['value'],
        );
        $this->assertSame('TXT', $instructions->alternatives[0]['type']);
        $this->assertSame('_docup-challenge.docs.acme.example', $instructions->alternatives[0]['name']);
        $this->assertSame($first->verification_token, $instructions->alternatives[0]['value']);

        // 🛑 "watch validation fail without the record"
        try {
            $this->domains->prove($first, $this->verifierSeeing([]));
            $this->fail('verification passed with no record published');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::ProofMissing, $refused->rejection);
        }

        $this->assertSame('pending', $this->refreshed($first)->state);

        // 🛑 "and pass with it" — publishing exactly what was printed.
        $this->domains->prove($first, $this->verifierSeeingInstructions($first));
        $this->domains->prove($second, $this->verifierSeeingInstructions($second, useTxt: true));

        $this->assertSame('active', $this->refreshed($first)->state);
        $this->assertSame('cname', $this->refreshed($first)->verification_method);
        $this->assertSame('dns_txt', $this->refreshed($second)->verification_method);

        $this->domains->mount($first, $this->project);
        $this->domains->mount($second, $this->project);

        Cache::flush();

        // 🛑 "then see both serve 200 while the default subdomain also serves 200"
        foreach ([$this->subdomain, 'docs.acme.example', 'manual.acme.example'] as $host) {
            $this->getExactly("http://{$host}/en/v1/index.html")->assertOk();
        }

        /*
         * 🛑 "exactly one `rel=canonical` is emitted", and it points at the
         * canonical mount from every one of the three hosts. §8.10.2 makes
         * every verified domain answer 200 rather than redirect, so this
         * header is the only thing stopping three hostnames looking like
         * three copies of one site.
         */
        foreach ([$this->subdomain, 'docs.acme.example', 'manual.acme.example'] as $host) {
            $link = (string) $this->getExactly("http://{$host}/en/v1/index.html")->headers->get('Link');

            $this->assertSame(
                1,
                substr_count($link, 'rel="canonical"'),
                $host.' emitted '.substr_count($link, 'rel="canonical"').' canonical links',
            );

            $this->assertStringContainsString(
                '<https://'.$this->subdomain.'/en/v1/index.html>; rel="canonical"',
                $link,
                $host.' must point at the default subdomain, which is the canonical mount',
            );
        }

        // §8.10.2's derived indexability: the aliases are noindex, the
        // canonical mount is not.
        $this->assertNull($this->getExactly("http://{$this->subdomain}/en/v1/index.html")->headers->get('X-Robots-Tag'));
        $this->assertSame('noindex', $this->getExactly('http://docs.acme.example/en/v1/index.html')->headers->get('X-Robots-Tag'));
    }

    /** 🛑 §8.10.4: an unverified host serves nothing, mounted or not. */
    /**
     * 🛑 RM-45 (B-22, §8.8.10): the domains-per-project quota exists and is
     * counted in hostnames, not mounts.
     */
    public function test_the_domains_per_project_quota_refuses_one_hostname_more(): void
    {
        $first = $this->domains->add($this->organisation->id, 'docs.acme.example');
        $second = $this->domains->add($this->organisation->id, 'manual.acme.example');
        $third = $this->domains->add($this->organisation->id, 'guide.acme.example');

        $already = DomainMount::query()->withoutGlobalScopes()
            ->where('project_id', $this->project->id)->distinct()->count('domain_id');
        config()->set('artifacts.quotas.domains_per_project', $already + 2);

        $this->domains->mount($first, $this->project);
        // A second prefix on a hostname the project is already on is not a new
        // domain, so the next hostname still fits.
        $this->domains->mount($first, $this->project, pathPrefix: 'v2');
        $this->domains->mount($second, $this->project, pathPrefix: 'manual');

        try {
            $this->domains->mount($third, $this->project, pathPrefix: 'guide');
            $this->fail('a hostname past the quota was mounted');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::QuotaExceeded, $refused->rejection);
            $this->assertSame('domain.quota_exceeded', $refused->identifier());
        }

        // The control: with no quota configured, the same mount succeeds.
        config()->set('artifacts.quotas.domains_per_project', null);
        $this->domains->mount($third, $this->project, pathPrefix: 'guide');
        $this->assertSame(1, DomainMount::query()->where('domain_id', $third->id)->count());
    }

    public function test_an_unverified_host_serves_nothing(): void
    {
        $this->publishTheDefaultSubdomain();

        $pending = $this->domains->add($this->organisation->id, 'docs.acme.example');
        $this->domains->mount($pending, $this->project);

        Cache::flush();

        $this->getExactly('http://docs.acme.example/en/v1/index.html')->assertNotFound();
    }

    /** And a suspended one stops, which is the other half of §8.10.6. */
    public function test_a_suspended_host_stops_serving(): void
    {
        $this->publishTheDefaultSubdomain();

        $domain = $this->verifiedDomain('docs.acme.example');
        $this->domains->mount($domain, $this->project);

        Cache::flush();
        $this->getExactly('http://docs.acme.example/en/v1/index.html')->assertOk();

        $domain->forceFill(['state' => 'suspended', 'suspended_at' => now()])->save();
        Cache::flush();

        $this->getExactly('http://docs.acme.example/en/v1/index.html')->assertNotFound();
    }

    // ------------------------------------------------------- exit criterion 2

    /**
     * 🛑 "Releasing a domain makes it unclaimable by another organisation
     * until the tombstone expires, and reclaimable by the original owner
     * only with a fresh token."
     */
    public function test_a_released_domain_is_tombstoned_and_reclaimable_only_by_its_owner(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');
        $originalToken = (string) $domain->verification_token;

        $tombstone = $this->domains->release($domain);
        $this->assertNotNull($tombstone, 'a proved hostname is tombstoned');

        $this->assertSame(
            DomainTombstone::DAYS,
            (int) round($tombstone->released_at?->diffInDays($tombstone->expires_at) ?? 0),
        );

        // 🛑 Another organisation cannot take it.
        $squatter = $this->otherOrganisation();

        try {
            $this->domains->add($squatter->id, 'docs.acme.example');
            $this->fail('a tombstoned hostname was claimed by another organisation');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::Tombstoned, $refused->rejection);
        }

        // 🛑 The original owner can, and gets a **fresh** token.
        $reclaimed = $this->domains->reclaim($this->organisation->id, 'docs.acme.example');

        $this->assertNotSame($originalToken, $reclaimed->verification_token);
        $this->assertSame('pending', $reclaimed->state, 'a reclaim proves control again');

        $this->assertSame(
            0,
            DomainTombstone::query()->where('host', 'docs.acme.example')->count(),
            'the tombstone is consumed by the reclaim',
        );
    }

    /**
     * 🛑 RM-593 (§8.10.9): a hostname released, added again and released
     * again on the same day is tombstoned once. add() kept the owner's
     * tombstone, so the second release broke the unique index: a 500, which
     * also failed deleting the project or organisation that held it.
     */
    /**
     * 🛑 RM-681 (§8.10.6, §20.3): releasing a hostname keeps the record of its
     * ownership checks, by host, for their 400 days. The domain row went at
     * once and took every check with it by cascade.
     */
    public function test_a_released_hostnames_ownership_checks_are_kept(): void
    {
        $domain = $this->verifiedDomain('evidence.acme.example');
        $checks = DB::table('domain_verification_events')->where('domain_id', $domain->id)->count();
        $this->assertGreaterThan(0, $checks, 'proving the hostname recorded no check, so this proves nothing');

        $this->domains->release($domain);

        $kept = DB::table('domain_verification_events')->where('host', 'evidence.acme.example')->get();
        $this->assertCount($checks, $kept, '🛑 releasing the hostname deleted the evidence of who proved it');
        $this->assertNull($kept->first()?->domain_id);
    }

    public function test_a_host_released_added_and_released_again_is_tombstoned_once(): void
    {
        $this->domains->release($this->verifiedDomain('docs.acme.example'));

        $again = $this->domains->add($this->organisation->id, 'docs.acme.example');
        $this->assertSame(0, DomainTombstone::query()->where('host', 'docs.acme.example')->count(), 'adding it again uses up the owner\'s tombstone');

        $again = $this->domains->prove($again, $this->verifierSeeingInstructions($again));
        $this->assertNotNull($this->domains->release($again));
        $this->assertSame(1, DomainTombstone::query()->where('host', 'docs.acme.example')->count());
    }

    /**
     * 🛑 The quarantine outlives the organisation. The purge removes it at 30
     * days, and the tombstone's key cascaded, so the hostname came free 60
     * days early (RM-782, B35-6).
     */
    public function test_a_tombstone_outlives_its_purged_organisation(): void
    {
        $gone = $this->otherOrganisation();

        $tombstone = new DomainTombstone;
        $tombstone->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $gone->id,
            'host' => 'docs.gone.example',
            'released_at' => now()->subDays(30),
            'expires_at' => now()->addDays(60),
        ])->save();

        DB::table('organisations')->where('id', $gone->id)->delete();

        $kept = DomainTombstone::query()->whereKey($tombstone->id)->first();
        $this->assertNotNull($kept, 'the purge took the tombstone with it');
        $this->assertNull($kept->organisation_id, 'nobody may reclaim it now');

        try {
            $this->domains->add($this->organisation->id, 'docs.gone.example');
            $this->fail('a quarantined hostname was claimed once its owner was purged');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::Tombstoned, $refused->rejection);
        }
    }

    /** Once the tombstone lapses, anybody may claim the hostname. */
    public function test_a_lapsed_tombstone_releases_the_hostname(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');
        $tombstone = $this->domains->release($domain);
        $this->assertNotNull($tombstone, 'a proved hostname is tombstoned');

        $tombstone->forceFill(['expires_at' => now()->subDay()])->save();

        $squatter = $this->otherOrganisation();
        $taken = $this->domains->add($squatter->id, 'docs.acme.example');

        $this->assertSame($squatter->id, $taken->organisation_id);
    }

    // ------------------------------------------------------- exit criterion 3

    /**
     * 🛑 "A squatter's pending claim provably does **not** block the
     * legitimate owner."
     *
     * This is §8.10.5's whole reason for the generated column: "An
     * unconditional unique index lets a squatter's pending row block the
     * legitimate owner." The squatter here does everything an attacker can
     * do without controlling the DNS — adds the row, and waits.
     */
    public function test_a_squatters_pending_claim_does_not_block_the_owner(): void
    {
        $squatter = $this->otherOrganisation();

        $pending = $this->domains->add($squatter->id, 'docs.acme.example');

        $this->assertSame('pending', $pending->state);
        $this->assertNull(
            DB::table('domains')->where('id', $pending->id)->value('claimed_host'),
            'an unproven row contributes nothing to the uniqueness index',
        );

        // 🛑 The owner adds and proves the same hostname, unobstructed.
        $owned = $this->domains->add($this->organisation->id, 'docs.acme.example');
        $this->domains->prove($owned, $this->verifierSeeingInstructions($owned));

        $this->assertSame('active', $this->refreshed($owned)->state);

        // And now the squatter's own proof cannot land, because the index
        // holds exactly one proven claim.
        try {
            $this->domains->prove($pending->refresh(), $this->verifierSeeingInstructions($pending));
            $this->fail('two organisations proved one hostname');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::HostClaimed, $refused->rejection);
        }
    }

    /**
     * 🛑 §8.10.4's parent claim excludes other organisations from everything
     * under it.
     */
    public function test_a_proven_parent_claim_excludes_other_organisations(): void
    {
        $claim = $this->domains->claimParent($this->organisation->id, 'acme.example');

        $this->domains->proveParent($claim, $this->verifierSeeing([
            '_docup-challenge.acme.example' => [$claim->token],
        ]));

        $squatter = $this->otherOrganisation();

        try {
            $this->domains->add($squatter->id, 'docs.acme.example');
            $this->fail('another organisation bound a host under a proven parent claim');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::ParentClaimed, $refused->rejection);
        }

        /*
         * 🛑 And the claimant's own hosts bind with **no further proof**,
         * which is the other half of §8.10.4 and the reason the mechanism
         * exists at all.
         */
        $bound = $this->domains->add($this->organisation->id, 'docs.acme.example');
        $this->domains->prove($bound, $this->verifierSeeing([]));

        $this->assertSame('active', $this->refreshed($bound)->state);
        $this->assertSame('parent_claim', $this->refreshed($bound)->verification_method);
    }

    /**
     * 🛑 A parent claim nested in another organisation's proven claim is
     * refused, in either order, and at proof as well as at claim. Both were
     * proven, and each then refused the other's hosts beneath the inner one
     * for good (RM-798, B17-17).
     */
    public function test_a_parent_claim_nested_in_another_organisations_is_refused_in_either_order(): void
    {
        $other = $this->otherOrganisation();
        $outerApex = 'corp-'.bin2hex(random_bytes(3)).'.example';

        $outer = $this->domains->claimParent($this->organisation->id, $outerApex);
        $this->domains->proveParent($outer, $this->verifierSeeing(['_docup-challenge.'.$outerApex => [$outer->token]]));

        $this->assertParentClaimRefused(fn () => $this->domains->claimParent($other->id, 'eng.'.$outerApex), 'inside');

        // The other order: the inner claim was proven first.
        $innerApex = 'eng.group-'.bin2hex(random_bytes(3)).'.example';
        $inner = $this->domains->claimParent($other->id, $innerApex);
        $this->domains->proveParent($inner, $this->verifierSeeing(['_docup-challenge.'.$innerApex => [$inner->token]]));

        $this->assertParentClaimRefused(fn () => $this->domains->claimParent($this->organisation->id, substr($innerApex, 4)), 'around');

        // And at proof: a claim made before the other organisation's proof.
        $laterApex = 'late-'.bin2hex(random_bytes(3)).'.example';
        $early = $this->domains->claimParent($this->organisation->id, $laterApex);
        $nested = $this->domains->claimParent($other->id, 'eng.'.$laterApex);
        $this->domains->proveParent($nested, $this->verifierSeeing(['_docup-challenge.eng.'.$laterApex => [$nested->token]]));

        $this->assertParentClaimRefused(fn () => $this->domains->proveParent($early, $this->verifierSeeing([
            '_docup-challenge.'.$laterApex => [$early->token],
        ])), 'at proof');
    }

    private function assertParentClaimRefused(\Closure $attempt, string $case): void
    {
        try {
            $attempt();
            $this->fail('a nested parent claim was accepted: '.$case);
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::ParentClaimed, $refused->rejection, $case);
        }
    }

    /**
     * 🛑 RM-592 (§8.10.4): a parent claim is re-checked, and one whose record
     * has been gone for longer than a domain's grace is revoked, so its hosts
     * must prove themselves and another organisation may claim the apex. It
     * was proven once and outlived the domain's ownership for good.
     */
    public function test_a_parent_claim_whose_record_is_withdrawn_is_revoked(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $claim = $this->domains->claimParent($this->organisation->id, 'acme.example');
        $this->domains->proveParent($claim, $this->verifierSeeing(['_docup-challenge.acme.example' => [$claim->token]]));

        $withdrawn = new Reverification($this->verifierSeeing([]));

        // Inside the grace: checked, and still standing.
        $this->travelTo(Carbon::parse('2026-12-03 10:00:00'));
        $this->assertSame(['checked' => 1, 'revoked' => 0], $withdrawn->recheckClaims());
        $this->assertSame('verified', $claim->refresh()->state);

        // Past it: revoked, and the apex is free.
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00'));
        $this->assertSame(['checked' => 1, 'revoked' => 1], $withdrawn->recheckClaims());
        $this->assertSame('revoked', $claim->refresh()->state, '🛑 a claim outlived its record');
        $this->assertNull($claim->verified_at);

        $other = $this->otherOrganisation();
        $this->assertSame('pending', $this->domains->add($other->id, 'docs.acme.example')->state, 'the apex stayed claimed');
    }

    /**
     * 🛑 RM-598 (§8.10.19): a domain's HSTS policy is set through
     * `docup:domains:hsts`, which runs the check the tests had only proved on
     * a method nothing called; `includeSubDomains` over another tenant's
     * hostname is refused.
     */
    public function test_hsts_is_set_through_its_command_and_checked(): void
    {
        $apex = $this->verifiedDomain('acme.example');

        $this->assertSame(0, Artisan::call('docup:domains:hsts', ['host' => 'acme.example', '--max-age' => '31536000']));
        $this->assertSame(31_536_000, $this->refreshed($apex)->hsts_max_age);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'domain.hsts_set')->where('subject_id', $apex->id)->count());

        // Another organisation holds a hostname beneath it: includeSubDomains would decide its HTTPS.
        $this->domains->add($this->otherOrganisation()->id, 'docs.acme.example');
        $this->assertSame(1, Artisan::call('docup:domains:hsts', ['host' => 'acme.example', '--max-age' => '31536000', '--include-subdomains' => true]));
        $this->assertFalse($this->refreshed($apex)->hsts_include_subdomains, '🛑 includeSubDomains spanned another tenant');

        $this->assertSame(0, Artisan::call('docup:domains:hsts', ['host' => 'acme.example', '--off' => true]));
        $this->assertNull($this->refreshed($apex)->hsts_max_age);
    }

    // ------------------------------------------------------- exit criterion 4

    /**
     * 🛑 "`includeSubDomains` on a shared apex is a validation error."
     */
    public function test_include_subdomains_is_refused_on_a_shared_apex(): void
    {
        $apex = $this->verifiedDomain('acme.example');

        $second = Project::query()->create([
            'slug' => 'second-'.bin2hex(random_bytes(3)),
            'name' => 'Second',
            'visibility' => 'public',
        ]);

        $this->domains->mount($apex, $this->project, '');
        $this->domains->mount($apex, $second, 'second');

        $this->assertTrue($this->refreshed($apex)->shared_origin, '§8.10.20 derives the flag from the mount count');

        try {
            HstsPolicy::assertUsable($this->refreshed($apex), 31_536_000, true, false, []);
            $this->fail('includeSubDomains was accepted on a shared apex');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::HstsWouldSpanTenants, $refused->rejection);
        }
    }

    /**
     * 🛑 And on a hostname that is a DNS suffix of another claimed one, even
     * when it is not itself shared.
     *
     * This is the case the requirement spells out separately and it is the
     * more dangerous of the two: `acme.example` is one tenant's, nothing on
     * it is shared, and `includeSubDomains` there still decides HTTPS for
     * `legacy.acme.example`, which belongs to somebody else.
     */
    public function test_include_subdomains_is_refused_over_another_tenants_host(): void
    {
        $apex = $this->verifiedDomain('acme.example');

        try {
            HstsPolicy::assertUsable($apex, 31_536_000, true, false, ['legacy.acme.example']);
            $this->fail('includeSubDomains was accepted over another claimed host');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::HstsWouldSpanTenants, $refused->rejection);
            $this->assertStringContainsString('legacy.acme.example', $refused->getMessage());
        }
    }

    /** HSTS is off by default, and a plain policy on an unshared host is fine. */
    public function test_hsts_is_off_by_default_and_permitted_where_it_is_safe(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');

        $this->assertNull($domain->hsts_max_age);
        $this->assertNull(HstsPolicy::header($domain));

        HstsPolicy::assertUsable($domain, 31_536_000, true, false, ['other.example']);

        $domain->forceFill([
            'hsts_max_age' => 31_536_000,
            'hsts_include_subdomains' => true,
        ])->save();

        $this->assertSame('max-age=31536000; includeSubDomains', HstsPolicy::header($domain));
    }

    /**
     * 🛑 RM-175 (S2-14): nor is any name beneath them. `victim.<docs apex>` is
     * another tenant's default subdomain, and a claim on it would be tried
     * first by the host matcher. A sibling that merely ends in the same
     * letters (`evildocs.hosting.example`) is not beneath the apex, and
     * stays claimable.
     */
    public function test_names_beneath_the_installations_apexes_are_not_claimable(): void
    {
        config()->set('docup.origins.docs', 'https://docs.hosting.example');
        config()->set('docup.origins.preview', 'preview.hosting.example');
        config()->set('docup.origins.app', 'https://app.hosting.example');
        config()->set('docup.origins.assets', null);

        foreach (['victim.docs.hosting.example', 'a.b.preview.hosting.example', 'x.app.hosting.example', 'VICTIM.DOCS.hosting.example'] as $host) {
            try {
                $this->domains->add($this->organisation->id, $host);
                $this->fail('🛑 '.$host.' is beneath the installation\'s own apex');
            } catch (DomainRefused $refused) {
                $this->assertSame(AbuseCorpus::expect('domain-006'), $refused->identifier(), $host);
            }
        }

        $this->assertSame(0, Domain::query()->where('host', 'like', '%hosting.example')->count());

        $this->domains->add($this->organisation->id, 'evildocs.hosting.example');
        $this->assertSame(1, Domain::query()->where('host', 'evildocs.hosting.example')->count());
    }

    /**
     * 🛑 The installation's own apexes are never a tenant's. An origin left
     * unset is skipped rather than read as the end of the list, so the
     * apexes after it are still refused, and one written without a scheme
     * is compared as the host it is.
     */
    public function test_the_installations_own_apexes_are_not_claimable(): void
    {
        config()->set('docup.origins.preview', null);
        config()->set('docup.origins.app', 'https://app.hosting.example');
        config()->set('docup.origins.assets', 'assets.hosting.example');

        foreach (['app.hosting.example', 'assets.hosting.example'] as $host) {
            try {
                $this->domains->add($this->organisation->id, $host);
                $this->fail('🛑 '.$host.' is the installation\'s own');
            } catch (DomainRefused $refused) {
                $this->assertSame('domain.host_reserved', $refused->identifier(), $host);
            }
        }

        $this->assertSame(0, Domain::query()->whereIn('host', ['app.hosting.example', 'assets.hosting.example'])->count());
    }

    /**
     * An allowlist of blanks is no allowlist: the mount serves every version
     * rather than none, because `[]` is what an empty form field sends. A
     * real allowlist is stored trimmed and once per version.
     */
    public function test_a_version_scope_of_blanks_is_no_scope(): void
    {
        $domain = $this->verifiedDomain('scoped.acme.example');

        $unscoped = $this->domains->mount($domain, $this->project, versionScope: ['', '  ']);
        $this->assertNull(DB::table('domain_mounts')->where('id', $unscoped->id)->value('version_scope'));

        $other = Project::query()->create(['slug' => 'other-'.bin2hex(random_bytes(3)), 'name' => 'Other', 'visibility' => 'public']);
        $scoped = $this->domains->mount($domain, $other, 'other', versionScope: [' v1 ', 'v1', '', 'v2']);
        $this->assertSame(['v1', 'v2'], json_decode((string) DB::table('domain_mounts')->where('id', $scoped->id)->value('version_scope'), true));
    }

    /**
     * A mount whose domain row is gone, which only a broken foreign key
     * leaves, is refused loudly rather than detached quietly: skipping its
     * invalidations would leave the mount served. Not a `DomainRefused`,
     * because no caller can act on a broken row.
     */
    public function test_unmounting_a_mount_whose_domain_is_gone_is_refused_loudly(): void
    {
        $domain = $this->verifiedDomain('orphan.acme.example');
        $mount = $this->domains->mount($domain, $this->project);

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            DB::table('domains')->where('id', $domain->id)->delete();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('domain_mounts row with no domain: '.Uuid::toText($mount->id));

        $this->domains->unmount(DomainMount::query()->whereKey($mount->id)->firstOrFail());
    }

    // ------------------------------------------------- §8.10.6's state machine

    /**
     * 🛑 §8.10.6: the scheduled sweep checks the custom and apex domains whose
     * turn has come, never-checked ones first and then the longest waiting,
     * up to its limit. A domain not yet due, one never proved, and a default
     * subdomain, which nobody's DNS can withdraw, are left alone.
     */
    public function test_the_sweep_checks_due_custom_domains_longest_waiting_first_up_to_its_limit(): void
    {
        /* Rows other tests committed are not this sweep's business; the transaction puts them back. */
        DB::table('domains')->update(['next_check_at' => now()->addYear()]);

        /* Created newest-due first, so the table's own order is not the order asked for. */
        $newer = $this->verifiedDomain('newer.acme.example');
        $older = $this->verifiedDomain('older.acme.example');
        $never = $this->verifiedDomain('never.acme.example');
        $later = $this->verifiedDomain('later.acme.example');
        $unproved = $this->domains->add($this->organisation->id, 'unproved.acme.example');

        $never->forceFill(['next_check_at' => null])->save();
        $older->forceFill(['next_check_at' => now()->subHours(2)])->save();
        $newer->forceFill(['next_check_at' => now()->subHour()])->save();
        $later->forceFill(['next_check_at' => now()->addHour()])->save();
        $unproved->forceFill(['next_check_at' => null])->save();

        $subdomain = Uuid::v7();
        DB::table('domains')->insert([
            'id' => $subdomain,
            'organisation_id' => $this->organisation->id,
            'host' => 'acme.'.$this->docsApex(),
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $untouched = static fn (Domain $domain): array => [
            $domain->state,
            $domain->last_checked_at?->format('Y-m-d H:i:s.v'),
            $domain->next_check_at?->format('Y-m-d H:i:s.v'),
        ];
        $before = ['not yet due' => $untouched($this->refreshed($later)), 'never proved' => $untouched($this->refreshed($unproved))];

        $blind = new Reverification($this->verifierSeeing([]));

        $this->assertSame(
            ['checked' => 2, 'passed' => 0, 'failing' => 2, 'suspended' => 0, 'inconclusive' => 0],
            $blind->run(2),
        );
        $this->assertSame('failing', $this->refreshed($never)->state, 'never checked: first');
        $this->assertSame('failing', $this->refreshed($older)->state, 'waiting longest: second');
        $this->assertNotSame('failing', $this->refreshed($newer)->state, 'beyond the limit');

        $this->assertSame(
            ['checked' => 1, 'passed' => 0, 'failing' => 1, 'suspended' => 0, 'inconclusive' => 0],
            $blind->run(),
            'the next sweep takes the one left, and the two just checked are not due again',
        );
        $this->assertSame('failing', $this->refreshed($newer)->state);

        foreach (['not yet due' => $later, 'never proved' => $unproved] as $case => $domain) {
            $this->assertSame($before[$case], $untouched($this->refreshed($domain)), $case);
        }

        $this->assertNull(DB::table('domains')->where('id', $subdomain)->value('last_checked_at'), 'a default subdomain');
    }

    /**
     * 🛑 "warning at the first failure, not the twenty-ninth", and suspension
     * seven days later.
     */
    public function test_a_withdrawn_record_warns_at_once_and_suspends_after_the_grace(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');

        $blind = new Reverification($this->verifierSeeing([]));

        $this->assertSame('failing', $blind->check($domain));
        $this->assertSame('failing', $this->refreshed($domain)->state);

        // 🛑 The warning is recorded on the FIRST failure.
        $this->assertSame(
            1,
            DomainEvent::query()->where('host', 'docs.acme.example')->where('event', 'failing')->count(),
        );

        // Still serving, which is what the grace period is for.
        $this->assertTrue($this->refreshed($domain)->canServe());

        // Seven days later, with the record still gone.
        $domain->forceFill([
            'failing_since' => now()->subDays(Reverification::GRACE_DAYS + 1),
            'next_check_at' => now()->subHour(),
        ])->save();

        $this->assertSame('suspended', $blind->check($domain->refresh()));
        $this->assertFalse($this->refreshed($domain)->canServe());

        // §8.22.4: the scheduled check is the system acting, and is audited as such.
        foreach (['failing', 'suspended'] as $event) {
            $this->assertSame([['domain.'.$event, 'system']], $this->auditTwins($event, 'docs.acme.example'));
        }
    }

    /**
     * §8.18.1's domain.verification_expiring, once, on the last failed check
     * before suspension (RM-192).
     *
     * On §8.10.6's schedule the checks fall at 0, 24 and 72 hours. The third
     * schedules the next at the grace deadline, so it is the last chance to
     * act: it warns, and the two before it do not. Neither a check at the
     * deadline nor the suspension warns again, and a sweep that runs late
     * suspends without warning of an expiry that has already happened.
     */
    public function test_the_last_check_before_suspension_warns_that_the_claim_is_expiring(): void
    {
        Notification::fake();

        $owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $owner->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $domain = $this->verifiedDomain('expiring.acme.example');
        $blind = new Reverification($this->verifierSeeing([]));

        $expiring = fn (): int => Notification::sent($owner, CatalogueNotification::class)
            ->filter(fn (CatalogueNotification $sent): bool => $sent->toArray($owner)['event'] === 'domain.verification_expiring')
            ->count();

        foreach (['2026-12-01 12:00:00' => 0, '2026-12-02 12:00:00' => 0, '2026-12-04 12:00:00' => 1] as $at => $warned) {
            $this->travelTo(Carbon::parse($at));
            $this->assertSame('failing', $blind->check($domain->refresh()), $at);
            $this->assertSame($warned, $expiring(), 'expiring warnings after the check at '.$at);
        }

        $this->assertSame('2026-12-08 12:00:00', $this->refreshed($domain)->next_check_at?->toDateTimeString());

        $mail = Notification::sent($owner, CatalogueNotification::class)
            ->first(fn (CatalogueNotification $sent): bool => $sent->toArray($owner)['event'] === 'domain.verification_expiring');
        $this->assertInstanceOf(CatalogueNotification::class, $mail);
        $this->assertContains('host: expiring.acme.example', array_map(strval(...), $mail->toMail($owner)->introLines));

        // At the deadline itself the grace has not passed, and the check it
        // schedules was already past the deadline: no second warning.
        $this->travelTo(Carbon::parse('2026-12-08 12:00:00'));
        $this->assertSame('failing', $blind->check($domain->refresh()));
        $this->assertSame(1, $expiring(), 'the check at the deadline warned again');

        $this->travelTo(Carbon::parse('2026-12-08 12:00:01'));
        $this->assertSame('suspended', $blind->check($domain->refresh()));
        $this->assertSame(1, $expiring(), 'the suspension warned of expiry again');

        // A sweep that runs late, after the grace, suspends without warning
        // of an expiry that has already happened.
        $late = $this->verifiedDomain('late.acme.example');
        $this->assertSame('failing', $blind->check($late->refresh()));
        $late->forceFill(['failing_since' => now()->subDays(8), 'next_check_at' => now()->subDays(2)])->save();

        $this->assertSame('suspended', $blind->check($late->refresh()));
        $this->assertSame(1, $expiring(), 'a late suspension warned of expiry');
    }

    /**
     * 🛑 A resolver outage moves nothing.
     *
     * Without this, one bad hour at a DoH provider starts a seven-day
     * suspension clock on every custom domain in the installation at once.
     */
    public function test_a_resolver_outage_does_not_start_the_clock(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');

        /*
         * Two resolvers, both down. One resolver alone is always
         * inconclusive, because agreement needs two, so the old version
         * passed whatever it answered (RM-766, B72-0).
         */
        $down = new Reverification(new DomainVerifier(
            new AgreeingResolvers([(new FakeDnsRecords('a'))->down(), (new FakeDnsRecords('b'))->down()]),
            $this->docsApex(),
        ));

        $domain->forceFill(['last_checked_at' => null])->save();
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));

        $this->assertSame('inconclusive', $down->check($domain));

        $after = $this->refreshed($domain);

        $this->assertSame('active', $after->state);
        $this->assertSame(0, $after->check_failures);
        $this->assertNull($after->failing_since);

        // Checked, and asked again within the hour rather than tomorrow.
        $this->assertSame('2026-12-01 12:00:00', $after->last_checked_at?->toDateTimeString());
        $this->assertSame('2026-12-01 13:00:00', $after->next_check_at?->toDateTimeString());

        // The control: two resolvers that answer, with no record, do start the clock.
        $answering = new Reverification(new DomainVerifier(
            new AgreeingResolvers([new FakeDnsRecords('a'), new FakeDnsRecords('b')]),
            $this->docsApex(),
        ));

        $this->assertSame('failing', $answering->check($domain->refresh()));
        $this->assertSame('failing', $this->refreshed($domain)->state);
    }

    /**
     * 🛑 RM-597 (§8.10.6): one lookup unanswered is inconclusive, not a
     * missing record. The CNAME query timed out, the TXT query answered with
     * nothing, and the owners were told their domain had stopped verifying.
     */
    public function test_one_unanswered_lookup_does_not_start_the_clock(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');
        $domain->forceFill(['last_checked_at' => null])->save();

        $cnameDown = new Reverification(new DomainVerifier(
            new AgreeingResolvers([
                (new FakeDnsRecords('a'))->withCname('docs.acme.example', null),
                (new FakeDnsRecords('b'))->withCname('docs.acme.example', null),
            ]),
            $this->docsApex(),
        ));

        $this->assertSame('inconclusive', $cnameDown->check($domain), '🛑 an unanswered CNAME lookup read as a withdrawn record');
        $this->assertSame('active', $this->refreshed($domain)->state);
        $this->assertNull($this->refreshed($domain)->failing_since);
    }

    /**
     * 🛑 RM-596 (§8.10.6): a domain is checked every day, not every second
     * day. Read at 04:00:01, a domain checked at 04:00:02 the day before was
     * not yet due, so it waited a further day; the run now takes what is due
     * within a few minutes, and is scheduled hourly.
     */
    public function test_a_domain_checked_late_in_yesterdays_run_is_checked_today(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');
        $sweep = new Reverification($this->verifierSeeingInstructions($domain));

        $this->travelTo(Carbon::parse('2026-12-02 04:05:00'));

        // Checked 30 seconds after yesterday's run began, as the last of many.
        $domain->forceFill(['state' => 'active', 'next_check_at' => Carbon::parse('2026-12-02 04:05:30')])->save();

        $this->assertSame(1, $sweep->run()['checked'], '🛑 a domain due seconds after the run read its list waited another day');
        $this->assertSame('2026-12-03 04:05:00', $this->refreshed($domain)->next_check_at?->toDateTimeString());
    }

    /** A recovered domain comes back without anybody doing anything. */
    public function test_a_restored_record_clears_the_failing_state(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');

        (new Reverification($this->verifierSeeing([])))->check($domain);
        $this->assertSame('failing', $this->refreshed($domain)->state);

        $restored = new Reverification($this->verifierSeeingInstructions($domain->refresh()));

        $this->assertSame('passed', $restored->check($domain->refresh()));
        $this->assertSame('active', $this->refreshed($domain)->state);
        $this->assertNull($this->refreshed($domain)->failing_since);
    }

    /**
     * §8.10.6's clock, to the hour. The first failure warns once, with the
     * grace it starts; each later failure doubles the wait from a day to a
     * week at most; the grace running out suspends. An operator's dashboard
     * promises these times, so none of them may drift unnoticed.
     */
    public function test_each_failed_check_moves_the_clock_by_exactly_its_rule(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $host = 'timed.acme.example';
        $domain = $this->verifiedDomain($host);
        $blind = new Reverification($this->verifierSeeing([]));
        $detail = $this->verifierSeeing([])->check($domain)->detail;

        foreach ([1 => 24, 2 => 48, 3 => 96, 4 => 168, 5 => 168] as $failures => $hours) {
            $this->assertSame('failing', $blind->check($domain->refresh()), 'failure '.$failures);
            $after = $this->refreshed($domain);

            $this->assertSame(
                ['failing', $failures, '2026-12-01 12:00:00', now()->toDateTimeString(), now()->addHours($hours)->toDateTimeString(), null],
                [
                    $after->state,
                    $after->check_failures,
                    $after->failing_since?->toDateTimeString(),
                    $after->last_checked_at?->toDateTimeString(),
                    $after->next_check_at?->toDateTimeString(),
                    $after->suspended_at,
                ],
                'failure '.$failures,
            );

            $this->travel(1)->hours();
        }

        // 🛑 Warned of once, with the grace the first failure started.
        $this->assertSame(
            [['detail' => $detail, 'grace_until' => Carbon::parse('2026-12-08 12:00:00')->toIso8601String()]],
            $this->ledgerPayloads('failing', $host),
        );

        $this->travelTo(Carbon::parse('2026-12-08 12:00:01'));
        $this->assertSame('suspended', $blind->check($domain->refresh()));

        $after = $this->refreshed($domain);
        $this->assertSame(
            ['suspended', 6, '2026-12-08 12:00:01'],
            [$after->state, $after->check_failures, $after->suspended_at?->toDateTimeString()],
        );
        $this->assertSame(
            [['failing_since' => Carbon::parse('2026-12-01 12:00:00')->toIso8601String()]],
            $this->ledgerPayloads('suspended', $host),
        );
    }

    /**
     * A pass resets the count and the clock and writes the method it saw.
     * A recovery from failing is recorded once as one; a pass on a domain
     * that never failed records nothing.
     */
    public function test_a_passed_check_resets_the_clock_and_records_only_a_recovery(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $host = 'back.acme.example';
        $domain = $this->verifiedDomain($host);
        $seeing = new Reverification($this->verifierSeeingInstructions($domain));

        $this->assertSame('passed', $seeing->check($domain->refresh()));
        $this->assertSame([null], $this->ledgerPayloads('activated', $host), 'only the proof activated it');

        (new Reverification($this->verifierSeeing([])))->check($domain->refresh());
        $this->travel(3)->hours();
        $domain->forceFill(['verification_method' => 'dns_txt', 'last_checked_at' => null, 'check_failures' => 4])->save();

        $this->assertSame('passed', $seeing->check($domain->refresh()));

        $after = $this->refreshed($domain);
        $this->assertSame(
            ['active', 'cname', 0, null, '2026-12-01 15:00:00', '2026-12-02 15:00:00'],
            [
                $after->state,
                $after->verification_method,
                $after->check_failures,
                $after->failing_since,
                $after->last_checked_at?->toDateTimeString(),
                $after->next_check_at?->toDateTimeString(),
            ],
        );
        $this->assertSame([null, ['recovered' => true]], $this->ledgerPayloads('activated', $host));
    }

    /**
     * Every state a proved hostname can be in while it serves is swept, for
     * both kinds that carry a proof. A suspended one waits for its owner.
     */
    public function test_the_sweep_takes_every_state_and_kind_a_check_applies_to(): void
    {
        DB::table('domains')->update(['next_check_at' => now()->addYear()]);

        $cases = [
            'verified' => ['verified', 'custom', true],
            'active-apex' => ['active', 'apex', true],
            'failing' => ['failing', 'custom', true],
            'suspended' => ['suspended', 'custom', false],
        ];

        $domains = [];

        foreach ($cases as $name => [$state, $kind, $swept]) {
            $domain = $this->verifiedDomain($name.'.acme.example');
            $domain->forceFill(['state' => $state, 'kind' => $kind, 'last_checked_at' => null, 'next_check_at' => now()->subHour()])->save();
            $domains[] = [$name, $domain, $swept];
        }

        $this->assertSame(3, (new Reverification($this->verifierSeeing([])))->run()['checked']);

        foreach ($domains as [$name, $domain, $swept]) {
            $this->assertSame($swept, $this->refreshed($domain)->last_checked_at !== null, $name);
        }
    }

    /**
     * 🛑 Once one organisation has proven a hostname, no other may even
     * begin a claim on it.
     */
    public function test_a_proven_host_is_refused_to_any_other_organisation(): void
    {
        $this->verifiedDomain('docs.acme.example');
        $squatter = $this->otherOrganisation();

        try {
            $this->domains->add($squatter->id, 'docs.acme.example');
            $this->fail('🛑 a proven host was claimed by another organisation');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::HostClaimed, $refused->rejection);
        }
    }

    /**
     * §8.10.6 and §10.5, field by field. A proof clears whatever an earlier
     * life of the row left and starts the daily clock. Each step is a ledger
     * row carrying exactly what it says, and an audit entry naming who
     * acted. Detaching the canonical mount promotes the project's next one,
     * on that mount's own hostname.
     */
    public function test_each_step_of_a_hostnames_life_writes_exactly_its_record(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $actor = Uuid::v7();
        $host = 'life.acme.example';
        Cache::put(PermittedHosts::KEY, ['stale.example'], PermittedHosts::TTL_SECONDS);

        $domain = $this->domains->add($this->organisation->id, $host, actorId: $actor);

        $this->assertFalse(Cache::has(PermittedHosts::KEY), '§8.10.16: an added host is eligible at once');
        $this->assertSame([['kind' => 'custom']], $this->ledgerPayloads('claimed', $host));

        $domain->forceFill([
            'verification_method' => 'dns_txt',
            'check_failures' => 3,
            'failing_since' => now()->subDays(2),
            'suspended_at' => now()->subDay(),
            'last_checked_at' => null,
            'next_check_at' => null,
        ])->save();

        $this->domains->prove($domain, $this->verifierSeeingInstructions($domain), $actor);

        $proved = $this->refreshed($domain);
        $this->assertSame(
            ['active', 'cname', 0, null, null, '2026-12-01 12:00:00', '2026-12-01 12:00:00', '2026-12-02 12:00:00'],
            [
                $proved->state,
                $proved->verification_method,
                $proved->check_failures,
                $proved->failing_since,
                $proved->suspended_at,
                $proved->verified_at?->toDateTimeString(),
                $proved->last_checked_at?->toDateTimeString(),
                $proved->next_check_at?->toDateTimeString(),
            ],
        );
        $this->assertSame([['method' => 'cname']], $this->ledgerPayloads('verified', $host));

        $epoch = $this->routingEpochOf($this->project);
        $mount = $this->domains->mount($proved, $this->project, versionScope: ['v1'], actorId: $actor);

        $this->assertGreaterThan($epoch, $this->routingEpochOf($this->project), 'mounted, and routed at once');
        $this->assertSame(0, DB::table('domain_mounts')->where('id', $mount->id)->value('position'));
        $this->assertSame(
            [['user', [
                'exposure' => 'inherit',
                'host' => $host,
                'mode' => 'canonical',
                'path_prefix' => '',
                'project' => Uuid::toText($this->project->id),
                'version_scope' => ['v1'],
            ]]],
            $this->auditOf('domain.mounted', $mount->id),
        );

        $successor = $this->domains->mount($this->verifiedDomain('next.acme.example'), $this->project, actorId: $actor);
        $this->assertSame('serve', $successor->mode);

        $epoch = $this->routingEpochOf($this->project);
        $this->domains->unmount($mount, $actor);

        $this->assertGreaterThan($epoch, $this->routingEpochOf($this->project), 'detached, and routed at once');
        $this->assertSame('canonical', $successor->refresh()->mode);
        $this->assertSame(
            [['because' => 'the canonical mount was detached', 'project' => Uuid::toText($this->project->id), 'to' => 'canonical']],
            $this->ledgerPayloads('mode_changed', 'next.acme.example'),
            'recorded on the promoted mount\'s own hostname',
        );
        $this->assertSame(
            [['user', ['host' => $host, 'path_prefix' => '', 'project' => Uuid::toText($this->project->id), 'was_canonical' => true]]],
            $this->auditOf('domain.unmounted', $mount->id),
        );

        // Released with a mount still on it: the project is routed away at once.
        $epoch = $this->routingEpochOf($this->project);
        $tombstone = $this->domains->release($this->refreshed($successor->domain ?? $proved), $actor);
        $this->assertNotNull($tombstone, 'a proved hostname is tombstoned');

        $this->assertGreaterThan($epoch, $this->routingEpochOf($this->project), 'released, and routed at once');
        $this->assertSame(
            [['expires_at' => $tombstone->expires_at?->toIso8601String()]],
            $this->ledgerPayloads('released', 'next.acme.example'),
        );
    }

    /**
     * A hostname released, left to lapse, taken again and released again
     * keeps one tombstone, the new one: the lapsed row would otherwise
     * collide with it. And reclaiming a hostname nobody released is adding
     * it.
     */
    public function test_a_lapsed_tombstone_is_replaced_and_a_reclaim_needs_none(): void
    {
        $fresh = $this->domains->reclaim($this->organisation->id, 'fresh.acme.example');

        $this->assertSame('pending', $fresh->state);
        $this->assertSame([], $this->ledgerPayloads('reclaimed', 'fresh.acme.example'));

        $this->domains->release($this->verifiedDomain('twice.acme.example'));
        $this->travel(app(Retention::class)->days(RetentionClass::DomainTombstones) + 1)->days();
        $second = $this->domains->release($this->verifiedDomain('twice.acme.example'));
        $this->assertNotNull($second, 'a proved hostname is tombstoned');

        $this->assertSame([$second->id], DomainTombstone::query()->where('host', 'twice.acme.example')->pluck('id')->all());
    }

    /** 🛑 §8.10.6: the resolvers disagreeing is not a pass. */
    public function test_disagreeing_resolvers_never_verify(): void
    {
        $domain = $this->domains->add($this->organisation->id, 'docs.acme.example');
        $target = Challenge::cnameTarget(Uuid::toBytes($domain->id), $this->docsApex());

        $verifier = new DomainVerifier(new AgreeingResolvers([
            (new FakeDnsRecords('sees-it'))->withCname('docs.acme.example', $target),
            (new FakeDnsRecords('does-not'))->withCname('docs.acme.example', ''),
        ]), $this->docsApex());

        try {
            $this->domains->prove($domain, $verifier);
            $this->fail('a disagreement verified a hostname');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::ResolversDisagreed, $refused->rejection);
        }

        $this->assertSame('pending', $this->refreshed($domain)->state);
    }

    // ----------------------------------------------------------- the ledger

    /** §10.5's hash chain over a hostname's life. */
    public function test_the_domain_event_chain_verifies(): void
    {
        $domain = $this->verifiedDomain('docs.acme.example');
        $this->domains->release($domain);

        $ledger = new DomainLedger;

        $this->assertTrue($ledger->verify($this->organisation->id));

        // 🛑 And a rewritten row breaks it, which is the only property that
        // makes the chain worth having.
        $event = DomainEvent::query()->where('event', 'released')->firstOrFail();
        $event->forceFill(['host' => 'elsewhere.example'])->save();

        $this->assertFalse($ledger->verify($this->organisation->id));
    }

    // ------------------------------------------------------- §8.22.4, RM-194

    /**
     * 🛑 Every change to who holds a hostname is an audit event, beside its ledger row.
     *
     * The domain lifecycle once wrote only §10.5's `domain_events`.
     * `Tests\Arch\AuditCoverageTest` found that adding, proving and releasing
     * a hostname reached no audit event at all.
     */
    public function test_each_ledger_row_has_one_audit_event_naming_its_actor(): void
    {
        $actor = Uuid::v7();

        $domain = $this->domains->add($this->organisation->id, 'docs.acme.example', actorId: $actor);
        $this->domains->prove($domain, $this->verifierSeeingInstructions($domain), $actor);
        $this->domains->release($domain, $actor);
        $this->domains->reclaim($this->organisation->id, 'docs.acme.example', $actor);

        $events = ['claimed', 'verified', 'activated', 'released', 'reclaimed'];

        foreach ($events as $event) {
            $this->assertSame(
                array_fill(0, $event === 'claimed' ? 2 : 1, ['domain.'.$event, 'user']),
                $this->auditTwins($event, 'docs.acme.example'),
                'the '.$event.' ledger rows and their audit events',
            );
        }

        $audit = DB::table('audit_events')->where('subject_type', 'domain_event')->where('organisation_id', $this->organisation->id)->get();
        $this->assertCount(6, $audit);

        foreach ($audit as $row) {
            $this->assertSame($actor, $row->actor_id);
            $this->assertStringNotContainsString('acme', (string) $row->payload, '§8.22.5: the hostname stays out of the hashed payload');
        }
    }

    public function test_a_parent_claim_and_its_proof_are_audited(): void
    {
        $actor = Uuid::v7();

        $claim = $this->domains->claimParent($this->organisation->id, 'acme.example', $actor);
        $this->domains->proveParent($claim, $this->verifierSeeing([
            '_docup-challenge.acme.example' => [$claim->token],
        ]), $actor);

        $this->assertEqualsCanonicalizing(
            ['domain.parent_claimed', 'domain.parent_verified'],
            DB::table('audit_events')->where('subject_type', 'domain_claim')->where('subject_id', $claim->id)->where('actor_id', $actor)->where('actor_type', 'user')->pluck('action')->all(),
        );

        // Nobody acting is the system acting, and is recorded as such.
        $unattended = $this->domains->claimParent($this->organisation->id, 'unattended.example');
        $this->assertSame(
            ['system'],
            DB::table('audit_events')->where('subject_type', 'domain_claim')->where('subject_id', $unattended->id)->pluck('actor_type')->all(),
        );
    }

    /**
     * 🛑 RM-230 (§8.22.4): an unmount the audit log cannot record is not made.
     * The entry used to be written after the commit, so a failure there left
     * a mount gone with no record of who removed it.
     */
    public function test_an_unmount_the_audit_log_cannot_take_is_not_made(): void
    {
        $domain = $this->domains->add($this->organisation->id, 'unmount.acme.example');
        $mount = $this->domains->mount($domain, $this->project, pathPrefix: 'gone');

        config(['docup.audit.key' => null]);

        try {
            $this->domains->unmount($mount);
            $this->fail('an unmount was made that the audit log could not record');
        } catch (AuditKeyMissing) {
            // expected
        }

        $this->assertSame(1, DomainMount::query()->whereKey($mount->id)->count(), 'the mount was removed without its audit entry');
    }

    /** 🛑 §8.22.4's "one transaction": a claim the audit log cannot record is not made. */
    public function test_a_claim_the_audit_log_cannot_take_is_not_made(): void
    {
        config(['docup.audit.key' => null]);

        // Thrown inside the ledger's transaction, which rolls the claim back.
        $this->assertThrows(fn () => $this->domains->add($this->organisation->id, 'docs.unrecorded.example'), AuditKeyMissing::class);

        $this->assertSame(0, DB::table('domains')->where('host', 'docs.unrecorded.example')->count(), 'the domain row survived');
        $this->assertSame(0, DB::table('domain_events')->where('host', 'docs.unrecorded.example')->count(), 'the ledger row survived');
    }

    /**
     * Each ledger row for this event and host, as its audit event's action and actor type.
     *
     * @return list<array{string, string}>
     */
    private function auditTwins(string $event, string $host): array
    {
        $twins = [];

        foreach (DomainEvent::query()->where('organisation_id', $this->organisation->id)->where('host', $host)->where('event', $event)->pluck('id') as $id) {
            foreach (DB::table('audit_events')->where('subject_type', 'domain_event')->where('subject_id', $id)->get() as $row) {
                $twins[] = [(string) $row->action, (string) $row->actor_type];
            }
        }

        return $twins;
    }

    /** §8.10.8's apex case: no CNAME, and the A-record advantage is stated. */
    public function test_an_apex_gets_its_own_instructions(): void
    {
        $apex = $this->domains->add($this->organisation->id, 'acme.example');

        $this->assertSame('apex', $apex->kind);

        $instructions = DnsInstructions::for($apex, $this->docsApex(), ['203.0.113.10', '2001:db8::1']);

        $this->assertTrue($instructions->isApex);
        $this->assertSame(['TXT'], array_column($instructions->records, 'type'));
        $this->assertSame(['ALIAS', 'A', 'AAAA'], array_column($instructions->alternatives, 'type'));

        $this->assertStringContainsString(
            'a hosted documentation service cannot offer you',
            $instructions->alternatives[1]['note'],
        );
    }

    /**
     * 🛑 RM-601 (§8.10.8): an apex under a two-label suffix, such as
     * `acme.co.uk`, is told to publish an apex's records. Counted by its dots,
     * it was told to put a CNAME at its zone apex, which DNS forbids, and was
     * offered no ALIAS or address record.
     */
    public function test_an_apex_under_a_two_label_suffix_gets_an_apexs_instructions(): void
    {
        $domain = $this->domains->add($this->organisation->id, 'acme.co.uk');
        $instructions = DnsInstructions::for($domain, $this->docsApex(), ['203.0.113.10']);

        $this->assertTrue($instructions->isApex);
        $this->assertNotContains('CNAME', array_column($instructions->records, 'type'), '🛑 a CNAME at a zone apex');
        $this->assertSame(['ALIAS', 'A'], array_column($instructions->alternatives, 'type'));

        // A subdomain under the same suffix is still told its one CNAME.
        $sub = $this->domains->add($this->organisation->id, 'docs.acme.co.uk');
        $this->assertSame(['CNAME'], array_column(DnsInstructions::for($sub, $this->docsApex())->records, 'type'));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The row as the database now holds it.
     *
     * `fresh()` is nullable because a row can be deleted underneath you, and
     * in these tests it never is - so the assertion documents that and keeps
     * every call site free of a null check that would only ever be noise.
     */
    /**
     * This organisation's ledger payloads for one event on one host, oldest
     * first, each with its keys in order.
     *
     * @return list<array<string, mixed>|null>
     */
    private function ledgerPayloads(string $event, string $host): array
    {
        $payloads = [];

        foreach (DomainEvent::query()->where('organisation_id', $this->organisation->id)->where('host', $host)->where('event', $event)->orderBy('occurred_at')->orderBy('id')->get() as $row) {
            $payload = $row->payload;

            if (is_array($payload)) {
                ksort($payload);
            }

            $payloads[] = $payload;
        }

        return $payloads;
    }

    /**
     * Each audit entry for one action on one subject, as its actor type and
     * its payload with the keys in order.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private function auditOf(string $action, string $subjectId): array
    {
        $entries = [];

        foreach (DB::table('audit_events')->where('action', $action)->where('subject_id', $subjectId)->get() as $row) {
            $payload = json_decode((string) $row->payload, true);
            $payload = is_array($payload) ? $payload : [];
            ksort($payload);
            $entries[] = [(string) $row->actor_type, $payload];
        }

        return $entries;
    }

    private function routingEpochOf(Project $project): int
    {
        return (int) DB::table('projects')->where('id', $project->id)->value('routing_epoch');
    }

    private function refreshed(Domain $domain): Domain
    {
        $fresh = $domain->fresh();

        $this->assertInstanceOf(Domain::class, $fresh, $domain->host.' disappeared');

        return $fresh;
    }

    private function verifiedDomain(string $host): Domain
    {
        $domain = $this->domains->add($this->organisation->id, $host);

        return $this->domains->prove($domain, $this->verifierSeeingInstructions($domain));
    }

    /**
     * A verifier whose two resolvers both see exactly these TXT records.
     *
     * @param  array<string, list<string>>  $txt
     */
    private function verifierSeeing(array $txt): DomainVerifier
    {
        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $resolver = new FakeDnsRecords($label);

            foreach ($txt as $name => $values) {
                $resolver->withTxt($name, $values);
            }

            $resolvers[] = $resolver;
        }

        return new DomainVerifier(new AgreeingResolvers($resolvers), $this->docsApex());
    }

    /**
     * 🛑 A verifier that sees exactly what {@see DnsInstructions} printed.
     *
     * The point of reading the instructions rather than rebuilding the
     * values: if the two ever disagree, an operator who copies what the
     * dashboard shows fails verification, and this is the test that would
     * have told us.
     */
    private function verifierSeeingInstructions(Domain $domain, bool $useTxt = false): DomainVerifier
    {
        $instructions = DnsInstructions::for($domain, $this->docsApex());

        $record = $useTxt || $instructions->isApex
            ? $instructions->records[0]
            : $instructions->records[0];

        if ($useTxt && ! $instructions->isApex) {
            $record = $instructions->alternatives[0];
        }

        if ($record['type'] === 'TXT') {
            return $this->verifierSeeing([$record['name'] => [$record['value']]]);
        }

        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $resolvers[] = (new FakeDnsRecords($label))->withCname($record['name'], $record['value']);
        }

        return new DomainVerifier(new AgreeingResolvers($resolvers), $this->docsApex());
    }

    private function otherOrganisation(): Organisation
    {
        return $this->context->acrossAllOrganisations(fn (): Organisation => Organisation::query()->create([
            'name' => 'Squatter Co',
            'slug' => 'squatter-'.bin2hex(random_bytes(4)),
        ]));
    }

    /** The project on its default subdomain, with a real published build. */
    private function publishTheDefaultSubdomain(): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $this->subdomain,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'manual-'.bin2hex(random_bytes(4)),
            name: 'Manual',
            minAccess: AccessLevel::Public,
        );

        (new Mounts)->attach($this->version, $component, '', isPrimary: true);

        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>manual</body></html>\n")
            ->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz');

        $build = app(Publisher::class)->publishUpload($this->version, $archive)->build;

        $this->assertInstanceOf(Build::class, $build);

        Cache::flush();
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    /** @return TestResponse<Response> */
    private function getExactly(string $url): TestResponse
    {
        /** @var TestResponse<Response> */
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }
}
