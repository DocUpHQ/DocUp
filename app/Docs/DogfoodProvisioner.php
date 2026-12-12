<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

use App\Access\AccessLeaf;
use App\Access\ReaderPolicies;
use App\Auth\AccessLevel;
use App\Auth\Providers\Bindings;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Models\Component;
use App\Models\Domain;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Support\Uuid;
use App\Versions\DefaultVersionPointer;
use Illuminate\Support\Facades\DB;

/**
 * Stands DocUp's own manual up as a composed project (§17 Phase 17).
 *
 * Three repositories, three components, one project version, three mounts and
 * §8.7.6's layout tree — through the same `Components` and `Mounts` services
 * an operator's dashboard will use, never by writing the rows directly. That
 * is the whole value of dogfooding: a provisioner that bypassed the write
 * path would exercise the schema and prove nothing about the product.
 *
 * 🛑 **Idempotent**, because the first thing anybody does with a command like
 * this is run it twice. Re-running adopts what already exists rather than
 * refusing, so an operator who added a guide gets the new one attached and
 * keeps the published manifests of the other two.
 *
 * It does **not** trigger builds. §8.5 owns that, a webhook or
 * `docup:poll-repositories` starts it, and a provisioner that also built
 * would be the one place in the product where a configuration change
 * implicitly spent a sandbox.
 */
final readonly class DogfoodProvisioner
{
    /**
     * @param  Components  $components  components and their identity (§8.7.1)
     * @param  Mounts  $mounts  the write side of component mounts
     */
    public function __construct(
        private Components $components = new Components,
        private Mounts $mounts = new Mounts,
    ) {}

    /**
     * Provision the manual, returning the version it is served from.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  array<string, string>  $repositories  guide key => clone URL, overriding the plan's defaults
     */
    public function provision(string $organisationId, array $repositories = []): ProjectVersion
    {
        return DB::transaction(function () use ($organisationId, $repositories): ProjectVersion {
            $project = $this->project($organisationId);
            $version = $this->version($project, $organisationId);

            foreach (DogfoodPlan::guides() as $guide) {
                $component = $this->component($organisationId, $guide);

                $this->source(
                    $component,
                    $this->repository($organisationId, $repositories[$guide['key']] ?? $guide['repository']),
                );

                $this->mount($version, $component, $guide['mount']);
            }

            /*
             * Written last, because §8.7.6's required includes name
             * components and an unresolvable required include fails the
             * publication. Writing the tree before the mounts exist would
             * leave a version that cannot publish between two statements of
             * one transaction — invisible here, and not invisible to a
             * publish that raced it.
             */
            $version->forceFill(['layout_json' => DogfoodPlan::layout()])->save();

            return $version;
        });
    }

    /**
     * Put the provisioned manual on its custom hosts, behind SSO.
     *
     * 🛑 §17 Phase 37's exit criterion: "DocUp's own documentation is served
     * by DocUp from three composed repositories on two custom domains behind
     * SSO." {@see provision()} does the three repositories; this does the
     * other two clauses.
     *
     * Through `Domains::add()`, `Domains::mount()` and the policy tables'
     * own epoch, never by writing a resolved host directly — the same reason
     * {@see provision()} goes through `Components` and `Mounts`. A dogfood
     * that assembled its own serving rows would prove the schema accepts them
     * and nothing about whether an operator can reach this state.
     *
     * 🛑 **The domains are left `pending` unless a verifier proves them.**
     * DocUp cannot verify DNS it does not control, and a provisioner that
     * marked a host active because it wrote the row would be asserting
     * ownership of a name on the strength of having typed it. An operator
     * publishes the DNS record and runs verification; a test supplies a
     * verifier that agrees.
     *
     * 🛑 **The issuer and client id are required arguments, not options.**
     * `Bindings::create()` refuses an OIDC binding without them, which is the
     * service being right: DocUp cannot stand up SSO against an identity
     * provider the operator has not named. An earlier version of this method
     * wrote a `draft` binding with an empty config, meaning to leave the
     * details for later - the driver rejected it, and the rejection is the
     * better design. A required parameter makes §17 Phase 37's "behind SSO"
     * clause impossible to satisfy accidentally.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $ssoIssuer  the identity provider's issuer, an absolute https URL
     * @param  string  $ssoClientId  the client id the provider issued for this installation
     * @param  list<string>  $hosts  the custom hosts; defaults to the plan's
     * @param  DomainVerifier|null  $verifier  proves the hosts when supplied
     * @return list<string> the hosts now mounted, in the order given
     */
    public function publish(
        Project $project,
        string $organisationId,
        string $ssoIssuer,
        string $ssoClientId,
        array $hosts = DogfoodPlan::HOSTS,
        ?DomainVerifier $verifier = null,
        ?Domains $domains = null,
    ): array {
        $domains ??= app(Domains::class);
        $mounted = [];

        foreach ($hosts as $host) {
            $domain = $this->host($domains, $organisationId, $host, $verifier);

            /*
             * Idempotent like everything else here: a second run adopts the
             * mount rather than adding a second one for the same pair, which
             * would make the host ambiguous at resolution time.
             */
            $already = DB::table('domain_mounts')
                ->where('domain_id', $domain->id)
                ->where('project_id', $project->id)
                ->exists();

            if (! $already) {
                $domains->mount($domain, $project);
            }

            $mounted[] = $host;
        }

        $this->gate($project, $organisationId, $ssoIssuer, $ssoClientId);

        return $mounted;
    }

    /**
     * One custom host, adopted when it exists and proven when a verifier says
     * so.
     */
    private function host(
        Domains $domains,
        string $organisationId,
        string $host,
        ?DomainVerifier $verifier,
    ): Domain {
        $existing = Domain::query()->where('host', $host)->first();
        $domain = $existing instanceof Domain
            ? $existing
            : $domains->add($organisationId, $host);

        if ($verifier instanceof DomainVerifier && $domain->state !== 'active') {
            $domain = $domains->prove($domain, $verifier);
        }

        return $domain;
    }

    /**
     * The SSO binding and the policy that requires it.
     *
     * 🛑 Through `Bindings::create()` and `ReaderPolicies`, never by writing
     * the rows.
     *
     * The first version of this method inserted into `auth_provider_bindings`,
     * `reader_policies` and `reader_policy_rules` directly, and two
     * architecture tests refused it: §8.12.4 reserves the provider tables to
     * the providers namespace and §12.3 reserves the policy tables to
     * `App\Access`. They were right twice over, because this class's own
     * docblock already says the dogfood goes through the services "an
     * operator's dashboard will use, never by writing the rows directly" - and
     * writing them directly is precisely what makes a dogfood worthless. The
     * services carry §8.12.4's two capability gates and §10.6's rule cap; an
     * insert carries neither, so a dogfood built on inserts could reach a state
     * no operator can.
     *
     * 🛑 The rule is a single `binding` leaf, so a reader with no session is
     * refused and a reader holding a session for **this** binding is allowed.
     * Not `authenticated`-in-general: §8.12.7 treats a requirement that any
     * identity satisfies as a public rule wearing a lanyard, and a dogfood
     * gated that loosely would pass §17 Phase 37's criterion while testing
     * nothing the public path does not already cover.
     */
    private function gate(
        Project $project,
        string $organisationId,
        string $ssoIssuer,
        string $ssoClientId,
    ): void {
        $bindingId = $this->binding($project, $organisationId, $ssoIssuer, $ssoClientId);
        $policies = app(ReaderPolicies::class);

        /*
         * 🛑 Read through the service too, not just written through it.
         *
         * §12.3's architecture test reserves the policy tables to `App\Access`
         * for reads as well as writes, and it was right to refuse the first
         * version of this method twice: a `DB::table('reader_policies')`
         * existence check here is a second place that decides what "this
         * project has a policy" means, and the second place is the one that
         * drifts.
         *
         * 🛑 Raw bytes, not `Uuid::toText()`. These ids are `BINARY(16)` and
         * a text UUID simply matches nothing - so the check silently answered
         * "no policy" on every run and the second `publish()` hit the unique
         * index. A lookup that cannot match is indistinguishable from an empty
         * table, which is why the idempotence test exists.
         */
        if ($policies->projectsWithAPolicy($project->id) === []) {
            /*
             * `allowNetworkOnlyAccess` false, and it is the default: network
             * position is not an identity. An installation that let an address
             * range stand in for SSO would satisfy the words of the criterion
             * and none of §12.3.
             */
            $policies->createFor($project);
        }

        /*
         * Idempotence through an uncached lookup, for the reason
         * `ReaderPolicies::hasRuleLabelled()` documents: `forProject()` is
         * cached, so a second run of `publish()` would read a view from before
         * the first and append a duplicate rule.
         */
        if ($policies->hasRuleLabelled($project, DogfoodPlan::SSO_BINDING)) {
            return;
        }

        $policies->addRule(
            project: $project,
            label: DogfoodPlan::SSO_BINDING,
            allow: true,
            requirement: [
                'leaf' => AccessLeaf::Binding->value,
                'driver' => 'oidc',
                'binding_id' => Uuid::toText($bindingId),
            ],
            /*
             * 🛑 `/`, not `/**`. §8.12.9 forbids regex and glob path matching
             * outright: a rule is a prefix, and a prefix already means "and
             * everything under it". `PathPrefix` refuses `*` by name, which is
             * the kernel declining the pattern language an operator reaches
             * for out of habit — the whole manual is `/`.
             */
            pathPatterns: ['/'],
            /*
             * 🛑 §9.3.2: private content never carries a public cache
             * directive. The one argument here that would be a security defect
             * rather than a misconfiguration if it were wrong - a gated manual
             * served with a shared-cache directive is how a private page
             * reaches the wrong reader.
             */
            publicCacheMode: false,
        );
    }

    /**
     * The project-scoped OIDC binding, adopted when it already exists.
     *
     * 🛑 No client secret is written here, and none is accepted.
     *
     * A secret belongs to §8.12's envelope columns and reaches them through
     * `Bindings::create()`'s `$secrets` argument, which encrypts. Threading one
     * through a dogfood provisioner would put a credential in a command's
     * argument list, where it lands in shell history and in any process
     * listing on the box - so the operator sets it afterwards through the
     * binding's own surface. An issuer URL and a client id are public values
     * and are safe as arguments; a secret is not.
     *
     * @return string raw 16 bytes
     */
    private function binding(
        Project $project,
        string $organisationId,
        string $ssoIssuer,
        string $ssoClientId,
    ): string {
        $bindings = app(Bindings::class);

        /*
         * 🛑 `idForName()`, not `contextsFor()`.
         *
         * §8.12.4's architecture test reserves the provider tables to the
         * providers namespace for reads as well as writes, so the first
         * version of this queried them directly and was refused. The second
         * went through `contextsFor()` and broke idempotence instead: that
         * read is cached for 300 seconds, so the second run of `publish()`
         * saw a view from before the first and hit a unique-constraint
         * violation. An uncached lookup is what a create-or-adopt decision
         * needs, so it was added to the owning service rather than
         * approximated here.
         */
        $existing = $bindings->idForName($project, DogfoodPlan::SSO_BINDING);

        if ($existing !== null) {
            return $existing;
        }

        $created = $bindings->create(
            scopeType: 'project',
            /*
             * Raw bytes, both of them. `Bindings::create()` writes these
             * straight into BINARY(16) columns and MySQL truncates a 36-char
             * text UUID rather than rejecting the type, so the first version
             * of this call failed on `organisation_id` and would have written
             * a silently wrong `scope_id` had the column been wider.
             */
            scopeId: $project->id,
            type: 'oidc',
            name: DogfoodPlan::SSO_BINDING,
            config: [
                'issuer' => $ssoIssuer,
                'client_id' => $ssoClientId,
            ],
            organisationId: $organisationId,
        );

        return Uuid::toBytes($created);
    }

    private function project(string $organisationId): Project
    {
        $project = Project::query()->where('slug', DogfoodPlan::PROJECT)->first();

        if ($project instanceof Project) {
            return $project;
        }

        return Project::query()->create([
            'slug' => DogfoodPlan::PROJECT,
            'name' => 'DocUp',
            'description' => "DocUp's own manual, composed from three repositories.",
            'visibility' => AccessLevel::Public->value,
        ]);
    }

    private function version(Project $project, string $organisationId): ProjectVersion
    {
        $version = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('slug', 'latest')
            ->where('language', 'en')
            ->first();

        if (! $version instanceof ProjectVersion) {
            $version = new ProjectVersion;

            $version->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $organisationId,
                'project_id' => $project->id,
                'slug' => 'latest',
                'kind' => 'channel',
                'language' => 'en',
                'ref_name' => 'main',
                'ref_kind' => 'branch',
                'active' => true,
                'listed' => true,
                'published' => false,
                'visibility' => AccessLevel::Public->value,
            ])->save();
        }

        /*
         * 🛑 Through the class that owns the column (§8.6.14), not a
         * `forceFill` here. Phase 34 made `DefaultVersionPointer::set()` the
         * one write path precisely because this was the second copy: it
         * wrote no audit row and bumped no routing epoch, so a freshly
         * provisioned dogfood project had a default version that §8.9.7's
         * empty-path redirect could not see until the snapshot expired.
         *
         * Still guarded on null, because this provisioner is idempotent
         * (see this class's docblock) and must not re-point a default an
         * operator has since moved.
         */
        if ($project->default_version_id === null) {
            (new DefaultVersionPointer)->set($project, $version);
        }

        return $version;
    }

    /**
     * @param  array{key: string, name: string, mount: string, directory: string, repository: string, pages: list<string>}  $guide
     */
    private function component(string $organisationId, array $guide): Component
    {
        $existing = Component::query()->where('key', $guide['key'])->first();

        if ($existing instanceof Component) {
            return $existing;
        }

        /*
         * 🛑 `public`, stated rather than defaulted. §8.7.7 makes
         * `min_access` a ceiling owned by the source and `Components` defaults
         * it to `members` precisely so that publishing is a decision. This
         * manual is published documentation, so the decision is made here and
         * is visible in one line.
         */
        return $this->components->register(
            organisationId: $organisationId,
            key: $guide['key'],
            name: $guide['name'],
            minAccess: AccessLevel::Public,
        );
    }

    private function source(Component $component, Repository $repository): void
    {
        $already = DB::table('component_sources')
            ->where('component_id', $component->id)
            ->where('repository_id', $repository->id)
            ->exists();

        if ($already) {
            return;
        }

        // The repository root: each guide is its own repository, so there is
        // no subtree to narrow to. In this monorepo the directory in
        // DogfoodPlan is how the fallback build finds the same pages.
        $this->components->attachSource($component, $repository);
    }

    private function mount(ProjectVersion $version, Component $component, string $path): void
    {
        $already = $version->mounts()->where('component_id', $component->id)->exists();

        if ($already) {
            return;
        }

        $this->mounts->attach(
            version: $version,
            component: $component,
            mountPath: $path,
            isPrimary: $path === '',
        );
    }

    /**
     * A repository row for a clone URL, adopted when it already exists.
     *
     * Normalisation is the same shape §8.3.8 uses as a fallback matching key:
     * the URL without a trailing `.git`. A provisioner that invented its own
     * normalisation would create a second row for a repository the poller
     * already knows.
     */
    private function repository(string $organisationId, string $cloneUrl): Repository
    {
        $normalised = rtrim(preg_replace('/\.git$/', '', $cloneUrl) ?? $cloneUrl, '/');

        $existing = Repository::query()->where('normalised_url', $normalised)->first();

        if ($existing instanceof Repository) {
            return $existing;
        }

        $repository = new Repository;

        $repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisationId,
            'provider' => 'github',
            'provider_host' => (string) (parse_url($normalised, PHP_URL_HOST) ?: 'github.com'),
            'clone_url' => $normalised.'.git',
            'normalised_url' => $normalised,
            'default_branch' => 'main',
        ])->save();

        return $repository;
    }
}
