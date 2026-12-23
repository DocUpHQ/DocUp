<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Source;

use App\Auth\OrganisationContext;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\AddressGuard;
use App\Egress\IpAddressClassifier;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Source\GitUrlPolicy;
use App\Source\Provider;
use App\Source\RepositoryConnector;
use App\Source\SourceRefused;
use App\Source\SourceRejection;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeDnsResolver;
use Tests\TestCase;

/**
 * 🛑 Two of Phase 05's exit criteria, demonstrated:
 *
 * > "One repository connected once and attached to two projects."
 * > "A repository renamed at the provider still resolves by its stable
 * > identifier."
 *
 * The second is the one ADR 0009 was written for. §18.27 was unverified until
 * this phase, and the whole of §8.3.8 — "so a repository rename or transfer
 * does not orphan components" — rests on it. The test asserts the inverse as
 * well as the property: after a rename, a URL-only lookup **misses**, which
 * is the entire reason the stable identifier is in the schema.
 */
final class RepositoryConnectionTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private RepositoryConnector $connector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Source Co',
            'slug' => 'source-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $resolver = (new FakeDnsResolver)
            ->stable('github.com', ['140.82.121.4'])
            ->stable('git.acme.test', ['93.184.216.34'])
            ->stable('git.other.test', ['93.184.216.35']);

        $this->connector = new RepositoryConnector(
            new GitUrlPolicy(new AddressGuard($resolver, new IpAddressClassifier)),
        );
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 §8.3.2: "A repository MUST be connectable once and attachable to many
     * components and projects."
     *
     * One repository row, two components, two projects. The assertion that
     * matters is the **count**: a second row would mean two webhooks, two
     * credentials and two clones of the same bytes, and the duplicate is the
     * kind of thing nobody notices until the provider rate-limits the
     * installation.
     */
    public function test_one_repository_is_connected_once_and_attached_to_two_projects(): void
    {
        $repository = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://github.com/acme/monorepo.git',
            providerRepoId: '1296269',
        );

        // The same repository offered again, in its SSH spelling and with the
        // provider's identifier. §8.3.2's "once" has to survive this.
        $again = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'git@github.com:acme/monorepo.git',
            providerRepoId: '1296269',
        );

        $this->assertSame($repository->id, $again->id);
        $this->assertSame(1, Repository::query()->count());

        $guides = $this->attachProject('guides', $repository, 'docs/guides');
        $api = $this->attachProject('api', $repository, 'docs/api');

        $this->assertNotSame($guides->id, $api->id);

        $this->assertSame(
            2,
            $repository->sources()->count(),
            'one repository must carry a source per component',
        );

        // The full chain the criterion names: repository → source → component
        // → mount → version → project, twice, from one repository row.
        $projectsReached = ProjectVersion::query()
            ->whereIn('id', ComponentMount::query()
                ->whereIn('component_id', $repository->sources()->pluck('component_id'))
                ->pluck('project_version_id'))
            ->pluck('project_id')
            ->unique();

        $this->assertCount(2, $projectsReached);
    }

    /**
     * RM-287: DocUp reads every repository over HTTPS, so an ssh address is
     * kept as the HTTPS address of the same repository. Stored as typed, it
     * was connected and could never be built.
     */
    #[DataProvider('sshAddresses')]
    public function test_an_ssh_address_is_kept_as_its_https_one(string $typed, ?Provider $provider, string $kept): void
    {
        $repository = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: $typed,
            provider: $provider,
            providerRepoId: '7',
        );

        $this->assertSame($kept, $repository->clone_url);
        $this->assertSame(substr($kept, strlen('https://')), $repository->normalised_url);
        $this->assertSame(parse_url($kept, PHP_URL_HOST), $repository->provider_host);
    }

    /** @return iterable<string, array{string, Provider|null, string}> */
    public static function sshAddresses(): iterable
    {
        yield 'as a provider shows it' => ['git@github.com:acme/handbook.git', null, 'https://github.com/acme/handbook'];
        yield 'as a url' => ['ssh://git@github.com/acme/handbook', null, 'https://github.com/acme/handbook'];
        yield 'on a port of its own' => ['ssh://git@git.acme.test:2222/acme/handbook.git', Provider::Gitea, 'https://git.acme.test/acme/handbook'];
        yield 'over port 443' => ['ssh://git@ssh.github.com:443/acme/handbook.git', null, 'https://github.com/acme/handbook'];
        yield 'a name that ends in .git twice' => ['git@github.com:acme/dot.git.git', null, 'https://github.com/acme/dot.git'];
        yield 'Bitbucket Data Center' => ['ssh://git@git.acme.test:7999/docs/handbook.git', Provider::BitbucketServer, 'https://git.acme.test/scm/docs/handbook'];
        yield 'a personal project there' => ['ssh://git@git.acme.test:7999/~ada/notes.git', Provider::BitbucketServer, 'https://git.acme.test/scm/~ada/notes'];
    }

    /** An address connected before that is put right by connecting it again. */
    public function test_an_ssh_address_already_stored_is_put_right(): void
    {
        $repository = $this->connector->connect($this->organisation->id, 'https://github.com/acme/handbook.git', providerRepoId: '7');
        $repository->forceFill(['clone_url' => 'ssh://git@github.com/acme/handbook'])->save();

        $again = $this->connector->connect($this->organisation->id, 'git@github.com:acme/handbook.git', providerRepoId: '7');

        $this->assertSame($repository->id, $again->id);
        $this->assertSame('https://github.com/acme/handbook', $again->refresh()->clone_url);
    }

    /**
     * 🛑 "A repository renamed at the provider still resolves by its stable
     * identifier."
     *
     * The rename changes the URL and nothing else. Resolution finds the
     * original row by `provider_repo_id`, corrects the stored URL, and leaves
     * every attachment in place.
     */
    public function test_a_renamed_repository_still_resolves_by_its_stable_identifier(): void
    {
        $repository = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://github.com/acme/old-name.git',
            providerRepoId: '1296269',
        );

        $component = $this->attachProject('guides', $repository, 'docs');
        $sourceCount = $repository->sources()->count();

        // The provider renamed it. Same identifier, new URL.
        $afterRename = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://github.com/acme/new-name.git',
            providerRepoId: '1296269',
        );

        $this->assertSame($repository->id, $afterRename->id, 'the rename created a second repository');
        $this->assertSame(1, Repository::query()->count());
        $this->assertSame('github.com/acme/new-name', $afterRename->normalised_url);
        $this->assertSame('https://github.com/acme/new-name', $afterRename->clone_url);

        $this->assertSame($sourceCount, $afterRename->sources()->count(), 'the rename orphaned a component');
        $this->assertSame(
            $component->id,
            (string) $afterRename->sources()->first()?->component_id,
            'the attachment no longer points at the same component',
        );

        /*
         * 🛑 The inverse, which is why the identifier is in the schema at all.
         * A URL-only lookup now misses — so an installation without the
         * stable identifier would have created a second repository here and
         * left the first one attached to a name nobody fetches.
         */
        $this->assertNull(
            Repository::locate(Provider::GitHub, 'github.com', null, 'github.com/acme/old-name'),
        );
    }

    /**
     * A URL reused by a **different** repository is not a rename.
     *
     * Deleting `acme/docs` and creating a new repository with the same name
     * is a real provider workflow. Linking the two would hand the new
     * repository's builds to the old one's components.
     */
    public function test_a_reused_url_with_a_different_identifier_is_refused(): void
    {
        $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://github.com/acme/docs.git',
            providerRepoId: '1296269',
        );

        // 🛑 Its own identifier, not `git_url.malformed`, which means an address that will not parse (RM-793, B15-8).
        try {
            $this->connector->connect(
                organisationId: $this->organisation->id,
                url: 'https://github.com/acme/docs.git',
                providerRepoId: '9999999',
            );
            $this->fail('a reused address was linked to the old repository');
        } catch (SourceRefused $refused) {
            $this->assertSame(SourceRejection::AddressReused, $refused->rejection);
            $this->assertSame('source.address_reused', $refused->identifier());
        }
    }

    /**
     * 🛑 Connecting a repository again with another account is the person's
     * act, with the old and new account named. It was the system's, naming
     * nobody (RM-793, B15-6).
     */
    public function test_reconnecting_with_another_account_names_who_did_it(): void
    {
        $first = $this->credentialFor(Provider::GitHub, 'github.com');
        $second = $this->credentialFor(Provider::GitHub, 'github.com');
        $person = Uuid::v7();

        $repository = $this->connector->connect($this->organisation->id, 'https://github.com/acme/handbook', credential: $first);
        $this->connector->connect($this->organisation->id, 'https://github.com/acme/handbook', credential: $second, actorId: $person);

        $audit = DB::table('audit_events')->where('action', 'repository.reconciled')->where('subject_id', $repository->id)->sole();
        $payload = json_decode((string) $audit->payload, true);

        $this->assertSame('user', $audit->actor_type);
        $this->assertSame($person, $audit->actor_id);
        $this->assertSame(Uuid::toText($first->id), $payload['credential_from'] ?? null);
        $this->assertSame(Uuid::toText($second->id), $payload['credential_to'] ?? null);
    }

    /**
     * A repository attached before its provider was recognised carries no
     * identifier. The first connect that supplies one **learns** it rather
     * than creating a second row.
     */
    public function test_a_stable_identifier_is_learned_rather_than_duplicated(): void
    {
        $first = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://git.acme.test/acme/docs.git',
        );

        $this->assertNull($first->provider_repo_id);
        $this->assertSame(Provider::Generic, $first->provider);

        $second = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://git.acme.test/acme/docs.git',
            provider: Provider::Gitea,
            providerRepoId: '42',
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame('42', $second->provider_repo_id);
        $this->assertSame(1, Repository::query()->count());
    }

    /**
     * 🛑 The identifier is unique **per instance**, which is the first of the
     * three defects ADR 0009 found in §10.2's key as written.
     *
     * Two self-hosted Gitea servers both have a repository 42. Under
     * `UNIQUE (provider, provider_repo_id)` the second would have been
     * unattachable.
     */
    public function test_the_same_identifier_on_two_instances_is_two_repositories(): void
    {
        $acme = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://git.acme.test/team/docs.git',
            provider: Provider::Gitea,
            providerRepoId: '42',
        );

        $other = $this->connector->connect(
            organisationId: $this->organisation->id,
            url: 'https://git.other.test/team/docs.git',
            provider: Provider::Gitea,
            providerRepoId: '42',
        );

        $this->assertNotSame($acme->id, $other->id);
        $this->assertSame(2, Repository::query()->count());
    }

    /** The canonicalisation ADR 0009 requires, per provider shape. */
    public function test_provider_identifiers_are_canonicalised_before_storage(): void
    {
        $this->assertSame('42', Provider::GitHub->canonicaliseIdentifier('0042'));
        $this->assertSame('42', Provider::Gitea->canonicaliseIdentifier(' 42 '));
        $this->assertNull(Provider::GitHub->canonicaliseIdentifier('not-a-number'));
        $this->assertNull(Provider::GitHub->canonicaliseIdentifier('0'));

        $this->assertSame(
            '585074de-7b60-4fd1-81ed-e0bc7fafbda5',
            Provider::BitbucketCloud->canonicaliseIdentifier('{585074DE-7B60-4FD1-81ED-E0BC7FAFBDA5}'),
        );
        $this->assertSame(
            '585074de-7b60-4fd1-81ed-e0bc7fafbda5',
            Provider::BitbucketCloud->canonicaliseIdentifier('585074de-7b60-4fd1-81ed-e0bc7fafbda5'),
        );
        $this->assertNull(Provider::BitbucketCloud->canonicaliseIdentifier('1296269'));

        // A generic remote has none, and §8.3.8's URL path carries it.
        $this->assertNull(Provider::Generic->canonicaliseIdentifier('anything'));
    }

    /** Creates a project, a version, a component, a mount and the source row. */
    private function attachProject(string $slug, Repository $repository, string $sourcePath): Component
    {
        $project = Project::query()->create([
            'slug' => $slug.'-'.bin2hex(random_bytes(3)),
            'name' => ucfirst($slug),
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $component = Component::query()->create([
            'key' => $slug.'-'.bin2hex(random_bytes(3)),
            'name' => ucfirst($slug),
            'min_access' => 'public',
        ]);

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();

        $this->connector->attach($repository, $component, $sourcePath);

        return $component;
    }

    /**
     * 🛑 git sends a repository's credential to whatever host its address
     * names. One stored for another host is refused, and nothing is connected.
     */
    public function test_a_credential_for_another_host_is_refused(): void
    {
        $credential = $this->credentialFor(Provider::GitHub, 'github.com');

        try {
            $this->connector->connect($this->organisation->id, 'https://git.acme.test/acme/docs', credential: $credential);
            $this->fail('a github.com token was given to git.acme.test');
        } catch (SourceRefused $refused) {
            $this->assertSame(SourceRejection::CredentialForAnotherHost, $refused->rejection);
        }

        $this->assertSame(0, Repository::query()->count());
    }

    /** A self-hosted server's name says nothing about what runs on it; its credential does. */
    public function test_a_credential_says_which_provider_a_self_hosted_server_is(): void
    {
        $credential = $this->credentialFor(Provider::BitbucketServer, 'git.acme.test');

        $repository = $this->connector->connect($this->organisation->id, 'https://git.acme.test/scm/DOCS/handbook', credential: $credential);

        $this->assertSame(Provider::BitbucketServer, $repository->provider);
        $this->assertSame($credential->id, $repository->credential_id);
    }

    /**
     * 🛑 RM-581 (§8.3.6): a self-hosted repository first connected with no
     * account is stored as generic, and connecting it again with one, as the
     * guide says to, tells DocUp what it is. It stayed generic, so its
     * webhook expected DocUp's signature, the provider sent its own, and
     * every push was refused.
     */
    public function test_connecting_again_with_an_account_says_what_a_generic_repository_is(): void
    {
        $public = $this->connector->connect($this->organisation->id, 'https://git.acme.test/scm/DOCS/handbook');
        $this->assertSame(Provider::Generic, $public->provider);
        $public->forceFill(['webhook_state' => 'provisioned'])->save();

        $credential = $this->credentialFor(Provider::BitbucketServer, 'git.acme.test');
        $again = $this->connector->connect($this->organisation->id, 'https://git.acme.test/scm/DOCS/handbook', credential: $credential);

        $this->assertSame($public->id, $again->id, 'connecting again made a second repository');
        $this->assertSame(Provider::BitbucketServer, $again->refresh()->provider, '🛑 the repository stayed generic');
        $this->assertSame('unprovisioned', $again->webhook_state, 'its webhook is set up again for the provider it is');
        $this->assertSame(1, Repository::query()->count());

        // And a known provider is never changed by a later connection.
        $other = $this->credentialFor(Provider::GitLab, 'git.acme.test');
        $this->assertSame(Provider::BitbucketServer, $this->connector->connect($this->organisation->id, 'https://git.acme.test/scm/DOCS/handbook', credential: $other)->refresh()->provider);
    }

    /**
     * 🛑 RM-582 (§8.3.2): a disconnected repository can be connected again.
     * It is only soft-deleted and kept its unique keys, so connecting it
     * again inserted a second row and failed with a 500 until the purge.
     */
    public function test_a_disconnected_repository_is_connected_again(): void
    {
        $first = $this->connector->connect($this->organisation->id, 'https://git.acme.test/acme/again');
        $first->forceFill(['webhook_state' => 'provisioned'])->save();
        $first->delete();

        $again = $this->connector->connect($this->organisation->id, 'https://git.acme.test/acme/again');

        $this->assertSame($first->id, $again->id, 'a second row was made');
        $this->assertFalse($again->refresh()->trashed());
        $this->assertSame('unprovisioned', $again->webhook_state, 'its webhook is set up again');
    }

    private function credentialFor(Provider $provider, string $host): RepositoryCredential
    {
        return app(CredentialVault::class)->store(
            $this->organisation->id,
            CredentialKind::PersonalAccessToken,
            $provider,
            $host,
            'A token',
            ['token' => 'test-token'],
        );
    }
}
