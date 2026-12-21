<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Bindings;
use App\Branding\CredentialPageBranding;
use App\Exceptions\OAuthError;
use App\OAuth\AgentSignIn;
use App\OAuth\ClientDirectory;
use App\OAuth\PendingAuthorizations;
use App\OAuth\SignInPages;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.8's sign-in choice: how the reader an agent will act for proves who
 * they are.
 *
 * DocUp's own sign-in is always offered, then each of the organisation's
 * active OIDC, SAML and password bindings of installation or organisation
 * scope ({@see Bindings::forAgents()}). A project's own binding is never
 * offered: a grant reaches the organisation, so a project reachable only
 * through its own binding is reachable by agents only with a reader token.
 */
final readonly class AgentSignInController
{
    /**
     * @param  OrganisationContext  $context  crossed deliberately: the reader
     *                                        arrives with no tenant context
     */
    public function __construct(
        private PendingAuthorizations $pending,
        private Bindings $bindings,
        private ClientDirectory $clients,
        private OrganisationContext $context,
    ) {}

    /** Offer the organisation's ways to sign in. */
    public function __invoke(Request $request): Response
    {
        $pending = $this->pending->forBrowser($request);
        $organisation = $pending === null ? null : $this->pending->organisation($pending);

        try {
            $client = $pending === null || $organisation === null || $this->clients->isBlocked($pending->clientId)
                ? null
                : $this->clients->find($pending->clientId, $organisation);
        } catch (OAuthError) {
            return SignInPages::unavailable();
        }

        if ($pending === null || $organisation === null || $client === null) {
            return SignInPages::expired();
        }

        $choices = [['kind' => 'docup', 'name' => '', 'href' => route('oauth.sign_in.docup', absolute: false)]];

        foreach ($this->context->acrossAllOrganisations(fn (): array => $this->bindings->forAgents($organisation->id)) as $binding) {
            $choices[] = ['kind' => $binding->type, 'name' => $binding->name, 'href' => self::leg($binding)];
        }

        $page = Inertia::render('OAuth/AgentSignIn', [
            'client' => $client->name,
            'organisation' => $organisation->name,
            'choices' => $choices,
            'branding' => CredentialPageBranding::resolve()->toProps(),
            't' => __('auth.agent_sign_in'),
        ])->toResponse($request);
        $page->headers->set('Cache-Control', 'private, no-store');

        return $page;
    }

    /**
     * The binding's own sign-in leg, naming it for {@see AgentSignIn::start()}.
     * The route comes from the driver, from an allowlist, never from the
     * binding's free-text type.
     */
    private static function leg(BindingContext $binding): string
    {
        $route = match ($binding->type) {
            'oidc' => 'reader.oidc.start',
            'saml' => 'reader.saml.start',
            default => 'reader.password.create',
        };

        return route($route, [AgentSignIn::PARAMETER => Uuid::toText($binding->id)], absolute: false);
    }
}
