<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\SessionStamps;
use App\Builds\Sandbox\SandboxPolicy;
use App\Unsafe\UnsafeMode;
use App\Unsafe\UnsafeModes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /**
     * Props shared with every Inertia response.
     *
     * 🛑 Deliberately minimal. SPEC 8.14.10 requires that chrome carries no
     * secrets, and anything shared here is sent to every page including the
     * credential-entry page. Nothing tenant-scoped belongs in this array.
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'locale' => app()->getLocale(),
            'installationName' => config('app.name', 'DocUp'),
            'unsafeBanners' => $this->unsafeBanners(),
            'session' => $this->session($request),
        ];
    }

    /**
     * §8.13.3's two limits, for the warnings §9.5.1 (WCAG 2.2.1) asks for, or
     * null for somebody who is not signed in and so has no limit to reach.
     *
     * The absolute one is sent as the seconds left rather than as a time, so a
     * browser whose clock is wrong still warns at the right moment.
     *
     * @return array{idle_seconds: int, ends_in_seconds: int|null, t: mixed}|null
     */
    private function session(Request $request): ?array
    {
        if (! Auth::check()) {
            return null;
        }

        // Absent only on the response that signs somebody in, whose next
        // request has it: the middleware ends a session without one.
        $since = $request->session()->get(SessionStamps::AUTHENTICATED_AT);

        return [
            'idle_seconds' => EnforceSessionLifetime::IDLE_MINUTES * 60,
            'ends_in_seconds' => is_int($since)
                ? max(0, $since + EnforceSessionLifetime::ABSOLUTE_HOURS * 3600 - now()->getTimestamp())
                : null,
            't' => __('dashboard.session', ['hours' => EnforceSessionLifetime::ABSOLUTE_HOURS]),
        ];
    }

    /**
     * §8.22.11's "dashboard banner", for every unsafe mode that is on.
     *
     * 🛑 **A list of sentences, not a list of flag names.** §20.4 requires
     * each escape hatch to show a banner, and a banner reading
     * "DOCUP_ACKNOWLEDGE_UNSANDBOXED is set" tells a reader which variable
     * somebody typed, not what is true of their installation. The wording
     * lives with the registry entry that knows what the flag costs
     * ({@see UnsafeMode::banner()}), not with the component that paints it.
     *
     * 🛑 Read from the registry rather than written here. A banner set
     * assembled by hand omits whatever was added after it was written, which
     * is the failure mode §8.22.11's "one registry" exists to remove.
     *
     * {@see SandboxPolicy::banner()} is still asked, and says something the
     * registry cannot: the registry entry states what the acknowledgement
     * PERMITS, while the policy knows whether that posture is in force right
     * now. Both are shown when both are true.
     *
     * Deliberately not tenant-scoped: these describe the installation, and
     * the class docblock's rule about tenant data still holds.
     *
     * @return list<string>
     */
    private function unsafeBanners(): array
    {
        $banners = app(UnsafeModes::class)->banners();

        $sandbox = SandboxPolicy::fromConfig()->banner();

        if ($sandbox !== null) {
            $banners[] = $sandbox;
        }

        return $banners;
    }
}
