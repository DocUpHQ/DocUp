<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\SignInMethods;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Federation\GroupMappings;
use App\Http\Controllers\SignInMethods\Concerns\ResolvesSignInScope;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * §8.13.7's group mappings of an installation-wide or organisation-wide method, on the dashboard (RM-411, RM-817).
 */
final class SignInMethodGroupMappingController
{
    use ResolvesSignInScope;

    /**
     * @param  Bindings  $bindings  resolves the method the route names
     * @param  GroupMappings  $mappings  the one writer of group mappings
     */
    public function __construct(
        private readonly Bindings $bindings,
        private readonly GroupMappings $mappings,
    ) {}

    /**
     * Map a provider group to a reader group, for an organisation (RM-817).
     *
     * @param  string  ...$routeParameters  the route's own, arriving by position; read by name from the request
     */
    public function store(Request $request, string ...$routeParameters): RedirectResponse
    {
        [$scope, $organisation, $actor] = $this->scope($request, write: true);
        $row = $this->row($request);

        $validated = $request->validate([
            'provider_group' => ['required', 'string', 'max:255'],
            'reader_group' => ['required', 'string', 'max:64'],
            'organisation_id' => [$scope === 'installation' ? 'required' : 'prohibited', 'uuid'],
        ]);

        try {
            $this->mappings->map(
                bindingId: (string) $row->id,
                providerGroup: (string) $validated['provider_group'],
                target: 'group',
                targetValue: (string) $validated['reader_group'],
                actorId: $actor->id,
                forOrganisation: $scope === 'installation' ? Uuid::toBytes((string) $validated['organisation_id']) : $organisation?->id,
            );
        } catch (BindingRefused $refused) {
            return back()->withErrors(['mapping' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'mapping-added');
    }

    /**
     * Remove one of this method's group mappings.
     *
     * @param  string  ...$routeParameters  the route's own, arriving by position; read by name from the request
     */
    public function destroy(Request $request, string ...$routeParameters): RedirectResponse
    {
        [, , $actor] = $this->scope($request, write: true);
        $row = $this->row($request);
        $mapping = $request->route('mapping');
        $id = is_string($mapping) ? Uuid::tryToBytes($mapping) : null;

        abort_unless($id !== null && $this->mappings->belongsTo($id, (string) $row->id), 404);

        $this->mappings->unmap($id, $actor->id);

        return back()->with('status', 'mapping-removed');
    }
}
