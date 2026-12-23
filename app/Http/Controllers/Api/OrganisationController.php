<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\MfaEnforcement;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\Organisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The organisation a token belongs to (§8.2.1, §8.19.1).
 *
 * 🛑 **Singular, and it takes no identifier.** §8.9.4 forbids trusting any path
 * segment or header to resolve a tenant, and {@see AuthenticateApiToken}
 * already took the organisation from the credential — so a route of
 * `organisations/{organisation}` would add a comparison that can be got wrong
 * in exchange for nothing. There is exactly one organisation a bearer token can
 * address and the token says which.
 *
 * 🛑 **There is no `store` here, and that is a deliberate gap in §8.19.1's
 * floor.** Creating an organisation needs `installation.organisation.create`,
 * and §8.13.6 says "No token MUST hold installation-scope administrative
 * capability, validated at mint" — so no bearer token can ever reach it. The
 * floor is satisfied through the two credentials that can: the dashboard's own
 * session API ({@see Dashboard\OrganisationController})
 * and §8.19.7's CLI. Phase 33's exit criterion is amended in place in §17 with
 * this reasoning; the alternative was reclassifying the capability as
 * non-administrative, which is lowering a gate to make a phase pass.
 */
final class OrganisationController
{
    use ResolvesTokenActor;

    /** The organisation this token belongs to. */
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::organisation($this->organisation($request))]);
    }

    /**
     * Change organisation settings (§8.2.1, §8.13.4).
     *
     * 🛑 `mfa_required` is accepted here because §8.13.4 makes it a per
     * organisation switch, and it is the one field on this resource with a
     * security consequence — so it is audited by name rather than folded into
     * a list of changed fields. Turning it **off** is the dangerous direction
     * and the audit row says which way it went.
     */
    public function update(Request $request): JsonResponse
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($request): JsonResponse {
            $organisation = $this->organisation($request);

            $validated = $request->validate([
                'name' => ['sometimes', 'string', 'min:1', 'max:255'],
                'default_timezone' => ['sometimes', 'string', 'timezone'],
                'mfa_required' => ['sometimes', 'boolean'],
            ]);

            $changed = [];

            foreach (['name', 'default_timezone'] as $field) {
                if (! array_key_exists($field, $validated)) {
                    continue;
                }

                if ($organisation->getAttribute($field) === $validated[$field]) {
                    continue;
                }

                $organisation->setAttribute($field, $validated[$field]);
                $changed[$field] = $validated[$field];
            }

            if ($changed !== []) {
                $organisation->save();
            }

            /*
             * 🛑 The MFA switch goes through {@see MfaEnforcement}, never through
             * this model, and the loop above deliberately does not carry it.
             * §8.13.4 gives the ordering rule — the installation switch dominates —
             * one home, and an architecture test greps `app/` for a direct
             * `->mfa_required` to keep it that way. It caught this controller's
             * first draft, which set the attribute in the loop and presented the
             * column: an API that would have answered `"mfa_required": false` to an
             * operator whose installation requires it.
             */
            if (array_key_exists('mfa_required', $validated)
                && MfaEnforcement::organisationRequires($organisation) !== (bool) $validated['mfa_required']) {
                MfaEnforcement::setForOrganisation($organisation, (bool) $validated['mfa_required']);
                $changed['mfa_required'] = (bool) $validated['mfa_required'];
            }

            if ($changed !== []) {

                Audit::record(
                    action: 'organisation.updated',
                    actorType: ActorType::User,
                    organisationId: $organisation->id,
                    actorId: $this->actor($request),
                    subjectType: 'organisation',
                    subjectId: $organisation->id,
                    /*
                     * The MFA switch's VALUE is recorded; the rest only by name.
                     * §8.22.5 makes an audit payload uneditable, so it should carry
                     * what an incident review needs and no more — and "somebody
                     * turned MFA enforcement off at 02:14" is the whole question.
                     */
                    payload: array_key_exists('mfa_required', $changed)
                        ? ['fields' => array_keys($changed), 'mfa_required' => $changed['mfa_required']]
                        : ['fields' => array_keys($changed)],
                );
            }

            return new JsonResponse(['data' => Presenter::organisation($organisation)]);
        });
    }

    /**
     * 🛑 Resolved from the credential, never from the request.
     *
     * `Organisation` is §8.2.1's tenancy root, so it carries no
     * `organisation_id` and the global scope cannot filter it — which means
     * this is one of the few lookups where a wrong identifier would really
     * cross a tenant. Taking it from the token removes the question.
     */
    private function organisation(Request $request): Organisation
    {
        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            abort(401);
        }

        $organisation = Organisation::query()->whereKey($token->organisation_id)->first();

        if (! $organisation instanceof Organisation) {
            /*
             * A usable token whose organisation has been soft-deleted. 404
             * rather than 500: the tenant is gone, so every resource under it
             * is gone, and that is what the caller needs to hear.
             */
            abort(404);
        }

        return $organisation;
    }
}
