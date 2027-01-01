<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\Capability;
use App\Auth\RoleResolver;
use App\Auth\SessionStamps;
use App\Builds\Sandbox\SandboxPolicy;
use App\Dashboard\OrganisationDirectory;
use App\Logging\BrowserErrorReporting;
use App\Models\Organisation;
use App\Models\User;
use App\Unsafe\UnsafeMode;
use App\Unsafe\UnsafeModes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    /** The session key for the organisation the shell last showed (RM-318). */
    public const string LAST_ORGANISATION = 'docup.shell.organisation';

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
            // RM-318: closures, so they are read when the page renders, after
            // `tenant` has put the organisation on the request.
            'shell' => fn (): ?array => $this->shell($request),
            // Fortify's one-word outcomes (`password-updated`, …), which the
            // page turns into a sentence from its own message file.
            'status' => fn (): ?string => is_string($status = $request->session()->get('status')) ? $status : null,
            // SPEC 15.1, RM-376: null unless DOCUP_SENTRY_BROWSER_DSN is set,
            // and then the page loads `@sentry/vue` (resources/js/error-reporting.js).
            'errorReporting' => BrowserErrorReporting::settings(),
        ];
    }

    /**
     * The application shell's frame: who is signed in, where they can go, and
     * which organisation they are in (RM-318, §17 P48).
     *
     * 🛑 The links offered follow the same capabilities the routes check, so
     * the menu never shows a door that answers 403; the routes still decide.
     *
     * @return array{user: array{name: string, email: string}, organisations: list<array{slug: string, name: string}>, current: array{slug: string, name: string}|null, can: array{repositories: bool, members: bool, domains: bool, teams: bool, webhooks: bool, tokens: bool, audit: bool, audit_export: bool}, t: mixed}|null
     */
    private function shell(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $organisation = $request->attributes->get('organisation');
        $organisations = app(OrganisationDirectory::class)->visibleTo($user);

        if ($organisation instanceof Organisation) {
            $current = ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name];
            $request->session()->put(self::LAST_ORGANISATION, $current['slug']);

            // RM-329: remembered past sign-out, so the next sign-in lands
            // here. Written only when it changes, so a page view is not a
            // write; and quietly, because a preference is not an event the
            // audit log or `updated_at` should record.
            if ($user->last_organisation_id !== $organisation->id) {
                $user->forceFill(['last_organisation_id' => $organisation->id]);
                $user->timestamps = false;
                $user->saveQuietly();
                $user->timestamps = true;
            }
        } else {
            /*
             * A page that belongs to no organisation (the account, the
             * landing page) keeps the one the person was last in, so the
             * sidebar does not empty under them. Only from the list they
             * can open now: a role taken away since is not offered back.
             */
            $last = $request->session()->get(self::LAST_ORGANISATION);
            $current = null;
            foreach ($organisations as $candidate) {
                if ($candidate['slug'] === $last) {
                    $current = $candidate;
                }
            }
        }

        return [
            'user' => ['name' => (string) $user->name, 'email' => (string) $user->email],
            'organisations' => $organisations,
            'current' => $current,
            'can' => [
                'repositories' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationRepositoryManage->value, $organisation->id),
                'members' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationView->value, $organisation->id),
                'domains' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationView->value, $organisation->id),
                'teams' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationView->value, $organisation->id),
                'webhooks' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationView->value, $organisation->id),
                // §8.13.6: held anywhere in the organisation, as minting asks
                // it, so a project administrator finds their tokens too.
                'tokens' => $organisation instanceof Organisation && in_array(
                    Capability::TokenMint,
                    app(RoleResolver::class)->capabilitiesAnywhereIn($user, $organisation->id),
                    true,
                ),
                // §8.24.1: the organisation's agent access is an administrator's choice.
                'agents' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationUpdate->value, $organisation->id),
                // §8.14.1's organisation rung (RM-660): the theme every project here inherits.
                'organisation_theme' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationUpdate->value, $organisation->id),
                // §8.12.3 (RM-411): the organisation's own sign-in methods.
                'sign_in_methods' => $organisation instanceof Organisation
                    && $user->can(Capability::OrganisationUpdate->value, $organisation->id),
                'audit' => $organisation instanceof Organisation
                    && $user->can(Capability::AuditRead->value, $organisation->id),
                'audit_export' => $user->can(Capability::InstallationAuditExport->value),
                // RM-321: the installation's own pages, each for whoever
                // its controller lets in, so the sidebar offers no 404.
                'installation_organisations' => $user->can(Capability::InstallationOrganisationCreate->value),
                'health' => $user->can(Capability::InstallationSettingsUpdate->value),
                // §8.24.13: MCP for the whole installation.
                'mcp' => $user->can(Capability::InstallationSettingsUpdate->value),
                // §8.14.12 (RM-660): the installation's theme, which sign-in pages show.
                'installation_theme' => $user->can(Capability::InstallationSettingsUpdate->value),
                // §8.12.3 (RM-411): the installation's own sign-in methods, an identity-provider administrator's.
                'installation_sign_in_methods' => $user->can(Capability::InstallationIdpManage->value),
            ],
            // §9.5.2: every user-visible string comes from a message file.
            't' => __('shell'),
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
