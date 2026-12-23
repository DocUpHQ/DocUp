<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Drivers\PasswordDriver;
use App\Branding\CredentialPageBranding;
use App\Models\Domain;
use App\Models\Project;
use App\OAuth\AgentSignIn;
use App\Readers\HandoffRefused;
use App\Readers\PasswordReaders;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderInput;
use App\Readers\ReaderRejection;
use App\Readers\SignInMethods;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * §8.12.16's credential page for the `password` driver (RM-51 C-05,
 * RM-25 O-04).
 *
 * Before it, a password-protected project had no page: the password was a
 * `docup_password` parameter read on every request, so a browser reader carried
 * the shared secret in every URL. This page checks it once and hands the
 * reader back to the documentation origin with a session, through §8.12.10's
 * handoff, as the LDAP page does.
 *
 * 🛑 **On the dashboard host**, never the documentation host. §8.14.12: "All
 * authentication MUST redirect to the dashboard host with installation
 * branding only, so a tenant-controlled domain can never present a DocUp-styled
 * login form." The documentation origin's 401 links here through
 * `/_/auth/start`; it does not carry a form of its own.
 *
 * 🛑 The structure is {@see LdapSignInController}'s, for that class's reasons,
 * which its docblock gives at length: the pending sign-in lives in the
 * dashboard session so the only reader-controlled value on the POST is the
 * password; a bare GET with no pending sign-in is a 404, so the page does not
 * confirm that a host has a password binding; and every failure renders the
 * same sentence.
 */
final readonly class PasswordSignInController
{
    /** One slot, so a second GET replaces the first. */
    private const string SESSION_KEY = 'reader.password.pending';

    /** {@see LdapSignInController}'s window, for its reason. */
    private const int PENDING_SECONDS = 600;

    /**
     * The longest password this form will hash. Argon2id at §8.12.16's cost is
     * deliberately slow; a megabyte "password" would make it slower on purpose.
     */
    private const int MAX_PASSWORD = 1024;

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  SignInMethods  $methods  which of the project's sign-in methods serves a page
     * @param  OrganisationContext  $context  reads across organisations
     * @param  PasswordReaders  $readers  exchanges a password for a reader session (§8.12.16)
     * @param  ReaderHandoff  $handoff  §8.12.10's handoff between the dashboard and a documentation
     *                                  origin
     * @param  AgentSignIn  $agents  §8.24.8's second destination: an agent's pending authorization
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private SignInMethods $methods,
        private OrganisationContext $context,
        private PasswordReaders $readers,
        private ReaderHandoff $handoff,
        private AgentSignIn $agents,
    ) {}

    /**
     * The form, after the same checks the LDAP page makes.
     *
     * @throws \Throwable only what the framework's session or renderer throws
     */
    public function create(Request $request): SymfonyResponse|InertiaResponse
    {
        /*
         * §8.24.8: an agent's reader, with `agent=<binding>`. The binding is
         * one the pending authorization's organisation offers, or nothing.
         */
        if (AgentSignIn::requested($request)) {
            $agent = $this->agents->start($request, PasswordDriver::type());

            return $agent === null
                ? ReaderRejection::notFound()
                : $this->form($request, $agent->binding, AgentSignIn::PARAMETER);
        }

        /*
         * 🛑 §8.12.23: each value is a non-empty string or none. A `(string)`
         * cast of `?domain[]=x` is "Array to string conversion", which PHP
         * raises as an error and Laravel answers with a 500.
         */
        $domainId = ReaderInput::string($request->query('domain')) ?? '';
        $challenge = ReaderInput::string($request->query('challenge')) ?? '';
        $returnPath = ReaderInput::string($request->query('return')) ?? '/';

        // A retry arrives with nothing in the query; the pending sign-in serves it.
        if ($domainId === '' && $challenge === '') {
            $pending = $request->session()->get(self::SESSION_KEY);

            if (! is_array($pending) || ! self::pendingIsLive($pending)) {
                return ReaderRejection::notFound();
            }

            $domainId = is_string($pending['domain_id'] ?? null) ? $pending['domain_id'] : '';
            $challenge = is_string($pending['challenge'] ?? null) ? $pending['challenge'] : '';
            $returnPath = is_string($pending['return_path'] ?? null) ? $pending['return_path'] : '/';
        }

        $resolved = $this->resolve($domainId, $challenge, $returnPath);

        if ($resolved === null) {
            return ReaderRejection::notFound();
        }

        $request->session()->put(self::SESSION_KEY, [
            'domain_id' => $domainId,
            'challenge' => $resolved['challenge'],
            'return_path' => $resolved['returnPath'],
            'expires_at' => time() + self::PENDING_SECONDS,
        ]);

        /*
         * 🛑 No project name, no organisation name and no binding label.
         * §8.14.12 forbids the first two on a credential page; the third is an
         * operator's name for a project-scoped binding, which would name the
         * project by another route. The binding's optional `hint` is the one
         * thing an operator chose to tell readers here, and it is shown.
         */
        return $this->form($request, $resolved['binding'], null);
    }

    /**
     * The credential form, for either destination.
     *
     * @param  string|null  $agentParameter  set for an agent's reader: the form
     *                                       posts back with the binding named,
     *                                       as it was asked for
     */
    private function form(Request $request, BindingContext $binding, ?string $agentParameter): InertiaResponse
    {
        $hint = $binding->config['hint'] ?? null;

        return Inertia::render('Auth/ReaderSignIn', [
            'label' => '',
            'hint' => is_string($hint) ? $hint : '',
            'action' => self::action($binding, $agentParameter),
            'askUsername' => false,
            'branding' => CredentialPageBranding::resolve()->toProps(),
            'failed' => $request->session()->get('reader.password.failed') === true,
            'csrfToken' => $request->session()->token(),
            // 🛑 §8.22.11's banners are for the installation's own people. A
            // reader can do nothing about them, and they tell an attacker which
            // installation is worth a malicious pull request (RM-785, B39-15).
            'unsafeBanners' => [],
            't' => __('auth.reader_password'),
        ]);
    }

    /**
     * The password, checked once, and §8.12.10's handoff on the way back.
     *
     * @throws \Throwable only what the framework's session throws
     */
    public function store(Request $request): SymfonyResponse
    {
        if (AgentSignIn::requested($request)) {
            return $this->storeForAgent($request);
        }

        $pending = $request->session()->get(self::SESSION_KEY);

        if (! is_array($pending) || ! self::pendingIsLive($pending)) {
            return ReaderRejection::notFound();
        }

        $resolved = $this->resolve(
            domainId: is_string($pending['domain_id'] ?? null) ? $pending['domain_id'] : '',
            challenge: is_string($pending['challenge'] ?? null) ? $pending['challenge'] : '',
            returnPath: is_string($pending['return_path'] ?? null) ? $pending['return_path'] : '/',
        );

        if ($resolved === null) {
            return ReaderRejection::notFound();
        }

        $password = $request->input('password');

        if (! is_string($password) || $password === '' || strlen($password) > self::MAX_PASSWORD) {
            return $this->refuse($request);
        }

        /*
         * 🛑 The driver's own check, throttle included, through
         * {@see PasswordReaders::signIn()}. A locked-out client gets the same
         * sentence as a wrong password: telling them apart would tell a guesser
         * when to stop.
         */
        $identity = $this->readers->signIn($resolved['binding'], $resolved['project'], $password, $request->ip());

        if ($identity === null) {
            return $this->refuse($request);
        }

        try {
            $minted = $this->handoff->mint(
                subject: $identity,
                domain: $resolved['domain'],
                project: $resolved['project'],
                challenge: $resolved['challenge'],
                returnPath: $resolved['returnPath'],
            );
        } catch (HandoffRefused) {
            return ReaderRejection::notFound();
        }

        $request->session()->forget([self::SESSION_KEY, 'reader.password.failed']);

        return (new RedirectResponse($minted['url']))->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * The domain, project, binding and normalised return path, or null.
     *
     * 🛑 Run on both legs, against the stored values: a binding can be
     * disabled between the form and the password, and the second leg is the
     * one that checks a password against it. The binding is resolved through
     * §8.12.3 from the project, never named by the reader.
     *
     * @return array{domain: Domain, project: Project, binding: BindingContext, challenge: string, returnPath: string}|null
     */
    private function resolve(string $domainId, string $challenge, string $returnPath): ?array
    {
        $key = Uuid::tryToBytes($domainId);

        if ($key === null || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1) {
            return null;
        }

        $returnPath = ReaderHandoff::safeReturnPath($returnPath);

        $domain = $this->context->acrossAllOrganisations(
            static fn (): ?Domain => Domain::query()->whereKey($key)->first(),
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

        $snapshotProject = $match->mount->project;

        $project = $this->context->acrossAllOrganisations(
            static fn (): ?Project => Project::query()->whereKey($snapshotProject->id)->first(),
        );

        if (! $project instanceof Project) {
            return null;
        }

        $binding = $this->methods->forPath($snapshot, $returnPath, PasswordDriver::type());

        return $binding === null ? null : [
            'domain' => $domain,
            'project' => $project,
            'binding' => $binding,
            'challenge' => $challenge,
            'returnPath' => $returnPath,
        ];
    }

    /** @param  array<array-key, mixed>  $pending */
    private static function pendingIsLive(array $pending): bool
    {
        $expires = $pending['expires_at'] ?? null;

        return is_int($expires) && $expires > time();
    }

    /**
     * One refusal for every cause, back to the bare form: no challenge in the
     * URL, for {@see LdapSignInController::refuse()}'s reason.
     */
    /**
     * §8.24.8: the password, checked exactly as for a documentation origin,
     * and the reader recorded on the browser's pending authorization instead
     * of handed off.
     *
     * 🛑 The same driver attempt, throttle and password-length cap as the
     * documentation leg: an agent is not a second, softer way to guess a
     * project's password.
     */
    private function storeForAgent(Request $request): SymfonyResponse
    {
        $agent = $this->agents->start($request, PasswordDriver::type());

        if ($agent === null) {
            return ReaderRejection::notFound();
        }

        $password = $request->input('password');

        if (! is_string($password) || $password === '' || strlen($password) > self::MAX_PASSWORD) {
            return $this->refuse($request, $agent->binding);
        }

        $identity = $this->readers->signIn($agent->binding, null, $password, $request->ip(), $agent->pending->organisationId);

        if ($identity === null) {
            return $this->refuse($request, $agent->binding);
        }

        $url = $this->agents->complete($agent->pending->id, $identity);

        if ($url === null) {
            return ReaderRejection::notFound();
        }

        $request->session()->forget('reader.password.failed');

        return (new RedirectResponse($url))->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * Where the form posts: the page itself, naming the binding again for an
     * agent's reader.
     */
    private static function action(BindingContext $binding, ?string $agentParameter): string
    {
        return $agentParameter === null
            ? '/_/auth/password'
            : '/_/auth/password?'.http_build_query([$agentParameter => Uuid::toText($binding->id)], '', '&', PHP_QUERY_RFC3986);
    }

    private function refuse(Request $request, ?BindingContext $agentBinding = null): SymfonyResponse
    {
        $request->session()->flash('reader.password.failed', true);

        return new RedirectResponse($agentBinding === null
            ? route('reader.password.create')
            : self::action($agentBinding, AgentSignIn::PARAMETER));
    }
}
