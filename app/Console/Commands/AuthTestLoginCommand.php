<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\CredentialTestLogin;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcTestLogin;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:auth:test-login` — §8.12.19's human test login (Phase 42, RM-2,
 * RM-22): for an OIDC binding, start it and print the URL to sign in at; for
 * a share-link, reader-token or password binding, check a credential issued
 * on it, read from standard input, with the driver's own code.
 *
 * 🛑 **The command starts it; a person finishes it.** It prints the provider
 * URL; the operator named by `--as` opens it in a browser and signs in, and
 * the shared callback records them as the binding's verifier. Nothing here
 * can complete the login, because a test login a script can complete proves
 * only that the script works.
 */
final class AuthTestLoginCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:auth:test-login
        {binding : The binding UUID}
        {--as= : The e-mail of the operator who will sign in (required)}
        {--credential : For a share-link or reader-token binding: read a credential issued on it from standard input}
        {--password : Also read a password from standard input (a passworded link, or a password binding)}
        {--json : Machine-readable output}';

    protected $description = 'Run a binding\'s human test login: print the OIDC URL to open, or check a credential (§8.12.19)';

    /**
     * Run a binding's human test login: print the OIDC URL to open, or check a credential
     * (§8.12.19).
     */
    public function handle(
        Bindings $bindings,
        OidcTestLogin $testLogins,
        CredentialTestLogin $credentialTests,
        OrganisationContext $context,
    ): int {
        $id = Uuid::tryToBytes((string) $this->argument('binding'));
        $email = $this->option('as');
        $operator = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if ($id === null || $operator === null) {
            $this->components->error('name the binding by its UUID, and the operator who will sign in with --as');

            return self::INVALID;
        }

        $binding = $bindings->byId($id);

        if ($binding === null || $binding->organisationId === null) {
            $this->components->error('no binding '.$this->argument('binding'));

            return self::FAILURE;
        }

        if ($binding->type !== 'oidc') {
            $credential = $this->option('credential') ? $this->readSecret('credential') : null;
            $password = $this->option('password') ? $this->readSecret('password') : null;

            try {
                $context->withinOrganisation(
                    $binding->organisationId,
                    fn () => $credentialTests->attempt($id, $operator, $credential, $password, null),
                );
            } catch (BindingRefused $refused) {
                $this->components->error($refused->identifier().': '.$refused->getMessage());

                return self::FAILURE;
            }

            $this->components->info('test login passed; '.$binding->name.' may now be made active');

            return self::SUCCESS;
        }

        try {
            $started = $context->withinOrganisation(
                $binding->organisationId,
                fn (): array => $testLogins->begin($id, $operator),
            );
        } catch (BindingRefused|OidcRefused $refused) {
            $this->components->error(($refused instanceof OidcRefused ? $refused->rejection->value : $refused->identifier()).': '.$refused->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->emitJson(['url' => $started['url'], 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $started['expires_at'])]);

            return self::SUCCESS;
        }

        $this->line('Open this in a browser and sign in, within ten minutes:');
        $this->newLine();
        $this->line('  '.$started['url']);
        $this->newLine();
        $this->line('Then: docup:auth:transition '.Uuid::toText($id).' active');

        return self::SUCCESS;
    }
}
