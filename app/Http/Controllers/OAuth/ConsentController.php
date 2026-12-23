<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Branding\CredentialPageBranding;
use App\Exceptions\OAuthError;
use App\OAuth\AuthorizationCodes;
use App\OAuth\AuthorizationRequest;
use App\OAuth\AuthorizationRequests;
use App\OAuth\ClientApprovals;
use App\OAuth\ClientDirectory;
use App\OAuth\ClientIdentifier;
use App\OAuth\Grants;
use App\OAuth\OAuthClient;
use App\OAuth\PendingAuthorization;
use App\OAuth\PendingAuthorizations;
use App\OAuth\SignInPages;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.11's consent screen: "Consent is never skipped."
 *
 * It names the client and the host its identifier is on, because a client
 * chooses its own name and cannot choose its host; the host the answer goes
 * to; the organisation; what the client may read, and for how long; and that
 * what it reads is sent to the client's own service.
 *
 * A client the organisation has not approved never reaches that screen. Its
 * reader is told it awaits approval, and the administrators are asked once.
 */
final readonly class ConsentController
{
    /**
     * @param  PendingAuthorizations  $pending  this browser's request, claimed by its reader
     * @param  AuthorizationRequests  $requests  checks the request again on every visit
     * @param  ClientDirectory  $clients  whether the organisation lets readers connect the client
     * @param  ClientApprovals  $approvals  asks the administrators
     * @param  AuthorizationCodes  $codes  issues the code, only from {@see self::store()}
     */
    public function __construct(
        private PendingAuthorizations $pending,
        private AuthorizationRequests $requests,
        private ClientDirectory $clients,
        private ClientApprovals $approvals,
        private AuthorizationCodes $codes,
    ) {}

    /** Show the consent screen, or why it cannot be shown yet. */
    public function show(Request $request): Response
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof Response) {
            return $resolved;
        }

        [$pending, $authorization] = $resolved;

        if (! $this->clients->isAllowed($authorization->client->id, $authorization->organisation)) {
            return $this->notApproved($request, $pending, $authorization);
        }

        $seconds = Grants::lifetimeSeconds($authorization->organisation, $pending->reader?->sessionSeconds);
        $days = intdiv($seconds, 86400);

        return $this->page($request, $authorization, 'OAuth/AgentConsent', [
            // Where the answer is sent: a second name the client did not choose freely.
            'redirectHost' => $redirect = (string) parse_url($authorization->redirectUri, PHP_URL_HOST),
            'onDevice' => in_array($redirect, OAuthClient::LOOPBACK_HOSTS, true),
            'lasts' => $days >= 1 ? ['unit' => 'days', 'count' => $days] : ['unit' => 'hours', 'count' => max(1, intdiv($seconds, 3600))],
            'csrfToken' => $request->session()->token(),
            't' => __('auth.agent_consent'),
        ]);
    }

    /** The reader's answer: a code for the client, or `access_denied`. */
    public function store(Request $request): Response
    {
        $resolved = $this->resolve($request);

        if ($resolved instanceof Response) {
            return $resolved;
        }

        [$pending, $authorization] = $resolved;

        // 🛑 Agreement is the exact word the button sends; anything else is a refusal.
        if ($request->input('decision') !== 'allow') {
            return SignInPages::redirect($this->pending->decline($pending));
        }

        // Again, because an administrator may have refused it while the page was open.
        if (! $this->clients->isAllowed($authorization->client->id, $authorization->organisation)) {
            return SignInPages::redirect(route('oauth.consent', absolute: false));
        }

        $url = $this->pending->issue($pending, $authorization, $this->codes);

        return $url === null ? SignInPages::expired() : SignInPages::redirect($url);
    }

    /**
     * This browser's claimed request, checked again, or the answer when there is none.
     *
     * @return array{PendingAuthorization, AuthorizationRequest}|Response
     */
    private function resolve(Request $request): array|Response
    {
        $pending = $this->pending->forBrowser($request);

        if ($pending === null || $pending->reader === null) {
            return SignInPages::expired();
        }

        try {
            $authorization = $this->requests->resume($request, $pending);
        } catch (OAuthError) {
            return SignInPages::unavailable();
        }

        return $authorization === null ? SignInPages::expired() : [$pending, $authorization];
    }

    /**
     * Ask the administrators once, or say that they refused. A refusal ends
     * the request here, on DocUp's own page.
     */
    private function notApproved(Request $request, PendingAuthorization $pending, AuthorizationRequest $authorization): Response
    {
        $refused = $this->approvals->state($authorization->client->id, $authorization->organisation) === 'refused';

        if ($refused) {
            $this->pending->refuse($pending, 'The organisation does not allow this application.');
        } else {
            $this->approvals->request($authorization->organisation, $authorization->client);
        }

        return $this->page($request, $authorization, 'OAuth/AgentAwaitingApproval', [
            'refused' => $refused,
            'again' => route('oauth.consent', absolute: false),
            't' => __('auth.agent_approval'),
        ]);
    }

    /** @param  array<string, mixed>  $props */
    private function page(Request $request, AuthorizationRequest $authorization, string $component, array $props): Response
    {
        $page = Inertia::render($component, $props + [
            'client' => $authorization->client->name,
            // Null for a client an administrator registered: it has no address to show.
            'host' => ClientIdentifier::host($authorization->client->id),
            'organisation' => $authorization->organisation->name,
            'branding' => CredentialPageBranding::resolve()->toProps(),
        ])->toResponse($request);
        $page->headers->set('Cache-Control', 'private, no-store');
        $page->headers->set('Referrer-Policy', 'no-referrer');

        return $page;
    }
}
