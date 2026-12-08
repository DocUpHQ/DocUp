<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Builds\Sandbox\SandboxPolicy;
use App\Unsafe\UnsafeMode;
use App\Unsafe\UnsafeModes;
use Illuminate\Http\Request;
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
     * 🛑 Read from the registry rather than written here. Until Phase 35 this
     * method covered two of §20.4's five modes — it tested
     * `docup.unsafe.single_origin` and asked {@see SandboxPolicy::banner()},
     * and the other three flags produced no banner at all. A banner set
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
