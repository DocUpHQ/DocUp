<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Source;

use App\Auth\OrganisationContext;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Organisation;
use App\Models\Repository;
use App\Source\GitLogins;
use App\Source\Provider;
use App\Versions\RefSync;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * A repository's stored credential as the login git sends (§8.3.1, §8.3.3,
 * §8.5.7; RM-286).
 */
final class GitLoginsTest extends TestCase
{
    use DatabaseTransactions;

    private const string TOKEN = 'test-token-for-a-private-repository';

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create([
            'name' => 'Private Co',
            'slug' => 'private-'.bin2hex(random_bytes(4)),
        ]);
        $context->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** @param  array<string, string>  $payload */
    #[DataProvider('logins')]
    public function test_a_token_becomes_a_login(Provider $provider, CredentialKind $kind, array $payload, string $username): void
    {
        $login = app(GitLogins::class)->for($this->repository($provider, 'git.example.org', $kind, $payload));

        $this->assertSame("username={$username}\npassword=".self::TOKEN."\n", $login?->helperAnswer());
        $this->assertSame('Basic '.base64_encode($username.':'.self::TOKEN), $login->authorization());
    }

    /** @return iterable<string, array{0: Provider, 1: CredentialKind, 2: array<string, string>, 3: string}> */
    public static function logins(): iterable
    {
        $token = ['token' => self::TOKEN];

        yield "GitHub's own name for a token" => [Provider::GitHub, CredentialKind::PersonalAccessToken, $token, 'x-access-token'];
        yield "GitLab's" => [Provider::GitLab, CredentialKind::PersonalAccessToken, $token, 'oauth2'];
        yield 'the username the operator gave' => [Provider::GitLab, CredentialKind::PersonalAccessToken, [...$token, 'username' => 'docup'], 'docup'];
        yield 'a token from a sign-in' => [Provider::GitHub, CredentialKind::OAuth, ['access_token' => self::TOKEN], 'x-access-token'];
    }

    /** A key is not something git can send over HTTPS, and no credential is no login. */
    public function test_there_is_no_login_without_a_token(): void
    {
        $key = $this->repository(Provider::GitHub, 'github.com', CredentialKind::DeployKey, ['private_key' => 'not-a-real-key']);
        $this->assertNull(app(GitLogins::class)->for($key));
        $this->assertNull($key->credential?->last_used_at, 'a key that cannot be used is not opened');

        $key->forceFill(['credential_id' => null])->save();
        $this->assertNull(app(GitLogins::class)->for($key->refresh()));
    }

    /** 🛑 A token goes to the host it was stored for, whatever a row says. */
    public function test_a_credential_for_another_host_is_not_used(): void
    {
        $repository = $this->repository(Provider::GitHub, 'github.com', CredentialKind::PersonalAccessToken, ['token' => self::TOKEN]);
        $repository->forceFill(['provider_host' => 'git.example.org'])->save();

        $this->assertNull(app(GitLogins::class)->for($repository->refresh()));
        $this->assertNull($repository->credential?->last_used_at, 'and it is not opened to find that out');
    }

    /** The version sync and the poll read a private repository's refs too. */
    public function test_the_sync_reads_a_private_repositorys_refs(): void
    {
        $repository = $this->repository(Provider::GitHub, 'github.com', CredentialKind::PersonalAccessToken, ['token' => self::TOKEN]);
        $commit = str_repeat('a', 40);
        $line = static fn (string $payload): string => sprintf('%04x', strlen($payload) + 4).$payload;

        $transport = (new FakeTransport)->raw(
            'https://github.com/acme/handbook/info/refs?service=git-upload-pack',
            $line("# service=git-upload-pack\n").'0000'.$line("{$commit} refs/heads/main\0\n").'0000',
        );
        $this->app->instance(Transport::class, $transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->stable('github.com', ['140.82.112.3']));

        $refs = app(RefSync::class)->discover($repository);

        $this->assertSame(['main'], array_map(static fn ($ref): string => $ref->name, $refs));
        $this->assertSame(
            'Basic '.base64_encode('x-access-token:'.self::TOKEN),
            $transport->requests[0]['headers']['Authorization'] ?? null,
        );
    }

    /** @param  array<string, string>  $payload */
    private function repository(Provider $provider, string $host, CredentialKind $kind, array $payload): Repository
    {
        $credential = app(CredentialVault::class)->store($this->organisation->id, $kind, $provider, $host, 'Handbook', $payload);

        $repository = new Repository;
        $repository->forceFill([
            'organisation_id' => $this->organisation->id,
            'provider' => $provider,
            'provider_host' => $host,
            'provider_repo_id' => '1',
            'clone_url' => "https://{$host}/acme/handbook",
            'normalised_url' => "https://{$host}/acme/handbook",
            'default_branch' => 'main',
            'credential_id' => $credential->id,
        ])->save();

        return $repository->refresh();
    }
}
