<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\ApiReferenceSetting;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.23.4: which renderer draws a project's API references.
 *
 * > "The renderer — `redoc` (default) or `swagger_ui` — is server-side
 * > state, set per project with a per-reference override keyed by component
 * > and reference name, in the dashboard and the API (§8.19.1). It is never
 * > read from the repository (§4.3/3), and changing it, like rebranding,
 * > needs no rebuild (G5)."
 *
 * The one place that reads or writes `api_reference_settings`. The reader's
 * `/_/addons` payload asks {@see self::resolve()} on every reference page, so
 * a project's rows are cached whole and forgotten on every write; a change
 * reaches the next page load, which is what "no rebuild" means to a reader.
 */
final class ApiReferenceSettings
{
    /** §8.23.4's renderers, the default first. */
    public const array RENDERERS = ['redoc', 'swagger_ui'];

    public const string DEFAULT_RENDERER = 'redoc';

    /**
     * The renderer and "Try it out" origins for one reference.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string|null  $componentId  raw 16 bytes, or null when the build has no component
     * @return array{renderer: string, try_it_out_origins: list<string>}
     */
    public function resolve(string $projectId, ?string $componentId, string $name): array
    {
        $rows = $this->rowsFor($projectId);
        $override = $componentId === null ? null : ($rows[self::scopeKey($componentId, $name)] ?? null);
        $default = $rows[''] ?? null;

        return [
            'renderer' => $override['renderer'] ?? $default['renderer'] ?? self::DEFAULT_RENDERER,
            // "Try it out" is per reference only (§8.23.7): a project default
            // would widen every reference's connect-src at once.
            'try_it_out_origins' => $override['try_it_out_origins'] ?? [],
        ];
    }

    /**
     * The project's own rows, for the dashboard: its default renderer, and
     * each override keyed by scope.
     *
     * @return array<string, array{renderer: string|null, try_it_out_origins: list<string>}>
     */
    public function forProject(Project $project): array
    {
        return $this->rowsFor($project->id);
    }

    /**
     * Set the project's default renderer.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException when the renderer is not one of {@see self::RENDERERS}
     */
    public function setDefault(Project $project, string $renderer, ?string $actorId): void
    {
        self::assertRenderer($renderer);

        $this->write($project, null, null, ['renderer' => $renderer], $actorId);
    }

    /**
     * Set or clear one reference's renderer; null inherits the project's.
     *
     * @param  string  $componentId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException when the renderer is not one of {@see self::RENDERERS}
     */
    public function setOverride(Project $project, string $componentId, string $name, ?string $renderer, ?string $actorId): void
    {
        if ($renderer !== null) {
            self::assertRenderer($renderer);
        }

        $this->write($project, $componentId, $name, ['renderer' => $renderer], $actorId);
    }

    /**
     * Every API reference the project's published versions serve, with the
     * renderer each is drawn by, for the dashboard and the API.
     *
     * One row per component and reference name, with the versions that
     * publish it: the setting is keyed by component and name (§8.23.4), not
     * by version, because a renderer that changed between versions would be
     * a reader's surprise rather than a choice.
     *
     * @return list<array{component: string, component_key: string, name: string, title: string, versions: list<string>, renderer: string|null, effective_renderer: string, try_it_out_origins: list<string>, servers: list<string>}>
     */
    public function references(Project $project): array
    {
        $rows = DB::table('api_references')
            ->join('manifest_builds', 'manifest_builds.build_id', '=', 'api_references.build_id')
            ->join('project_versions', 'project_versions.published_manifest_id', '=', 'manifest_builds.manifest_id')
            ->join('components', 'components.id', '=', 'manifest_builds.component_id')
            ->where('project_versions.project_id', $project->id)
            ->orderBy('components.key')
            ->orderBy('api_references.name')
            ->orderBy('project_versions.slug')
            ->get(['manifest_builds.component_id', 'components.key', 'api_references.name', 'api_references.title', 'api_references.servers', 'project_versions.slug']);

        $settings = $this->rowsFor($project->id);
        $references = [];

        foreach ($rows as $row) {
            $componentId = (string) $row->component_id;
            $name = (string) $row->name;
            $scope = self::scopeKey($componentId, $name);

            $references[$scope] ??= [
                'component' => Uuid::toText($componentId),
                'component_key' => (string) $row->key,
                'name' => $name,
                'title' => (string) $row->title,
                'versions' => [],
                'renderer' => $settings[$scope]['renderer'] ?? null,
                'effective_renderer' => $this->resolve($project->id, $componentId, $name)['renderer'],
                'try_it_out_origins' => $settings[$scope]['try_it_out_origins'] ?? [],
                'servers' => [],
            ];
            $references[$scope]['versions'][] = (string) $row->slug;

            // §8.23.7: the document's own servers, as suggestions only.
            $servers = is_string($row->servers) ? json_decode($row->servers, true, 4) : null;

            foreach (is_array($servers) ? $servers : [] as $server) {
                if (is_string($server) && ! in_array($server, $references[$scope]['servers'], true)) {
                    $references[$scope]['servers'][] = $server;
                }
            }
        }

        return array_values($references);
    }

    /**
     * The setting as API v3 answers it: the project's default, the renderers
     * there are, and every reference with the renderer that draws it.
     *
     * @return array{default_renderer: string, renderers: list<string>, references: list<array{component: string, component_key: string, name: string, title: string, versions: list<string>, renderer: string|null, effective_renderer: string, try_it_out_origins: list<string>, servers: list<string>}>}
     */
    public function describe(Project $project): array
    {
        return [
            'default_renderer' => $this->defaultFor($project),
            'renderers' => self::RENDERERS,
            'references' => $this->references($project),
        ];
    }

    /** The project's default renderer. */
    public function defaultFor(Project $project): string
    {
        return $this->rowsFor($project->id)['']['renderer'] ?? self::DEFAULT_RENDERER;
    }

    /**
     * Set one reference's "Try it out" allowlist; an empty list turns it off.
     *
     * @param  string  $componentId  raw 16 bytes
     * @param  list<mixed>  $origins  as the person typed them
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException naming each refused origin and why
     */
    public function setTryItOut(Project $project, string $componentId, string $name, array $origins, ?string $actorId): void
    {
        $validated = TryItOutOrigins::from($origins)->origins;

        $this->write($project, $componentId, $name, ['try_it_out_origins' => $validated === [] ? null : $validated], $actorId);
    }

    /** The scope key of one reference's row. */
    public static function scopeKey(string $componentId, string $name): string
    {
        return Uuid::toText($componentId).'/'.$name;
    }

    /**
     * @param  array{renderer?: string|null, try_it_out_origins?: list<string>|null}  $values
     */
    private function write(Project $project, ?string $componentId, ?string $name, array $values, ?string $actorId): void
    {
        $scope = $componentId === null || $name === null ? '' : self::scopeKey($componentId, $name);

        DB::transaction(function () use ($project, $componentId, $name, $scope, $values, $actorId): void {
            $row = ApiReferenceSetting::query()
                ->where('project_id', $project->id)
                ->where('scope_key', $scope)
                ->first() ?? new ApiReferenceSetting;

            $row->forceFill([
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'component_id' => $componentId,
                'reference_name' => $name,
                'scope_key' => $scope,
                ...$values,
            ])->save();

            Audit::record(
                action: 'project.api_reference_settings_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                payload: ['scope' => $scope === '' ? 'project' : $scope, 'fields' => array_keys($values), ...array_intersect_key($values, ['renderer' => true, 'try_it_out_origins' => true])],
            );
        });

        /*
         * 🛑 A new epoch, not a forget. A page view that read the old rows just
         * before the change committed stored them after the forget, with no
         * expiry, so a removed origin stayed in that page's connect-src until
         * somebody saved again (RM-794, B07-16). A late store now lands under
         * the old epoch, which no reader asks for.
         */
        Cache::increment(self::epochKey($project->id));
    }

    /**
     * @return array<string, array{renderer: string|null, try_it_out_origins: list<string>}>
     */
    private function rowsFor(string $projectId): array
    {
        /** @var array<string, array{renderer: string|null, try_it_out_origins: list<string>}> */
        // An hour at most, so even a lost epoch cannot keep an old answer for ever.
        return Cache::remember(self::cacheKey($projectId), 3600, static function () use ($projectId): array {
            $rows = [];

            foreach (ApiReferenceSetting::withoutGlobalScopes()->where('project_id', $projectId)->get() as $row) {
                $rows[$row->scope_key] = [
                    'renderer' => $row->renderer,
                    'try_it_out_origins' => $row->try_it_out_origins ?? [],
                ];
            }

            return $rows;
        });
    }

    private static function cacheKey(string $projectId): string
    {
        $epoch = Cache::get(self::epochKey($projectId));

        return 'openapi:settings:'.bin2hex($projectId).':'.(is_numeric($epoch) ? (int) $epoch : 0);
    }

    private static function epochKey(string $projectId): string
    {
        return 'openapi:settings-epoch:'.bin2hex($projectId);
    }

    /** @throws \InvalidArgumentException */
    private static function assertRenderer(string $renderer): void
    {
        if (! in_array($renderer, self::RENDERERS, true)) {
            throw new \InvalidArgumentException("Unknown renderer [{$renderer}]; expected one of ".implode(', ', self::RENDERERS).'.');
        }
    }
}
