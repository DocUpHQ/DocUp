<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Access\AccessDecision;
use App\Access\AccessLeaf;
use App\Access\AccessSurface;
use App\Access\BreakGlass;
use App\Access\EffectiveAccess;
use App\Access\PolicySimulator;
use App\Access\ReaderContext;
use App\Access\ReaderPolicies;
use App\Auth\Providers\EdgeAssertion;
use App\Auth\Providers\Ldap\DirectoryGroups;
use App\Auth\Providers\ProviderResolver;
use App\Auth\Providers\ReaderPresentation;
use App\Models\Project;
use App\Readers\Grants\GrantMinter;
use App\Readers\Grants\GrantVerifier;
use App\Serving\SnapshotProject;
use App\Unsafe\UnsafeMode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * 🛑 The seam between a request's cookies and §12.3's one decision.
 *
 * {@see ReaderContext} is filled from `docs_sessions` and a verified grant,
 * and that is the whole of this class's job. The reason it is a class
 * rather than a few lines in a controller is that **four surfaces need
 * it** (§8.12.21's proxy, download, search and addons) and a reader
 * established differently on any one of them would be a disclosure on
 * that one.
 *
 * ## 🛑 §8.12.13's two tiers, from one code path
 *
 * > "**Tier A (default):** every documentation request authorised in PHP, bytes
 * > handed off by internal redirect, one signature verification, zero database
 * > round-trips."
 *
 * The ladder is implemented as a preference order over what the request carried,
 * not as two implementations:
 *
 * 1. A **grant** cookie that verifies: one signature, no database. The grant
 *    carries the reader's established level, so a context is reconstructed from
 *    claims this installation signed less than ten minutes ago.
 * 2. Otherwise a **session** cookie: one indexed read, roles re-derived, and a
 *    fresh grant minted if the request is then allowed.
 * 3. Otherwise anonymous.
 *
 * 🛑 And in every one of the three, {@see EffectiveAccess} still
 * decides. §8.12.14 forbids "a public fast path that bypasses an authorisation
 * decision"; a grant shortens the path to the decision's *inputs* and never
 * replaces the decision. The difference is observable: flip a project to private
 * and the next request's grant still verifies, and is still refused, because the
 * epoch moved.
 */
final readonly class ReaderResolver
{
    /**
     * @param  GrantVerifier  $verifier  a grant the request presents
     * @param  GrantMinter  $minter  a grant for an allowed decision
     * @param  ReaderSessions  $sessions  the reader's session, when no grant answers
     * @param  ProviderResolver  $providers  what a binding makes of the credentials
     * @param  BreakGlass  $breakGlass  an open window, read and never opened here
     * @param  DirectoryGroups  $directoryGroups  a directory reader's groups,
     *                                            refreshed as the session ages
     */
    public function __construct(
        private GrantVerifier $verifier,
        private GrantMinter $minter,
        private ReaderSessions $sessions,
        private ProviderResolver $providers,
        /*
         * 🛑 §8.12.20's break-glass, read-only on this path.
         *
         * Injected rather than resolved from the container at the call site so
         * that a test can substitute it, and so that the dependency is visible
         * here: this class reads one more table than it used to, and a reader
         * of the constructor should be able to see that without finding an
         * `app()` call in the middle of a method.
         */
        private BreakGlass $breakGlass,
        /*
         * 🛑 C-15's re-read of a reader's directory groups. Injected for the
         * reason above: the session step now reads one more thing, and may
         * ask the operator's directory, and the constructor should say so.
         */
        private DirectoryGroups $directoryGroups,
        private ReaderPolicies $policies,
    ) {}

    /**
     * Establish the reader from this request's cookies.
     *
     * @param  string|null  $domainId  raw 16 bytes from the resolved snapshot;
     *                                 🛑 null means the host answered nothing,
     *                                 in which case no cookie can establish
     *                                 anything — there is no origin to have
     *                                 been established against
     * @param  int|null  $now  unix seconds; null reads the clock
     */
    public function establish(
        Request $request,
        ?string $domainId,
        SnapshotProject $project,
        AccessSurface $surface = AccessSurface::Proxy,
        ?int $now = null,
    ): EstablishedReader {
        if ($domainId === null) {
            return EstablishedReader::anonymous();
        }

        $now ??= time();
        $epoch = $project->combinedEpoch();

        $presented = self::cookie($request, ReaderCookies::GRANT);
        $grantable = $this->grantCanAnswer($request, $project);

        if ($presented !== null) {
            $grant = $this->verifier->grantFor($presented, $domainId, $epoch, $surface, $now);

            if ($grant !== null) {
                /*
                 * 🛑 The project is checked here and not inside the verifier,
                 * because the verifier does not know what a mount is. One
                 * documentation host may carry mounts from several projects
                 * (§8.7), so a grant minted for project A on this domain must
                 * not establish a reader on project B's mount of the same
                 * domain.
                 */
                if ($grantable && hash_equals($grant->projectId, $project->id)) {
                    return new EstablishedReader(
                        context: $grant->readerContext(),
                        grant: $grant,
                    );
                }
            }

            /*
             * Something was presented and is not usable. Fall through to the
             * session — a stale grant beside a live session is the ordinary
             * case, once every grant TTL — but remember that a credential was
             * refused, because §8.12.23's case (a) turns on it.
             */
            return $this->fromSession(
                $request,
                $domainId,
                $project,
                $now,
                /*
                 * A grant that verified and was only set aside, because this
                 * request needs more than it can say, was not rejected.
                 */
                credentialRejected: $grant === null && $this->verifier->wasMintedFor($presented, $domainId, $project->id),
                grantable: $grantable,
            );
        }

        return $this->fromSession($request, $domainId, $project, $now, credentialRejected: false, grantable: $grantable);
    }

    /**
     * Whether a grant can stand in for the session on this request (RM-429).
     *
     * A grant says who the reader is: their level and the bindings they signed
     * in through. It says nothing about two other things a rule can ask for,
     * and a request that needs either is established in full.
     *
     * - 🛑 **The network.** `{gate}` is true of an address, and the address is
     *   the request's. A grant without it refused every reader of
     *   `all: [gate, binding]` from their second request on. A grant with it
     *   would admit them from anywhere for the rest of its life.
     * - **Another credential in the same request.** A share link or a token
     *   sent beside a grant would be ignored, and the page it opens refused.
     *
     * No grant is minted where none could be used, or every response would set
     * a cookie the next request sets aside.
     */
    private function grantCanAnswer(Request $request, SnapshotProject $project): bool
    {
        return self::cookie($request, ReaderCookies::SHARE) === null
            && self::bearer($request) === null
            && self::password($request) === null
            && ! $this->policies->forProject($project->id, $project->authzEpoch)->usesLeaf(AccessLeaf::Gate);
    }

    /**
     * Mint a grant for an allowed request.
     *
     * 🛑 Called **only** after an allow, and the signature enforces it: the
     * minter refuses a denial outright. Returning cookies rather than setting
     * them keeps this class out of the response, which is what lets the four
     * surfaces attach them in whatever way each one's response is built.
     *
     * @param  string  $domainId  raw 16 bytes
     * @return list<Cookie> the grant, or empty when the request established no
     *                      session to mint against
     */
    public function issue(
        AccessDecision $decision,
        EstablishedReader $reader,
        SnapshotProject $project,
        string $domainId,
        string $versionId,
        string $versionSlug,
        AccessSurface $surface = AccessSurface::Proxy,
        ?int $now = null,
    ): array {
        if (! $reader->needsGrant() || $reader->session === null || ! $decision->allowed) {
            return [];
        }

        /*
         * 🛑 §8.1.5 (A-01): under `DOCUP_UNSAFE_SINGLE_ORIGIN` no
         * grant is minted. Every decision is the public's, so a grant would
         * record a session the decision ignored, for the edge to honour later.
         */
        if (UnsafeMode::SingleOrigin->isOn()) {
            return [];
        }

        /*
         * 🛑 §8.12.20: and none for a break-glass read. Each request inside
         * the window is decided from the session, which is the only path that
         * asks whether the window is still open. A grant would answer the next
         * request with the owner's ordinary level: refused while the window is
         * open, and never recorded as an override (RM-425, RM-428).
         */
        if ($decision->reason->isOverride()) {
            return [];
        }

        /*
         * 🛑 §9.3.2: a page a shared cache may keep never carries a grant
         * (RM-436, CWE-524). RFC 9111 §7.3 lets a cache store a response with
         * its `Set-Cookie`, and one that does would hand this reader's grant to
         * every visitor after them. Nothing is lost: a page everybody may read
         * needs no grant, and the first page that is not public mints one.
         */
        if ($decision->rulePubliclyCacheable) {
            return [];
        }

        /*
         * 🛑 §12.3 and §8.12.16: none where a share link or a reader token
         * admitted the reader (RM-489). A grant carries no path scope, expiry
         * or revocation of the credential behind it, so one minted from a link
         * limited to `/embargo/one/` read the whole version until it expired,
         * and revoking the link changed nothing until then. Such a credential
         * is meant to be checked on every request, and is.
         */
        if ($decision->satisfiedBy?->carriesScope() === true) {
            return [];
        }

        $token = $this->minter->mint(
            decision: $decision,
            reader: $reader->context,
            session: $reader->session,
            domainId: $domainId,
            versionId: $versionId,
            versionSlug: $versionSlug,
            authzEpoch: $project->authzEpoch,
            identityEpoch: $project->identityEpoch,
            permissionEpoch: $project->permissionEpoch,
            surface: $surface,
            now: $now,
        );

        return [ReaderCookies::grant($token)];
    }

    /**
     * Step 2 of the ladder: a session cookie, read once.
     */
    private function fromSession(
        Request $request,
        string $domainId,
        SnapshotProject $project,
        int $now,
        bool $credentialRejected,
        bool $grantable,
    ): EstablishedReader {
        $handle = self::cookie($request, ReaderCookies::SESSION);
        $session = null;
        $sessionRejected = false;

        if ($handle !== null) {
            $session = $this->sessions->resolve($handle, $project->id, $domainId, $now);

            /*
             * 🛑 A session handle this project issued that no longer resolves
             * **is** a rejected credential, even though nothing cryptographic
             * failed. §8.12.23's case (a) names "an expired, revoked or
             * out-of-scope grant, bearer token or share cookie"; a revoked
             * session handle is the same fact, and a reader whose session an
             * administrator ended should be asked to sign in again rather than
             * told the project vanished.
             *
             * 🛑 Only one this project issued (RM-222). An unknown handle, or
             * another project's on a shared hostname, proves nothing about
             * this project, and answering it with a 401 where a path nothing
             * serves answers 404 would be an existence oracle for any cookie
             * value at all. See {@see GrantVerifier::wasMintedFor()}.
             */
            $sessionRejected = $session === null
                && $this->sessions->wasIssued($handle, $project->id, $domainId);
        }

        /*
         * 🛑 C-15: a reader's directory groups are re-read here, before
         * {@see self::establishAs()} derives their level from them — so a group
         * the directory removed is gone from this decision rather than from the
         * next sign-in.
         *
         * Here and not inside `establishAs()`, whose contract is that it
         * performs no writes: §8.12.25's simulator drives it, and a re-read
         * reconciles what it finds. This is the call site that contract points
         * a writer to. It is usually one primary-key read, it asks the
         * directory at most once per grant lifetime, and it never throws.
         */
        if ($session !== null && $session->readerIdentityId !== null) {
            $this->directoryGroups->refresh($session->readerIdentityId, $now);
        }

        $established = $this->establishAs(
            $session,
            $project,
            new ReaderPresentation(
                bearer: self::bearer($request),
                shareSecret: ReaderCookies::shareParts(self::cookie($request, ReaderCookies::SHARE))[0],
                shareProof: ReaderCookies::shareParts(self::cookie($request, ReaderCookies::SHARE))[1],
                /*
                 * 🛑 §8.12.16's password, from the request rather than a
                 * session.
                 *
                 * It is read on **every** request rather than exchanged once
                 * for a cookie, which is a deliberate difference from the share
                 * link. A share link's secret is in a URL and has to leave it;
                 * a password is typed, and converting it to a long-lived cookie
                 * would mean storing a reusable credential in the browser for a
                 * secret the operator can only rotate by telling everybody.
                 *
                 * 🛑 The parameter is namespaced for the reason
                 * {@see \App\Http\Middleware\ConvertShareLink::PARAMETER} is: a
                 * bare `password` would collide with a generator's own form
                 * handling, and a collision here means somebody's search box
                 * being treated as a credential.
                 */
                password: self::password($request),
                /*
                 * 🛑 `$request->ip()`, never a header. §8.9.4 forbids a trusted
                 * request header anywhere in the request path, so this is the
                 * `TrustProxies`-resolved address and not `X-Forwarded-For` as
                 * sent — the same source
                 * {@see \App\Http\Middleware\OnlyFromLoopback} reads, and for
                 * the same reason.
                 */
                remoteAddress: $request->ip(),
                /*
                 * 🛑 §8.12.4's "facts only the TLS terminator can establish",
                 * for `mtls` and `header_trust`. The whole of the safety is in
                 * {@see EdgeAssertion::from()}: a request that did not arrive
                 * through a hop this installation declared its own yields
                 * {@see EdgeAssertion::none()}, so a forged certificate or
                 * identity header is not refused later by a driver — it never
                 * becomes an assertion at all.
                 */
                edge: EdgeAssertion::from($request),
            ),
            credentialRejected: $credentialRejected || $sessionRejected,
        );

        return $grantable ? $established : $established->withoutGrant();
    }

    /**
     * What a session is on each of several projects, for
     * {@see self::establishAs()} to use in place of a read per project.
     *
     * Reads only, as `establishAs()` does.
     *
     * @param  list<Project>  $projects
     */
    public function knownOn(SessionRecord $session, array $projects): KnownReader
    {
        return new KnownReader(
            sessionId: $session->id,
            contexts: $this->sessions->contextsFor($session, $projects),
            breakGlass: $session->userId === null
                ? []
                : $this->breakGlass->activeForEach($session->userId, array_map(static fn (Project $project): string => $project->id, $projects)),
            bindingId: $this->sessions->bindingFor($session),
        );
    }

    /**
     * 🛑 The merge of a session and every binding in scope, with **no request
     * in sight**.
     *
     * Everything above this line is about what a request carried; everything
     * below is about what those credentials mean. The split is here rather than
     * nowhere because §8.12.25's policy simulator needs the second half and
     * must not have the first: an operator asking "as this identity, on this
     * URL" has no cookies to read, and a simulator that built its own
     * {@see ReaderContext} would be a second answer to the question §17 insists
     * has one.
     *
     * So {@see PolicySimulator} calls this with a
     * {@see SessionRecord} it assembled from stored facts and a presentation of
     * the credentials the operator chose to hypothesise. Every merge rule —
     * §8.12.19's degraded short-circuit, the session floor, the leaf union,
     * §12.3's per-leaf scopes — runs here and nowhere else, so the simulator
     * cannot drift from the serving path by construction rather than by
     * discipline.
     *
     * 🛑 **This method performs no writes and must not acquire any.** The
     * drivers it drives are read-only today (no rate-limit slot, no use count,
     * no audit row), which is what makes it safe for a simulation to run the
     * real thing. A driver that later wants to record something must record it
     * at its own call site in `App\Http\Controllers\Readers` and not
     * here, or every simulation becomes a write.
     *
     * @param  SessionRecord|null  $session  null for a reader with no session,
     *                                       which is the anonymous and
     *                                       credential-only cases both
     * @param  int|null  $now  unix seconds; null for now. The simulator passes
     *                         the instant it simulates (RM-217)
     * @param  KnownReader|null  $known  what {@see self::knownOn()} read for this session,
     *                                   where the caller asks about several projects
     */
    public function establishAs(
        ?SessionRecord $session,
        SnapshotProject $project,
        ReaderPresentation $presented,
        bool $credentialRejected,
        ?int $now = null,
        ?KnownReader $known = null,
    ): EstablishedReader {
        /*
         * 🛑 **The bindings run even when a session resolved.**
         *
         * The obvious shape is "session, or else providers", and it is wrong:
         * §12.3 lets a rule name a specific binding, so a dashboard member who
         * also holds a share link for `/internal/` must satisfy *both* leaves
         * or a rule naming `{share}` would refuse them. And §8.12.19's degraded
         * check has to run whatever else succeeded, or a project with a healthy
         * portal and a broken IdP would serve from the portal and never report
         * the IdP.
         *
         * So the session supplies the **floor** — `members`, which no driver
         * can reach on its own — and the providers add leaves on top.
         */
        $sessionContext = $session === null ? null : ($known?->contextOn($session, $project->id) ?? $this->sessions->contextFor($session, null, $now));

        /*
         * 🛑 §8.12.20's break-glass window, resolved here because this is
         * where the session is known — and therefore the only place that
         * knows which **dashboard user** is reading.
         *
         * 🛑 Asked only when the session carries a `userId`, which is set
         * for a dashboard member's handoff session and null for a reader
         * identity and for no session at all. Neither of those can hold a
         * grant, so asking would be one index seek per request for every reader
         * on the installation to answer a question whose answer is always null.
         *
         * 🛑 A read, not a write, so the promise in this method's docblock
         * holds: §8.12.25's simulator drives this path too, and it reports an
         * override exactly as a live request would — which is the honest
         * answer to "as this identity, on this URL".
         */
        $breakGlassId = $session?->userId === null
            ? null
            : ($known === null ? $this->breakGlass->activeFor($session->userId, $project->id) : $known->breakGlassOn($project->id));

        $outcome = $this->providers->resolve($project, $presented->withSession(
            $sessionContext?->subject,
            /*
             * 🛑 §12.3 lets a rule name a specific binding, so a
             * session-backed leaf has to say *which* one vouched for it —
             * otherwise `{"driver": "portal_session"}` and
             * `{"driver": "oidc"}` would both be satisfied by any session, and
             * a project could not write one rule per audience.
             *
             * Null for a member, which is what makes `oidc` refuse them.
             */
            $session === null ? null : ($known === null ? $this->sessions->bindingFor($session) : $known->bindingId),
        ));

        /*
         * 🛑 §8.12.19's branded 503, carried on the established reader rather
         * than thrown. The decision function must still run — §8.12.14 forbids
         * a path that bypasses it — and the controller is what turns this into
         * a response, because only the controller knows how to render one.
         */
        if ($outcome->degraded) {
            return new EstablishedReader(
                // RM-483: degraded, so every surface's decision refuses with 503.
                context: ReaderContext::degraded(),
                session: $session,
                credentialRejected: $credentialRejected,
                degradedBinding: $outcome->degradedBinding,
            );
        }

        /*
         * 🛑 The session is passed **whole**, not just its level. See
         * {@see ProviderOutcome::toReaderContext()}: taking only the level
         * would lose the `{binding}` leaf a dashboard member holds on a project
         * with no bindings configured, which is the case §17 requires to
         * keep working.
         */
        $context = $outcome->toReaderContext($sessionContext, $breakGlassId);

        /*
         * 🛑 §8.12.23 case (a), for the two credentials the providers never see
         * (RM-222). A refused grant or session handle reached the decision
         * only on EstablishedReader, which EffectiveAccess does not read, so a
         * reader whose session had been revoked got the 404 and was never
         * asked to sign in again.
         *
         * Only when nothing else identified the reader. A grant refused under
         * a live session is routine: grants live ten minutes and the session
         * re-derives the reader. That reader is identified, so a refusal is
         * about their level, and it stays the 404 (reader-012).
         */
        if ($credentialRejected && ! $context->isAuthenticated()) {
            $context = $context->withCredentialRejected();
        }

        return new EstablishedReader(
            context: $context,
            session: $session,
            credentialRejected: $credentialRejected,
        );
    }

    /**
     * §8.12.16's `Authorization: Bearer` reader token.
     *
     * 🛑 Parsed strictly: the scheme is compared case-insensitively because RFC
     * 9110 makes it so, and anything other than exactly one `Bearer` token is
     * nothing. A lenient parse here would be a parse an attacker chooses the
     * shape of.
     */
    /**
     * §8.12.16's submitted password.
     *
     * 🛑 Taken from `input()`, so a POST body and a query string both work —
     * and the credential page P23 does not build will POST it. Read as a
     * string or not at all: an array submitted under this name would otherwise
     * reach `Hash::check()` as `"Array"` and be compared against a real hash.
     */
    public const string PASSWORD_PARAMETER = 'docup_password';

    private static function password(Request $request): ?string
    {
        return ReaderInput::string($request->input(self::PASSWORD_PARAMETER));
    }

    private static function bearer(Request $request): ?string
    {
        $header = ReaderInput::string($request->headers->get('Authorization'));

        if ($header === null) {
            return null;
        }

        if (preg_match('/^Bearer ([A-Za-z0-9._~+\/-]+=*)$/i', trim($header), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * One cookie's value, or null.
     *
     * 🛑 Read through `$request->cookies` (Symfony's bag) rather than Laravel's
     * `Cookie` facade, because the documentation origin has no
     * `EncryptCookies` middleware and must not: §8.12.11 refuses a
     * framework-encrypted grant outright, since "a Laravel-encrypted cookie can
     * only be verified by PHP, foreclosing edge authorisation". Reading the raw
     * bag is what makes this code honest about that — it is the same value the
     * edge sees.
     */
    private static function cookie(Request $request, string $name): ?string
    {
        return ReaderInput::string($request->cookies->get($name));
    }
}
