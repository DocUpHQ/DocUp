<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\RoleResolver;
use App\Models\ApiToken;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What the token pages share (§8.13.6; RM-320): who may use them, which
 * token is the person's own, and how a new secret is shown once.
 */
trait ManagesOwnTokens
{
    /**
     * The person, the organisation, and the capabilities they could put in a
     * token here; a 404 unless they hold `$needs` (§8.2.2).
     *
     * 🛑 "Anywhere in the organisation", as {@see ApiTokens::mint()}
     * asks it: a project administrator holds `token.mint` at project scope,
     * and the page has to be theirs too. Installation-administrative
     * capabilities are left out, because no token may hold one (§8.13.6).
     *
     * @return array{0: User, 1: Organisation, 2: list<Capability>}
     */
    private function holder(Request $request, Capability $needs = Capability::TokenMint): array
    {
        $user = $request->user();
        $organisation = $request->attributes->get('organisation');

        abort_unless($user instanceof User && $organisation instanceof Organisation, 404);

        $held = array_values(array_filter(
            app(RoleResolver::class)->capabilitiesAnywhereIn($user, $organisation->id),
            static fn (Capability $c): bool => ! $c->isInstallationAdministrative(),
        ));

        abort_unless(in_array($needs, $held, true), 404);

        return [$user, $organisation, $held];
    }

    /**
     * The person's own token in this organisation, or a 404. Somebody else's
     * is a 404 too, never a 403, so its existence is not confirmed (§8.2.2).
     */
    private function ownToken(User $user, string $token): ApiToken
    {
        $id = Uuid::tryToBytes($token);
        $found = $id === null ? null : ApiToken::query()->whereKey($id)->where('user_id', $user->id)->first();

        abort_unless($found instanceof ApiToken, 404);

        return $found;
    }

    /** Back to the list, carrying the secret for the one view that follows. */
    private function issued(ApiToken $token, string $plaintext): RedirectResponse
    {
        return back()->with('tokens.issued', ['name' => (string) $token->name, 'secret' => $plaintext]);
    }
}
