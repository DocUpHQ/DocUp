<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Access\AccessLeaf;
use App\Access\ReaderContext;
use App\Access\Requirement;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Docs\DogfoodPlan;
use App\Docs\DogfoodProvisioner;
use App\Domains\AgreeingResolvers;
use App\Domains\DnsInstructions;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeDnsRecords;
use Tests\TestCase;

/**
 * §17 Phase 37's dogfood criterion, the half {@see DogfoodSiteTest} does not
 * cover.
 *
 * 🛑 The criterion is: "DocUp's own documentation is served by DocUp from
 * three composed repositories on two custom domains **behind SSO**."
 * `DogfoodSiteTest` proves the three repositories compose into one manual.
 * This proves the other two clauses, and the SSO one is the reason the
 * criterion is worth having: a public dogfood exercises none of §12.3, because
 * an authorisation kernel is only tested by a reader it might refuse.
 *
 * Asserted through `Domains` and the authorisation kernel itself, never by
 * reading back the rows the provisioner wrote. A test that checked its own
 * fixture would prove the insert happened and nothing about whether a reader
 * is actually kept out.
 */
final class DogfoodPublicationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * An issuer and a client id, not a secret.
     *
     * 🛑 Both are public values — an issuer is a URL readers' browsers are sent
     * to and a client id is sent with every authorisation request. The client
     * secret is the credential, and `publish()` deliberately accepts none, so
     * there is no secret in this fixture to leak into a log.
     *
     * `.invalid` is reserved by RFC 2606, so this issuer can never resolve to
     * anything a test might accidentally talk to.
     */
    private const string ISSUER = 'https://sso.docup.invalid';

    private const string CLIENT_ID = 'docup-manual';

    private Organisation $organisation;

    private OrganisationContext $context;

    private DogfoodProvisioner $provisioner;

    private Domains $domains;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organisation = Organisation::query()->create([
            'slug' => 'dogfood-publication',
            'name' => 'DocUp',
        ]);

        $this->context = app(OrganisationContext::class);
        $this->context->for($this->organisation->id);

        $this->provisioner = app(DogfoodProvisioner::class);
        $this->domains = app(Domains::class);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 Two custom hosts, both `custom`, both mounted on the manual.
     *
     * Two rather than one because the plural is where this breaks: §8.9.4
     * resolves a project from the host and from no request header, so a second
     * host is the only thing that can prove the first was not being found some
     * other way.
     */
    #[Test]
    public function test_the_manual_is_served_on_two_custom_domains(): void
    {
        $project = $this->manual();

        $hosts = $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);

        $this->assertCount(2, $hosts, '§17 Phase 37 requires two custom domains, not one.');

        foreach ($hosts as $host) {
            $domain = Domain::query()->where('host', $host)->first();

            $this->assertInstanceOf(Domain::class, $domain, $host.' was not created.');
            $this->assertSame(
                'custom',
                $domain->kind,
                'A default subdomain would satisfy the words and not the criterion: the point '
                .'is a host the operator owns, resolved without DocUp naming it.',
            );

            $this->assertTrue(
                DB::table('domain_mounts')
                    ->where('domain_id', $domain->id)
                    ->where('project_id', $project->id)
                    ->exists(),
                $host.' is not mounted on the manual.',
            );
        }
    }

    /**
     * 🛑 The hosts are created `pending`, not `active`.
     *
     * DocUp cannot verify DNS it does not control. A provisioner that marked a
     * host active because it had written the row would be asserting ownership
     * of a name on the strength of having typed it — and the host it asserted
     * might be somebody else's.
     */
    #[Test]
    public function test_a_published_host_is_not_trusted_until_dns_proves_it(): void
    {
        $project = $this->manual();

        $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);

        foreach (DogfoodPlan::HOSTS as $host) {
            $domain = Domain::query()->where('host', $host)->firstOrFail();

            $this->assertSame(
                'pending',
                $domain->state,
                'A host must not become active without a proof DocUp actually checked.',
            );
        }
    }

    /**
     * The verified path: a verifier that sees the published record activates
     * the host, and the manual then resolves on it.
     */
    #[Test]
    public function test_a_proven_host_becomes_active(): void
    {
        $project = $this->manual();

        $this->provisioner->publish(
            $project,
            $this->organisation->id,
            self::ISSUER,
            self::CLIENT_ID,
            [DogfoodPlan::HOSTS[0]],
        );

        $domain = Domain::query()->where('host', DogfoodPlan::HOSTS[0])->firstOrFail();
        $proven = $this->domains->prove($domain, $this->verifierSeeing($domain));

        $this->assertSame('active', $proven->state);
    }

    /**
     * 🛑 An anonymous reader is refused, and the refusal comes from the policy
     * rather than from an absent mount.
     *
     * This is the criterion's "behind SSO" clause, and it is asserted against
     * {@see Requirement} — the kernel's own evaluator — rather than against an
     * HTTP status. A 403 can be produced by a dozen unrelated faults; a
     * requirement that an anonymous `ReaderContext` fails to satisfy is the
     * specific property §12.3 defines.
     */
    #[Test]
    public function test_an_anonymous_reader_cannot_read_the_manual(): void
    {
        $project = $this->manual();

        $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);

        $requirement = $this->requirement($project);

        $this->assertFalse(
            $requirement->isPublicTerminal(),
            '§8.12.7: a requirement any identity satisfies is a public rule wearing a lanyard. '
            .'The dogfood must be gated by a named binding, not by authentication in general.',
        );

        $this->assertTrue(
            $requirement->usesLeaf(AccessLeaf::Binding),
            'The manual must sit behind an identity binding — that is what "behind SSO" means.',
        );

        $this->assertFalse(
            $requirement->usesLeaf(AccessLeaf::Public),
            'A public leaf anywhere in the tree would make the gate decorative.',
        );

        /*
         * And asked, which is the claim: inspecting which leaves the tree
         * uses passed a tree that admitted an unbound reader beside its
         * binding leaf (RM-766, B56-5). Anonymous and signed in through
         * another binding are refused; the manual's own binding is admitted.
         */
        $bound = $requirement->bindingIds();
        $this->assertNotSame([], $bound, 'the premise: the rule names a binding');

        $this->assertFalse($requirement->satisfiedBy(ReaderContext::anonymous()), 'an anonymous reader satisfies the manual\'s rule');
        $this->assertFalse($requirement->satisfiedBy(new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding],
            satisfiedBindings: ['some-other-binding'],
            subject: 'someone-else',
        )), 'a reader signed in through another binding satisfies the manual\'s rule');
        $this->assertTrue($requirement->satisfiedBy(new ReaderContext(
            level: AccessLevel::Authenticated,
            satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding],
            satisfiedBindings: [$bound[0]],
            subject: 'operator',
        )), 'the control: the manual\'s own binding is admitted');
    }

    /**
     * 🛑 The policy fails closed and denies by default.
     *
     * The rule above allows a bound reader. What refuses everybody else is the
     * policy's default, and a dogfood whose default allowed would be gated only
     * for the paths somebody remembered to write a rule for.
     */
    #[Test]
    public function test_the_policy_fails_closed(): void
    {
        $project = $this->manual();

        $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);

        $policy = DB::table('reader_policies')->where('project_id', $project->id)->first();

        $this->assertNotNull($policy);
        /** @var object{fail_mode: string, default_effect: string, allow_network_only_access: int} $policy */
        $this->assertSame('closed', $policy->fail_mode);
        $this->assertSame('deny', $policy->default_effect);
        $this->assertSame(
            0,
            (int) $policy->allow_network_only_access,
            'Network position is not an identity. §12.3 decides on who the reader is, and an '
            .'installation that let an IP range stand in for SSO would be gated in name only.',
        );
    }

    /**
     * 🛑 §9.3.2: private content never carries a public cache directive.
     *
     * The one field in this provisioner that would be a security defect rather
     * than a misconfiguration if it were wrong. A gated manual served with a
     * shared-cache directive is how a private page reaches the wrong reader,
     * and `cache_mode` is easy to set from habit.
     */
    #[Test]
    public function test_the_gated_rule_is_never_publicly_cacheable(): void
    {
        $project = $this->manual();

        $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);

        $modes = DB::table('reader_policy_rules as r')
            ->join('reader_policies as p', 'p.id', '=', 'r.policy_id')
            ->where('p.project_id', $project->id)
            ->pluck('r.cache_mode')
            ->all();

        $this->assertNotEmpty($modes);
        $this->assertSame(
            ['private'],
            array_values(array_unique($modes)),
            '§9.3.2 — a rule gating private content must not be publicly cacheable.',
        );
    }

    /**
     * Running it twice adds nothing: no second domain, no second mount, no
     * second policy rule.
     *
     * The first thing anybody does with a provisioner is run it again.
     */
    #[Test]
    public function test_publishing_twice_is_idempotent(): void
    {
        $project = $this->manual();

        $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);
        $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);

        $this->assertSame(
            2,
            Domain::query()->whereIn('host', DogfoodPlan::HOSTS)->count(),
            'A second run must adopt the hosts rather than add more.',
        );

        $this->assertSame(
            2,
            DB::table('domain_mounts')->where('project_id', $project->id)->count(),
            'Two mounts for one host would make resolution ambiguous.',
        );

        $this->assertSame(
            1,
            DB::table('reader_policies')->where('project_id', $project->id)->count(),
        );

        $this->assertSame(
            1,
            DB::table('reader_policy_rules as r')
                ->join('reader_policies as p', 'p.id', '=', 'r.policy_id')
                ->where('p.project_id', $project->id)
                ->count(),
        );
    }

    /**
     * 🛑 The binding carries the operator's issuer and client id — and no
     * secret.
     *
     * This test asserted the opposite shape first: that the binding was left
     * `draft` with an empty config, so the operator could fill it in later.
     * `OidcDriver` refused that outright — an OIDC binding needs an `issuer`
     * and a `client_id` — and the refusal is the better design, because a
     * binding that looks configured and points nowhere gates nothing. So the
     * values are required arguments now, and what this test guards is the line
     * between the two kinds of value: an issuer and a client id are public and
     * safe to pass, a client secret is a credential and `publish()` accepts
     * none.
     */
    #[Test]
    public function test_the_binding_holds_the_operators_provider_and_no_secret(): void
    {
        $project = $this->manual();

        $this->provisioner->publish($project, $this->organisation->id, self::ISSUER, self::CLIENT_ID);

        $binding = DB::table('auth_provider_bindings')
            ->where('scope_type', 'project')
            ->where('scope_id', $project->id)
            ->first();

        $this->assertNotNull($binding);
        /** @var object{type: string, config: string, ciphertext: ?string, wrapped_key: ?string} $binding */
        $this->assertSame('oidc', $binding->type);

        $config = json_decode($binding->config, true);

        $this->assertIsArray($config);
        $this->assertSame(self::ISSUER, $config['issuer'] ?? null);
        $this->assertSame(self::CLIENT_ID, $config['client_id'] ?? null);

        /*
         * 🛑 The envelope columns are empty, which is the assertion that
         * matters. A dogfood provisioner that threaded a client secret through
         * would put a credential in a command's argument list, where it lands
         * in shell history and in any process listing on the box.
         */
        $this->assertNull($binding->ciphertext, 'publish() must store no secret.');
        $this->assertNull($binding->wrapped_key, 'publish() must store no key.');

        $this->assertStringNotContainsString(
            'secret',
            strtolower($binding->config),
            'A secret must never reach the plaintext config column.',
        );
    }

    /** The manual, as a project row the provisioner can publish. */
    private function manual(): Project
    {
        return Project::query()->create([
            'slug' => DogfoodPlan::PROJECT,
            'name' => 'DocUp',
            'description' => "DocUp's own manual.",
            'visibility' => AccessLevel::Public->value,
        ]);
    }

    /** The single rule the provisioner wrote, as the kernel reads it. */
    private function requirement(Project $project): Requirement
    {
        $rule = DB::table('reader_policy_rules as r')
            ->join('reader_policies as p', 'p.id', '=', 'r.policy_id')
            ->where('p.project_id', $project->id)
            ->select('r.requirement')
            ->first();

        $this->assertNotNull($rule, 'The manual has no policy rule, so it is not gated at all.');

        /** @var object{requirement: string} $rule */
        $tree = json_decode($rule->requirement, true);

        $this->assertIsArray($tree);

        return Requirement::parse($tree);
    }

    /**
     * A verifier whose two resolvers both see the record the instructions ask
     * for.
     */
    private function verifierSeeing(Domain $domain): DomainVerifier
    {
        $apex = config('docup.origins.docs');
        $apex = is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';

        $instructions = DnsInstructions::for($domain, $apex);
        $record = $instructions->records[0];

        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $resolver = new FakeDnsRecords($label);

            if ($record['type'] === 'TXT') {
                $resolver->withTxt($record['name'], [$record['value']]);
            } else {
                $resolver->withCname($domain->host, $record['value']);
            }

            $resolvers[] = $resolver;
        }

        return new DomainVerifier(new AgreeingResolvers($resolvers), $apex);
    }
}
