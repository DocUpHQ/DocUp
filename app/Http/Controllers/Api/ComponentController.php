<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Composition\Components;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Components — the reusable documentation unit (§8.7, §8.19.1).
 *
 * 🛑 `min_access` is **not** accepted by `update()`'s general path. §8.7.7 makes
 * it a confidentiality ceiling owned by the source, and tightening it has to
 * check every mount that would be left above the new ceiling —
 * {@see Components::setMinAccess()} does that and refuses with the list. A
 * field on a general update would be a second write path to the column, and the
 * second one never has the check.
 */
final class ComponentController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Components  $components  components and their identity (§8.7.1) */
    public function __construct(private readonly Components $components) {}

    /** The token's organisation's components (§8.7). */
    public function index(Request $request): JsonResponse
    {
        /** @var list<Component> $components */
        $components = array_values(Component::query()->orderBy('key')->get()->all());

        return new JsonResponse([
            'data' => array_map(fn (Component $c): array => Presenter::component($c), $components),
        ]);
    }

    /** Register a component (§8.7.1). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'min_access' => ['sometimes', Rule::enum(AccessLevel::class)],
            'owner_team' => ['sometimes', 'nullable', 'string'],
            'default_base_url_mode' => ['sometimes', 'string', 'in:relative,injected'],
        ]);

        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            abort(401);
        }

        $ownerTeamId = null;

        if (isset($validated['owner_team']) && is_string($validated['owner_team'])) {
            /*
             * §8.7.8's owning team, resolved rather than taken as an
             * identifier: a team id from another tenant would not resolve
             * through the global scope, and 404 is the right answer for it.
             */
            $ownerTeamId = $this->locate(Team::class, (string) $validated['owner_team'])->id;
        }

        $component = $this->components->register(
            organisationId: $token->organisation_id,
            key: (string) $validated['key'],
            name: (string) $validated['name'],
            /*
             * 🛑 `members` when unstated — {@see Components::register()}'s own
             * default, repeated to be explicit. §8.7.7 calls this a
             * confidentiality ceiling owned by the source, and a resource whose
             * default is `public` is one where forgetting a field publishes
             * somebody's internal runbook.
             */
            minAccess: isset($validated['min_access'])
                ? AccessLevel::from((string) $validated['min_access'])
                : AccessLevel::Members,
            ownerTeamId: $ownerTeamId,
            defaultBaseUrlMode: (string) ($validated['default_base_url_mode'] ?? 'relative'),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::component($component)], 201);
    }

    /** One component (§8.7). */
    public function show(Request $request, string $component): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::component($this->locate(Component::class, $component))]);
    }

    /** Rename a component, or re-own it (§8.7.1, §8.7.8). */
    public function update(Request $request, string $component): JsonResponse
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($request, $component): JsonResponse {
            $resolved = $this->locate(Component::class, $component);

            $validated = $request->validate([
                'name' => ['sometimes', 'string', 'min:1', 'max:255'],
                'owner_team' => ['sometimes', 'nullable', 'string'],
                'default_base_url_mode' => ['sometimes', 'string', 'in:relative,injected'],
            ]);

            $changed = [];

            if (array_key_exists('name', $validated) && $validated['name'] !== $resolved->name) {
                $resolved->name = (string) $validated['name'];
                $changed[] = 'name';
            }

            if (array_key_exists('owner_team', $validated)) {
                $ownerTeamId = $validated['owner_team'] === null
                    ? null
                    : $this->locate(Team::class, (string) $validated['owner_team'])->id;

                if ($ownerTeamId !== $resolved->owner_team_id) {
                    $resolved->owner_team_id = $ownerTeamId;
                    $changed[] = 'owner_team_id';
                }
            }

            if (array_key_exists('default_base_url_mode', $validated)
                && $validated['default_base_url_mode'] !== $resolved->default_base_url_mode) {
                $resolved->default_base_url_mode = (string) $validated['default_base_url_mode'];
                $changed[] = 'default_base_url_mode';
            }

            if ($changed !== []) {
                $resolved->save();

                Audit::record(
                    action: 'component.updated',
                    actorType: ActorType::User,
                    organisationId: $resolved->organisation_id,
                    actorId: $this->actor($request),
                    subjectType: 'component',
                    subjectId: $resolved->id,
                    payload: ['fields' => $changed],
                );
            }

            return new JsonResponse(['data' => Presenter::component($resolved)]);
        });
    }

    /**
     * Delete a component (§8.7).
     *
     * 🛑 Refused while a mount still points at it, for the reason a repository
     * is refused while a source reads it: §8.7.4's composition resolves mounts
     * and then components, so a component deleted from under a mount leaves a
     * published version whose manifest names something that no longer exists.
     */
    public function destroy(Request $request, string $component): JsonResponse
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($request, $component): JsonResponse {
            $resolved = $this->locate(Component::class, $component);

            $mounts = ComponentMount::query()->where('component_id', $resolved->id)->count();

            if ($mounts > 0) {
                return new JsonResponse(['error' => 'composition.component_still_mounted', 'mounts' => $mounts], 422);
            }

            /*
             * 🛑 Its sources go with it (RM-680, §8.7). A deleted component's
             * live source rows kept the repository "in use", so it could not
             * be disconnected for the 30 days until the purge. Each one is
             * detached as the source endpoint detaches one, and audited so.
             */
            foreach (ComponentSource::query()->where('component_id', $resolved->id)->get() as $attached) {
                $attached->delete();

                Audit::record(
                    action: 'component.source_detached',
                    actorType: ActorType::User,
                    organisationId: $attached->organisation_id,
                    actorId: $this->actor($request),
                    subjectType: 'component_source',
                    subjectId: $attached->id,
                    payload: ['component' => $resolved->key, 'module' => $attached->module, 'with_component' => true],
                );
            }

            $resolved->delete();

            Audit::record(
                action: 'component.deleted',
                actorType: ActorType::User,
                organisationId: $resolved->organisation_id,
                actorId: $this->actor($request),
                subjectType: 'component',
                subjectId: $resolved->id,
                payload: ['key' => $resolved->key],
            );

            return new JsonResponse(null, 204);
        });
    }
}
