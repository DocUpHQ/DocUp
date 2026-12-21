<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Auth\Capability;
use App\Mcp\McpSettings;
use App\Models\User;
use App\OAuth\ClientBlocks;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * §8.24.13's installation page: MCP, anonymous access, the origin allowlist
 * and blocked clients. Session only: §8.13.6 forbids a token holding an
 * installation capability, so the scripted way in is `docup:mcp`.
 */
final class McpController
{
    /**
     * @param  McpSettings  $settings  the one writer of them
     * @param  ClientBlocks  $blocks  the installation's refusals
     */
    public function __construct(
        private readonly McpSettings $settings,
        private readonly ClientBlocks $blocks,
    ) {}

    /** Show the settings in force. */
    public function show(Request $request): Response
    {
        $this->owner($request);

        return Inertia::render('Installation/Mcp', [
            'settings' => $this->settings->current(),
            'blocks' => $this->blocks->all(),
            'status' => $request->session()->get('mcp_status'),
            't' => __('dashboard.installation_mcp'),
        ]);
    }

    /** Set them. */
    public function update(Request $request): RedirectResponse
    {
        $user = $this->owner($request);
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'anonymous' => ['required', 'boolean'],
            'origins' => ['nullable', 'string', 'max:16384'],
        ]);
        $origins = array_values(array_filter(array_map(trim(...), explode("\n", (string) ($validated['origins'] ?? ''))), static fn (string $line): bool => $line !== ''));

        try {
            $this->settings->set((bool) $validated['enabled'], (bool) $validated['anonymous'], $origins, $user->id);
        } catch (\InvalidArgumentException) {
            return back()->withInput()->withErrors(['origins' => __('dashboard.installation_mcp.origins_refused')]);
        }

        return back()->with('mcp_status', 'saved');
    }

    /** Block a client or a host everywhere, and end its connections. */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->owner($request);
        $validated = $request->validate(['value' => ['required', 'string', 'max:2048']]);

        try {
            $this->blocks->block((string) $validated['value'], $user->id);
        } catch (\InvalidArgumentException) {
            return back()->withInput()->withErrors(['value' => __('dashboard.installation_mcp.block_refused')]);
        }

        return back()->with('mcp_status', 'blocked');
    }

    /** Lift a block. */
    public function destroy(Request $request, string $block): RedirectResponse
    {
        $user = $this->owner($request);
        $id = Uuid::tryToBytes($block);
        abort_unless($id !== null && $this->blocks->unblock($id, $user->id), 404);

        return back()->with('mcp_status', 'unblocked');
    }

    /** 404 for anybody who may not change the installation. */
    private function owner(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can(Capability::InstallationSettingsUpdate->value), 404);

        return $user;
    }
}
