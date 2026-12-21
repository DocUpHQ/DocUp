<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Models\Domain;
use App\Models\Project;
use App\Models\ReaderIdentity;
use App\OAuth\AgentSignIn;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The half of a reader's SSO sign-in (§8.12.18) that is the same for every
 * protocol: what a start request is for, and the handoff that ends a callback.
 *
 * 🛑 One copy, because both halves are a security boundary (RM-168). The OIDC
 * and SAML controllers each carried their own, and a check added to one and
 * not the other would leave one protocol conducting a login the other
 * refuses.
 *
 * 🛑 Every refusal here is `null`, and each controller answers `null` with
 * §8.12.23's {@see ReaderRejection::notFound()}. So no refusal can be told
 * from another, or one protocol's from the other's.
 */
final readonly class ReaderSso
{
    /**
     * @param  OrganisationContext  $context  crossed deliberately: a reader
     *                                        arrives with no organisation, and
     *                                        the domain row is what names one
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private Bindings $bindings,
        private OrganisationContext $context,
        private ReaderHandoff $handoff,
        private AgentSignIn $agents,
    ) {}

    /**
     * What a start request is for, or null when anything about it is wrong.
     *
     * The reader brings a `domain`, a `challenge` and a `return`. None of the
     * three is trusted as given:
     *
     * - `domain` is an id looked up in `domains`, and a row that cannot serve
     *   is refused, so the return address is the verified host, never the
     *   parameter;
     * - `challenge` is §8.12.10's S256 value, stored and only ever compared;
     * - `return` is normalised by {@see ReaderHandoff::safeReturnPath()}
     *   before it is stored, so a stored path cannot later be replayed as an
     *   origin.
     *
     * @param  string  $bindingType  `oidc` or `saml`: the project's first usable
     *                               binding of that type is the one used
     */
    public function start(Request $request, string $bindingType): ?SsoStart
    {
        /* 🛑 §8.12.23: each read as a string or as nothing; see ReaderInput. */
        $domain = ReaderInput::string($request->query('domain'));
        $challenge = ReaderInput::string($request->query('challenge'));
        $returnPath = ReaderHandoff::safeReturnPath(ReaderInput::string($request->query('return')) ?? '/');

        $domainId = $domain === null ? null : Uuid::tryToBytes($domain);

        if ($domainId === null) {
            return null;
        }

        /*
         * 🛑 The challenge is checked here as well as by `ReaderHandoff::mint()`,
         * because a malformed one would be stored now and refused at the far
         * end of a full round trip through an identity provider — which the
         * reader would experience as "signing in does not work" with nothing
         * to go on.
         */
        if ($challenge === null || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1) {
            return null;
        }

        $domain = $this->context->acrossAllOrganisations(
            static fn (): ?Domain => Domain::query()->whereKey($domainId)->first(),
        );

        if (! $domain instanceof Domain) {
            return null;
        }

        $snapshot = $this->snapshots->load($domain->host);

        if (! $snapshot->servable) {
            return null;
        }

        $match = $snapshot->matchFor($returnPath);

        if ($match === null) {
            return null;
        }

        $project = $match->mount->project;

        /*
         * 🛑 The binding is resolved through §8.12.3, not named by the reader.
         *
         * A `binding` parameter would be an open invitation: a reader could
         * point the flow at another project's provider and have DocUp conduct a
         * login against it. Which provider guards this project is a fact about
         * the project, so it is read from the project.
         */
        foreach ($this->bindings->contextsFor($project->id, $project->organisationId, $project->authzEpoch) as $candidate) {
            if ($candidate->type === $bindingType && $candidate->isUsable()) {
                return new SsoStart(
                    domainId: $domainId,
                    organisationId: $domain->organisation_id,
                    projectId: $project->id,
                    binding: $candidate,
                    challenge: $challenge,
                    returnPath: $returnPath,
                );
            }
        }

        return null;
    }

    /**
     * Where a reader the provider vouched for goes next: §8.12.10's handoff
     * to the documentation origin the exchange began on or, for an agent's
     * reader, back to the browser's pending authorization (§8.24.8).
     *
     * 🛑 The exchange row decides, never the request, and the table's CHECK
     * makes it exactly one destination. One method for both protocols, for
     * this class's reason.
     *
     * @param  array{domain_id: ?string, project_id: ?string, handoff_challenge: ?string, return_path: ?string, oauth_pending_id: ?string}  $exchange
     * @return string|null the URL, or null for §8.12.23's refusal
     */
    public function finish(ReaderIdentity $identity, array $exchange): ?string
    {
        if ($exchange['oauth_pending_id'] !== null) {
            return $this->agents->complete($exchange['oauth_pending_id'], $identity);
        }

        if ($exchange['domain_id'] === null || $exchange['project_id'] === null
            || $exchange['handoff_challenge'] === null || $exchange['return_path'] === null) {
            return null;
        }

        return $this->handOff(
            identity: $identity,
            domainId: $exchange['domain_id'],
            projectId: $exchange['project_id'],
            challenge: $exchange['handoff_challenge'],
            returnPath: $exchange['return_path'],
        );
    }

    /**
     * §8.12.10's handoff for a reader the provider vouched for: the URL that
     * takes them back to the documentation, or null when the domain or the
     * project has gone since the flow began, or the handoff is refused.
     *
     * @param  string  $domainId  raw 16 bytes, from the exchange row
     * @param  string  $projectId  raw 16 bytes, from the exchange row
     * @param  string  $challenge  the exchange row's handoff challenge
     * @param  string  $returnPath  the exchange row's return path
     */
    public function handOff(
        ReaderIdentity $identity,
        string $domainId,
        string $projectId,
        string $challenge,
        string $returnPath,
    ): ?string {
        [$domain, $project] = $this->context->acrossAllOrganisations(
            static fn (): array => [
                Domain::query()->whereKey($domainId)->first(),
                Project::query()->whereKey($projectId)->first(),
            ],
        );

        if (! $domain instanceof Domain || ! $project instanceof Project) {
            return null;
        }

        try {
            /*
             * 🛑 §8.12.10's handoff code, for the identity rather than a user.
             * The challenge is the one the documentation origin stored in its
             * own `__Host-` cookie, so the code is redeemable only by the
             * browser that began the flow — which is what makes this redirect
             * safe to put in a URL.
             */
            $minted = $this->handoff->mint(
                subject: $identity,
                domain: $domain,
                project: $project,
                challenge: $challenge,
                returnPath: $returnPath,
            );
        } catch (HandoffRefused) {
            return null;
        }

        return $minted['url'];
    }

    /**
     * The redirect both halves of the flow answer with.
     *
     * 🛑 `no-store`, because every one of these URLs carries a single-use
     * value: the start's `state` and `nonce`, or its `RelayState`, and the
     * callback's handoff code. A cached 302 would send a second reader into
     * the first one's exchange — which the single-use latch refuses, so the
     * failure is a confusing login rather than a breach, but it is still a
     * redirect nobody should be able to replay.
     */
    public static function redirect(string $url): RedirectResponse
    {
        return (new RedirectResponse($url))->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
