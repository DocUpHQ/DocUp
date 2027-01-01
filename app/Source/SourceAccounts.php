<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Connecting and removing an account at a provider: a token, and the server it
 * is for (§8.3.3).
 *
 * The API and the dashboard both come here, so the two accept the same things
 * and refuse the same things.
 */
final readonly class SourceAccounts
{
    /**
     * Printable ASCII without spaces.
     *
     * 🛑 git's credential protocol is one field a line. A token or a username
     * with a newline in it would add a field of its own, and `host=` is one.
     */
    private const string ONE_WORD = 'regex:/^[\x21-\x7E]+$/D';

    /** @param  CredentialVault  $vault  seals the token (§9.1.7) */
    public function __construct(private CredentialVault $vault) {}

    /**
     * What a request to connect an account must look like.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'provider' => ['required', 'string', Rule::enum(Provider::class)],
            'host' => ['nullable', 'string', 'max:253'],
            'name' => ['required', 'string', 'max:120'],
            'token' => ['required', 'string', 'max:4096', self::ONE_WORD],
            'username' => ['nullable', 'string', 'max:255', self::ONE_WORD],
        ];
    }

    /**
     * Store a token, sealed.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $host  the provider's server, for one that is self-hosted
     * @param  string|null  $username  what git sends beside the token, when the
     *                                 provider's usual name is not the right one
     * @param  string|null  $actorId  raw 16 bytes
     *
     * @throws SourceRefused when the host is not a host name
     */
    public function connect(
        string $organisationId,
        Provider $provider,
        ?string $host,
        string $name,
        #[\SensitiveParameter] string $token,
        ?string $username = null,
        ?string $actorId = null,
    ): RepositoryCredential {
        return $this->vault->store(
            $organisationId,
            CredentialKind::PersonalAccessToken,
            $provider,
            self::hostFor($provider, $host),
            $name,
            $username === null || $username === '' ? ['token' => $token] : ['token' => $token, 'username' => $username],
            actorId: $actorId,
        );
    }

    /**
     * Delete an account and its token.
     *
     * 🛑 Refused while a repository uses it. The foreign key would empty the
     * repository's column instead, and every later build of a private
     * repository would fail at the fetch with nothing to say why.
     *
     * @throws AccountInUse
     */
    public function remove(RepositoryCredential $account, ?string $actorId = null): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($account, $actorId): void {
            $repositories = Repository::query()->where('credential_id', $account->id)->count();

            if ($repositories > 0) {
                throw new AccountInUse($repositories);
            }

            $account->delete();

            Audit::record(
                action: 'credential.removed',
                actorType: ActorType::User,
                organisationId: $account->organisation_id,
                actorId: $actorId,
                subjectType: 'repository_credential',
                subjectId: $account->id,
                payload: ['provider' => $account->provider->value],
            );
        });
    }

    /**
     * The server the token is for.
     *
     * Bitbucket Cloud is one server, so nothing else is accepted for it. GitHub
     * and GitLab have a usual one and can be self-hosted, and the rest are
     * always the operator's.
     *
     * @throws SourceRefused
     */
    private static function hostFor(Provider $provider, ?string $host): string
    {
        $host = strtolower(trim((string) $host));
        $usual = $provider->canonicalHost();

        if ($usual !== null && ($host === '' || $provider === Provider::BitbucketCloud)) {
            return $usual;
        }

        // §8.3.4's own parser, so a host is stored exactly as the address of a
        // repository on it will spell it.
        $url = RepositoryUrl::parse('https://'.$host.'/owner/name');

        if ($url->host !== $host) {
            throw new SourceRefused(SourceRejection::Malformed);
        }

        // The parser's host, equal to the one given but rebuilt from a
        // hostname's alphabet (RM-842): it becomes every API call's address.
        return $url->host;
    }
}
