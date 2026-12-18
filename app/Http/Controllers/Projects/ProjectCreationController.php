<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\AccessLevel;
use App\Auth\Capability;
use App\Domains\DomainRefused;
use App\Models\Organisation;
use App\Models\User;
use App\Projects\ProjectRefused;
use App\Projects\Projects;
use App\Projects\RefusalWording;
use App\Support\Origins;
use App\Unsafe\UnsafeMode;
use App\Versions\VersioningScheme;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Creating a project from the dashboard (§17 P48, D2; RM-319).
 *
 * The API could always do this (`POST /api/v3/projects`) and the dashboard
 * could not, so the first thing a new installation's owner needed was a
 * terminal. Both now call {@see Projects::create()}, which is where the slug
 * rules, the quota, the default subdomain (§8.10.2) and the audit row live.
 * This class adds nothing to them: a rule written here would hold on one
 * surface and not the other.
 */
final class ProjectCreationController
{
    /** @param  Projects  $projects  the one place a project is created */
    public function __construct(private readonly Projects $projects) {}

    /** The form. */
    public function create(Request $request): Response
    {
        $organisation = $this->organisation($request);
        $this->authorised($request, $organisation);

        return Inertia::render('Projects/Create', [
            'organisation' => ['slug' => $organisation->slug, 'name' => $organisation->name],

            /*
             * The address the project will get, so the person choosing a
             * slug sees what they are choosing. Null when the installation
             * has no documentation apex: the project is then served wherever
             * a domain mounts it, and the page says so.
             */
            'apex' => $this->apex(),

            'levels' => array_map(
                static fn (AccessLevel $level): string => $level->value,
                AccessLevel::cases(),
            ),
            'schemes' => array_map(
                static fn (VersioningScheme $scheme): string => $scheme->value,
                VersioningScheme::cases(),
            ),
            'defaults' => [
                'visibility' => AccessLevel::Members->value,
                'versioning_scheme' => VersioningScheme::LangAndVersion->value,
            ],

            // §8.1.5: under this flag every project is created public, whatever
            // the form says. Said on the form, not discovered afterwards.
            'forced_public' => UnsafeMode::SingleOrigin->isOn(),

            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => [...(array) __('dashboard.project_create'), 'level_names' => __('dashboard.project.level_names')],
        ]);
    }

    /**
     * Create it, and open it.
     *
     * A refusal comes back as the slug field's error, in plain words, with
     * the identifier the API would have answered so the two can be matched.
     */
    public function store(Request $request): RedirectResponse
    {
        $organisation = $this->organisation($request);
        $actor = $this->authorised($request, $organisation);

        // The API's rules for the same fields (Api\ProjectController::store).
        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'visibility' => ['required', Rule::enum(AccessLevel::class)],
            'versioning_scheme' => ['required', Rule::enum(VersioningScheme::class)],
        ]);

        try {
            $project = $this->projects->create(
                organisationId: $organisation->id,
                slug: (string) $validated['slug'],
                name: (string) $validated['name'],
                description: isset($validated['description']) ? (string) $validated['description'] : null,
                visibility: AccessLevel::from((string) $validated['visibility']),
                actorId: $actor->id,
                versioningScheme: VersioningScheme::from((string) $validated['versioning_scheme']),
            );
        } catch (ProjectRefused|DomainRefused $refused) {
            throw ValidationException::withMessages(['slug' => RefusalWording::projectCreation($refused->identifier())]);
        }

        return redirect()
            ->route('organisations.projects.show', ['organisation' => $organisation->slug, 'project' => $project->slug])
            ->with('status', (string) __('dashboard.project_create.created', ['name' => $project->name]));
    }

    /** The organisation `tenant` resolved and authorised membership of. */
    private function organisation(Request $request): Organisation
    {
        $organisation = $request->attributes->get('organisation');

        abort_unless($organisation instanceof Organisation, 404);

        return $organisation;
    }

    /**
     * 🛑 §8.2.2: 404, not 403, to a member who may not create projects.
     *
     * `project.create` is organisation-scoped despite its name: the project
     * does not exist yet, so the organisation is the subject (§12.2).
     */
    private function authorised(Request $request, Organisation $organisation): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User && $actor->can(Capability::ProjectCreate->value, $organisation->id) === true,
            404,
        );

        return $actor;
    }

    /** The documentation apex, as a bare host, or null when none is set. */
    private function apex(): ?string
    {
        $origin = config('docup.origins.docs');

        if (! is_string($origin) || trim($origin) === '') {
            return null;
        }

        $apex = Origins::normalise($origin);

        return $apex === '' ? null : $apex;
    }
}
