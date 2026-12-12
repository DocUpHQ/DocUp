<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\Exceptions\TokenRejected;
use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Support\Uuid;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * `docup:tokens:create` — mint an API token for a person (§8.13.6; Phase 42,
 * O-01, RM-22).
 *
 * Until Phase 42 a token could be minted only with a token, so a new
 * installation could never get its first one by supported means. 🛑 The
 * mint is {@see ApiTokens::mint()}'s, unchanged: the token never exceeds the
 * person it belongs to, never carries an installation-administrative
 * capability, and its plaintext is printed once and stored only hashed.
 */
final class TokensCreateCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:tokens:create
        {email : Whose token it is}
        {organisation : The organisation, as its UUID or slug}
        {--capability=* : A capability, e.g. project.view (at least one)}
        {--name=cli : A name the token will be listed by}
        {--expires= : When it stops working (any date PHP understands)}
        {--json : Machine-readable output}';

    protected $description = 'Mint an API token for a person, printing it once (§8.13.6)';

    /** Mint an API token for a person, printing it once (§8.13.6). */
    public function handle(ApiTokens $tokens, OrganisationContext $context): int
    {
        $user = $this->resolveUser((string) $this->argument('email'));
        $organisation = $this->resolveOrganisation($context, (string) $this->argument('organisation'));

        if ($user === null || $organisation === null) {
            return self::FAILURE;
        }

        $capabilities = [];

        foreach ($this->listOption('capability') as $value) {
            $capability = Capability::tryFrom($value);

            if ($capability === null) {
                $this->components->error('no capability "'.$value.'"');

                return self::INVALID;
            }

            $capabilities[] = $capability;
        }

        $expires = $this->option('expires');

        try {
            [$token, $plaintext] = $tokens->mint(
                user: $user,
                organisation: $organisation,
                name: (string) $this->option('name'),
                capabilities: $capabilities,
                expiresAt: is_string($expires) && $expires !== '' ? Carbon::parse($expires, 'UTC') : null,
            );
        } catch (TokenRejected $rejected) {
            $this->components->error($rejected->identifier().': '.$rejected->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->emitJson(['id' => Uuid::toText($token->id), 'token' => $plaintext]);

            return self::SUCCESS;
        }

        $this->components->info('token minted for '.$user->email);
        $this->line('  token (shown once): '.$plaintext);

        return self::SUCCESS;
    }
}
