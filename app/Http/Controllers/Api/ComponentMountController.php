<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Access\ReaderPolicies;
use App\Api\Presenter;
use App\Composition\MirrorFallback;
use App\Composition\Mounts;
use App\Composition\SelectorKind;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Component;
use App\Models\ComponentMount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Which components a version composes, and how (§8.7, §8.19.1).
 *
 * 🛑 **The §8.7.15 shadowing override is accepted here and is a weakening.**
 * It has to be reachable — an operator who means to shadow a mount cannot do it
 * otherwise, and the alternative is the dashboard being the only place a
 * legitimate composition can be expressed. {@see Mounts::attach()} audits it on
 * every mount, override or not, so the API does not get to decide whether it is
 * recorded.
 *
 * 🛑 `min_access` is **not** accepted. §8.7.7 snapshots the component's ceiling
 * into the mount at attach time, and a caller who could pass a different value
 * here would be setting the ceiling the mount was validated against — the one
 * field whose whole purpose is to be a copy of something else.
 */
final class ComponentMountController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * §12.3's re-confirmation field, on both the attach and the detach (C-19).
     * Bounded like every list the API takes, at the most rules one project's
     * policy can hold, since no change can re-scope more.
     */
    private const array CONFIRMATION_RULES = [
        'confirm_path_rules' => ['sometimes', 'array', 'max:'.ReaderPolicies::MAX_RULES_PER_PROJECT],
        'confirm_path_rules.*' => ['string', 'uuid'],
    ];

    /** @param  Mounts  $mounts  the write side of component mounts */
    public function __construct(private readonly Mounts $mounts) {}

    /** The composition of one version, in mount-path order. */
    public function index(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);

        /** @var list<ComponentMount> $mounts */
        $mounts = array_values(
            ComponentMount::query()
                ->where('project_version_id', $resolved->id)
                ->orderBy('mount_path')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(fn (ComponentMount $m): array => Presenter::componentMount($m), $mounts),
        ]);
    }

    /** Mount a component on a version (§8.7.3). */
    public function store(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);

        $validated = $request->validate([
            'component' => ['required', 'string'],
            'mount_path' => ['sometimes', 'string', 'max:255'],
            'is_primary' => ['sometimes', 'boolean'],
            'is_required' => ['sometimes', 'boolean'],
            'base_url_mode' => ['sometimes', 'nullable', 'string', 'in:relative,injected'],
            'selector_kind' => ['sometimes', Rule::enum(SelectorKind::class)],
            'selector_value' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mirror_fallback' => ['sometimes', 'nullable', Rule::enum(MirrorFallback::class)],
            'shadowing_override' => ['sometimes', 'boolean'],
            ...self::CONFIRMATION_RULES,
        ]);

        $component = $this->locate(Component::class, (string) $validated['component']);

        $mount = $this->mounts->attach(
            version: $resolved,
            component: $component,
            mountPath: (string) ($validated['mount_path'] ?? ''),
            isPrimary: (bool) ($validated['is_primary'] ?? true),
            isRequired: (bool) ($validated['is_required'] ?? true),
            baseUrlMode: isset($validated['base_url_mode']) && is_string($validated['base_url_mode'])
                ? $validated['base_url_mode']
                : null,
            actorId: $this->actor($request),
            selector: isset($validated['selector_kind'])
                ? SelectorKind::from((string) $validated['selector_kind'])
                : SelectorKind::LatestSuccess,
            selectorValue: isset($validated['selector_value']) && is_string($validated['selector_value'])
                ? $validated['selector_value']
                : null,
            mirrorFallback: isset($validated['mirror_fallback']) && is_string($validated['mirror_fallback'])
                ? MirrorFallback::from($validated['mirror_fallback'])
                : null,
            shadowingOverride: (bool) ($validated['shadowing_override'] ?? false),
            confirmedPathRules: self::confirmedPathRules($validated),
        );

        return new JsonResponse(['data' => Presenter::componentMount($mount)], 201);
    }

    /**
     * Unmount a component.
     *
     * The mount is resolved **within its version**, for the reason
     * {@see ResolvesApiSubjects::locateWithin()}
     * gives: another version's mount is still inside this tenant.
     */
    public function destroy(Request $request, string $project, string $version, string $mount): JsonResponse
    {
        $resolvedVersion = $this->locateVersion($project, $version);

        $resolvedMount = $this->locateWithin(
            ComponentMount::class,
            $mount,
            'project_version_id',
            $resolvedVersion->id,
        );

        $validated = $request->validate(self::CONFIRMATION_RULES);

        $this->mounts->detach($resolvedMount, $this->actor($request), self::confirmedPathRules($validated));

        return new JsonResponse(null, 204);
    }

    /**
     * §12.3's re-confirmation, as the caller sent it (C-19): the ids of the
     * reader policy path rules the mount change re-scopes. `Mounts` refuses a
     * change that does not name every one, and its refusal lists them.
     *
     * @param  array<array-key, mixed>  $validated
     * @return list<string> UUID text
     */
    private static function confirmedPathRules(array $validated): array
    {
        $ids = [];

        foreach ((array) ($validated['confirm_path_rules'] ?? []) as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
