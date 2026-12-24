<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\Exceptions\TokenRejected;
use App\Auth\Scope;
use App\Http\Controllers\Organisations\Concerns\ManagesOwnTokens;
use App\Http\Responses\OneTimeSecrets;
use App\Models\ApiToken;
use App\Models\Project;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A person's own API tokens in one organisation (§8.13.6, §17 P48 D3;
 * RM-320): list, create, revoke. Rotation is {@see ApiTokenRotationController}.
 *
 * 🛑 Every write goes through {@see ApiTokens}, the service the API's
 * `/api/v3/tokens` uses, so the dashboard cannot mint what a script could
 * not: no installation-administrative capability, nothing beyond what the
 * person holds, an expiry inside a year (§8.13.6). The page refuses in the
 * same words, ending with the same identifier (§8.19.1).
 *
 * 🛑 **The secret is shown once.** It is flashed to the session for the one
 * page view that follows, and only its hash is stored. A token whose secret
 * was not copied is revoked and created again.
 *
 * Only the person's own tokens are listed or touched. Another person's token
 * acts as them, and §8.13.6 gives nobody a way to read or rotate it.
 */
final class ApiTokensController
{
    use ManagesOwnTokens;

    /** @param  ApiTokens  $tokens  mints and revokes (§8.13.6) */
    public function __construct(private readonly ApiTokens $tokens) {}

    /**
     * The page.
     *
     * @throws NotFoundHttpException when the person may not create tokens here (§8.2.2)
     */
    public function index(Request $request): Response
    {
        [$user, $organisation, $held] = $this->holder($request);

        $tokens = ApiToken::query()
            ->where('user_id', $user->id)
            ->withExists('successor')
            ->orderByDesc('created_at')
            // UUIDv7 keys sort by time: the tie-break for two made in one second,
            // such as a token and the one that replaced it.
            ->orderByDesc('id')
            ->get();

        $projects = Project::query()->orderBy('name')->get()
            ->filter(static fn (Project $p): bool => $user->can(Capability::ProjectView->value, $p))
            ->values();

        $names = $projects->mapWithKeys(static fn (Project $p): array => [(string) $p->uuid => (string) $p->name]);

        return OneTimeSecrets::on(Inertia::render('Organisations/ApiTokens', [
            'organisation' => ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
            'tokens' => $tokens->map(fn (ApiToken $t): array => $this->row($t, $names->all()))->values()->all(),
            'capabilities' => array_map(static fn (Capability $c): array => [
                'id' => $c->value,
                'description' => $c->describe(),
            ], $held),
            'projects' => $projects->map(static fn (Project $p): array => [
                'id' => (string) $p->uuid,
                'name' => (string) $p->name,
            ])->all(),
            // The browser's date picker stops here; the server checks again.
            'latest' => now()->addDays(ApiTokens::MAXIMUM_LIFETIME_DAYS)->toDateString(),
            'may' => ['revoke' => in_array(Capability::TokenRevoke, $held, true)],
            'status' => $request->session()->get('status') === 'revoked' ? __('dashboard.tokens.revoked') : null,
            't' => [
                ...(array) __('dashboard.tokens', ['organisation' => (string) $organisation->name]),
                'expires_help' => __('dashboard.tokens.expires_help', [
                    'default' => ApiTokens::DEFAULT_LIFETIME_DAYS,
                    'maximum' => ApiTokens::MAXIMUM_LIFETIME_DAYS,
                ]),
            ],
        ]), ['issued' => $request->session()->get('tokens.issued')]);
    }

    /**
     * Create a token and show its secret once.
     *
     * @throws NotFoundHttpException when the person may not create tokens here, or names a project they cannot see
     */
    public function store(Request $request): RedirectResponse
    {
        [$user, $organisation] = $this->holder($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'capabilities' => ['required', 'array', 'min:1'],
            'capabilities.*' => ['required', 'string', 'max:64'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'project' => ['nullable', 'uuid'],
            'cidr_allowlist' => ['nullable', 'string', 'max:512'],
        ]);

        $capabilities = [];
        foreach ((array) $validated['capabilities'] as $value) {
            $capability = Capability::tryFrom((string) $value);

            if ($capability === null) {
                return back()->withErrors(['capabilities' => RefusalWording::token('token.capability_unknown')])->withInput();
            }

            $capabilities[] = $capability;
        }

        $project = null;
        if (is_string($validated['project'] ?? null)) {
            // The tenant scope keeps the lookup in this organisation; the gate
            // then decides, so a project the person cannot see is a 404 (§8.2.2).
            $project = Project::query()->whereKey(Uuid::toBytes($validated['project']))->first();

            abort_unless($project instanceof Project && $user->can(Capability::ProjectView->value, $project), 404);
        }

        try {
            [$token, $plaintext] = $this->tokens->mint(
                user: $user,
                organisation: $organisation,
                name: (string) $validated['name'],
                capabilities: array_values(array_unique($capabilities, SORT_REGULAR)),
                // The end of the chosen day in UTC, so a token chosen to last
                // "until the 30th" works for all of the 30th.
                expiresAt: is_string($validated['expires_on'] ?? null)
                    ? Carbon::createFromFormat('Y-m-d', $validated['expires_on'], 'UTC')?->endOfDay()
                    : null,
                scope: $project === null ? Scope::Organisation : Scope::Project,
                scopeId: $project?->id,
                cidrAllowlist: is_string($validated['cidr_allowlist'] ?? null) ? $validated['cidr_allowlist'] : null,
            );
        } catch (TokenRejected $refused) {
            return back()->withErrors([self::fieldFor($refused->identifier()) => RefusalWording::token($refused->identifier())])->withInput();
        }

        return $this->issued($token, $plaintext);
    }

    /**
     * Revoke one of the person's own tokens. No step-up: revoking narrows
     * access, and a control harder to turn off than on is one nobody turns off.
     *
     * @throws NotFoundHttpException when the token is not the person's own in this organisation
     */
    public function destroy(Request $request, string $organisationSlug, string $token): RedirectResponse
    {
        [$user] = $this->holder($request, Capability::TokenRevoke);

        $this->tokens->revoke($this->ownToken($user, $token), $user);

        return back()->with('status', 'revoked');
    }

    /**
     * One row of the list.
     *
     * @param  array<string, string>  $projects  visible project names by identifier
     * @return array<string, mixed>
     */
    private function row(ApiToken $token, array $projects): array
    {
        $scopeId = $token->scope_id === null ? null : Uuid::toText($token->scope_id);

        return [
            'id' => (string) $token->uuid,
            'name' => (string) $token->name,
            'project' => $token->scope_type === Scope::Project && $scopeId !== null
                ? ($projects[$scopeId] ?? $scopeId)
                : null,
            'capabilities' => $token->capabilities,
            'state' => match (true) {
                $token->revoked_at !== null => 'revoked',
                $token->expires_at->isPast() => 'expired',
                (bool) $token->getAttribute('successor_exists') => 'rotated',
                default => 'active',
            },
            'expires_at' => $token->expires_at->toJSON(),
            'last_used_at' => $token->last_used_at?->toJSON(),
            'created_at' => $token->created_at?->toJSON(),
        ];
    }

    /**
     * The form field a refusal is about, so it is shown at that field and not
     * in a notice at the top of a long page (RM-785, B39-11). `token` is the
     * form as a whole.
     */
    private static function fieldFor(string $identifier): string
    {
        return match (true) {
            str_starts_with($identifier, 'token.expiry_') => 'expires_on',
            str_starts_with($identifier, 'token.cidr_') => 'cidr_allowlist',
            in_array($identifier, ['token.no_capabilities', 'token.capability_unknown'], true) => 'capabilities',
            $identifier === 'token.scope_unknown' => 'project',
            default => 'token',
        };
    }
}
