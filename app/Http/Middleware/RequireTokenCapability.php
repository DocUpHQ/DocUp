<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\Capability;
use App\Auth\RoleResolver;
use App\Models\ApiToken;
use App\Models\Build;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires a capability of both the token and the person who minted it
 * (§8.13.6, §12.1).
 *
 * 🛑 **Both**, and the second half is the one that matters. A token's capability
 * list is a snapshot taken at mint; the holder's roles are live. Checking only
 * the token would mean a token minted by a project admin keeps publishing after
 * that person is removed from the project — the credential outliving the
 * authority it was derived from, which is how a departed contributor keeps
 * write access to a documentation site.
 *
 * §8.13.3 defines a permission epoch for exactly this problem and comparing it
 * per request is still owed (recorded in the Phase 02 build-log entry). Until
 * then, re-resolving the holder's roles on each request is the live check, and
 * it is cheap because {@see RoleResolver} is memoised per request.
 */
final class RequireTokenCapability
{
    /**
     * The route segments {@see self::project()} can find a project through.
     *
     * 🛑 Here rather than only in that method's body because
     * `TokenScopeTest::test_every_project_scoped_api_route_names_a_subject_the_resolver_understands()`
     * reads it and walks the API v3 route table: a route whose capability acts
     * on a project and that names none of these would present a null project,
     * which an organisation-scoped token passes — so the route would ship with
     * §8.13.6's scope unenforced and nothing failing. Adding a segment here
     * without teaching that method about it fails the same test.
     *
     * @var list<string>
     */
    public const PROJECT_BEARING_PARAMETERS = ['project', 'build'];

    /** @param  RoleResolver  $roles  the roles a person holds, as one union over the scope chain */
    public function __construct(private readonly RoleResolver $roles) {}

    /**
     * @param  string  $capability  a {@see Capability} value, from the route definition
     */
    public function handle(Request $request, \Closure $next, string $capability): Response
    {
        $required = Capability::tryFrom($capability);

        if ($required === null) {
            /*
             * A route naming a capability that does not exist is a programming
             * error, and it must not be allowed to read as "permitted". Thrown
             * rather than treated as a denial so it surfaces in CI as the typo
             * it is, instead of as a mysterious 403 in production.
             */
            throw new \ValueError("Route requires unknown capability [{$capability}].");
        }

        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            return $this->forbidden();
        }

        if (! $token->grants($required)) {
            return $this->forbidden();
        }

        $holder = $token->user;

        if (! $holder instanceof User) {
            return $this->forbidden();
        }

        $project = $this->project($request);

        /*
         * 🛑 §8.2.2: **404, never 403.** A route naming a project that does not
         * resolve inside the caller's tenant answers "no such thing" here,
         * before any capability is weighed — otherwise this middleware reports
         * 403 for another organisation's project, and 403 is the answer that
         * confirms the row exists.
         *
         * It was 403 until Phase 03's cross-tenant test caught it, and the
         * reason the slip was easy is that the leak is indirect: a missing
         * project resolves to null, null resolves to the organisation-only
         * capability set, and a project-scoped role is absent from that set — so
         * the denial arrived for a plausible-looking reason that happened to be
         * the wrong one.
         */
        if ($this->addressesAProject($request) && ! $project instanceof Project) {
            return $this->notFound();
        }

        /*
         * 🛑 §8.13.6's token scope, enforced before the holder's roles are
         * resolved. A token narrowed to one project must not cause a role
         * lookup for a project it cannot touch, and the refusal does not
         * depend on who minted it: scope is a property of the credential.
         *
         * 🛑 The comment in {@see \App\Auth\ApiTokens::mint()} claimed this
         * middleware already did it — "the token is re-checked against the
         * specific project on every request, so a project admin's token can
         * publish to their project and nowhere else". It re-checked the
         * *holder's* roles, which for a `project_admin` are project-scoped and
         * so produced the right answer by accident. For an `org_admin` doing
         * the careful thing — minting a narrow token for one project's CI —
         * every project in the organisation was in reach. Corrected in Phase
         * 33 in both places.
         */
        if (! $token->reaches($required->appliesAtScope(), $project)) {
            return $this->outOfScope();
        }

        /*
         * 🛑 Resolved WITH the project, not just the organisation. §12.1's
         * chain is additive over installation → organisation → collection →
         * project, so a `project_writer`'s role row is scoped to the project
         * and an organisation-only resolution cannot see it. Passing null here
         * would have denied every project-scoped role — publishing would have
         * worked only for organisation administrators, which is precisely
         * backwards.
         */
        $held = $this->roles->capabilitiesFor($holder, $project, $token->organisation_id);

        if (! in_array($required, $held, true)) {
            return $this->forbidden();
        }

        return $next($request);
    }

    /** Whether this route names a project at all. */
    private function addressesAProject(Request $request): bool
    {
        return $request->route('project') !== null;
    }

    /**
     * The project this request addresses, if any.
     *
     * 🛑 Does not assume route-model binding has run. Middleware ordering
     * against `SubstituteBindings` has already caught this project out once —
     * see the note in `bootstrap/app.php` about `ResolveOrganisation` — and a
     * capability check that silently sees `null` because it ran too early is
     * the same failure in a worse place. So a bound model is used when present
     * and otherwise the raw value is resolved through the model's **own**
     * binding rule, which keeps one implementation of "slug or UUID" rather
     * than a second copy here.
     */
    private function project(Request $request): ?Project
    {
        $parameter = $request->route('project');

        if ($parameter instanceof Project) {
            return $parameter;
        }

        if (is_string($parameter) && $parameter !== '') {
            $resolved = (new Project)->resolveRouteBinding($parameter);

            return $resolved instanceof Project ? $resolved : null;
        }

        return $this->throughBuild($request);
    }

    /**
     * The project a route that names a **build** is about (§8.5.23).
     *
     * 🛑 Here because §8.13.6's scope is a question about a project and
     * `builds/{build}/cancel` names no project segment. Without this the
     * cancellation route would see a null project, and a project-scoped token
     * would be refused its own project's builds — the correct rule applied to
     * the wrong subject, which is the shape of a security fix that gets
     * reverted as a regression.
     *
     * 🛑 And it is why {@see ApiToken::reaches()} is reached through
     * one resolver rather than a check in each controller: a route that names a
     * new kind of subject has to teach this method how to find the project, and
     * `TokenScopeTest` walks the API v3 route table and fails when one does not.
     */
    private function throughBuild(Request $request): ?Project
    {
        $parameter = $request->route('build');

        if ($parameter instanceof Build) {
            return $parameter->projectVersion?->project;
        }

        if (! is_string($parameter) || $parameter === '') {
            return null;
        }

        $bytes = Uuid::tryToBytes($parameter)
            ?? (preg_match('/^[0-9a-f]{32}$/i', $parameter) === 1
                ? (hex2bin(strtolower($parameter)) ?: null)
                : null);

        if ($bytes === null) {
            return null;
        }

        /*
         * Tenant-scoped by §8.2.1's global scope, which the token already
         * declared — a build in another organisation is simply not found, and
         * the null that follows is refused by `reaches()` for a narrowed token
         * and permitted for an organisation-wide one, which is the same answer
         * the controller's own lookup will reach.
         */
        $build = Build::query()->whereKey($bytes)->with('projectVersion.project')->first();

        return $build?->projectVersion?->project;
    }

    /**
     * 403, not 404.
     *
     * §8.2.2's "404, never 403" is about **tenant** boundaries: whether another
     * organisation's project exists must not be discoverable. This is a
     * different question. The caller has already proved they belong to this
     * tenant and the resource they named has already resolved inside it — so
     * there is nothing left to conceal, and answering 404 here would tell an
     * author that their own project does not exist.
     */
    /**
     * 404 for a project that is not reachable from this token's tenant.
     *
     * The same body the publish controller returns, so the two cannot be told
     * apart. §8.2.2 wants "forbidden" and "no such thing" indistinguishable
     * from outside, and a distinguishable 404 would be the same leak wearing a
     * different status code.
     */
    private function notFound(): Response
    {
        return response()->json(['error' => 'not_found'], 404);
    }

    private function forbidden(): Response
    {
        return response()->json([
            'error' => 'forbidden',
            'message' => 'This token does not carry the capability required for that action.',
        ], 403);
    }

    /**
     * 403 with its own reason, because the fix is different.
     *
     * A capability refusal is fixed by granting one; a scope refusal is fixed
     * by minting a token for the right subject, and an operator told only
     * "forbidden" will reasonably widen the capability list and still be
     * refused. Nothing is disclosed by saying so: the holder can read their own
     * token's scope, and the project has already resolved inside their tenant
     * (the cross-tenant case answered 404 above), so this says nothing the
     * caller could not already establish.
     */
    private function outOfScope(): Response
    {
        return response()->json([
            'error' => 'out_of_scope',
            'message' => 'This token is scoped to a different subject.',
        ], 403);
    }
}
