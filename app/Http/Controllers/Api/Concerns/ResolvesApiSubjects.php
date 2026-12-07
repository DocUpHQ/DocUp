<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Concerns\HasUuidKey;
use App\Models\Project;
use App\Models\ProjectVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * Resolving the models an API v3 route names, the way §8.2.2 requires.
 *
 * 🛑 **The API routes carry no `SubstituteBindings`, on purpose.** The note in
 * `bootstrap/app.php` records the reason: route-model binding runs in the `web`
 * group's priority list, and hoisting the API's own middleware into that list
 * re-sorted `throttle:api` ahead of authentication — so the limiter stopped
 * seeing a token and §8.19.2's per-token limit silently degraded to the
 * anonymous per-IP one. The API therefore resolves its own models, and this is
 * the one place that does it.
 *
 * 🛑 **One body for every unreachable thing.** §8.2.2 wants "forbidden" and "no
 * such thing" indistinguishable from outside, which only holds if they are the
 * same bytes: an absent row, another tenant's row and a malformed identifier
 * all answer `{"error": "not_found"}` with 404. The tenant half is free —
 * §8.2.1's global scope means another organisation's row is not found rather
 * than found and rejected — and a comparison that does not exist cannot be got
 * wrong.
 *
 * Thrown rather than returned, because every caller would otherwise have to
 * check, and a resolution a controller forgets to check is a null reaching a
 * service that expected a model.
 */
trait ResolvesApiSubjects
{
    /**
     * The model a route segment names, or 404.
     *
     * Resolution goes through the model's **own** route-binding rule, so
     * "identifier or slug" is decided once per model rather than copied here:
     * {@see Project} accepts either, and everything using
     * {@see HasUuidKey} accepts a canonical UUID and answers 404
     * for anything that is not one (ADR 0006 — an invalid route key is 404,
     * never 500).
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     */
    protected function locate(string $model, string $reference): Model
    {
        if ($reference === '') {
            throw $this->notFound();
        }

        $resolved = (new $model)->resolveRouteBinding($reference);

        if (! $resolved instanceof $model) {
            throw $this->notFound();
        }

        return $resolved;
    }

    /**
     * A model that must belong to a parent row, or 404.
     *
     * 🛑 The ownership check is here rather than in each controller because it
     * is the same mistake every time: `DELETE /component-sources/{source}`
     * resolves a source by identifier, and a source belonging to a component
     * the caller may not touch is still *in their tenant*, so the global scope
     * does not refuse it. Without this the identifier alone would be the
     * authorisation — which is the shape §9.1.4 keeps security tokens out of
     * UUIDv7 for.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @param  string  $column  the foreign key on the child
     * @return TModel
     */
    protected function locateWithin(string $model, string $reference, string $column, string $parentId): Model
    {
        $resolved = $this->locate($model, $reference);

        if ($resolved->getAttribute($column) !== $parentId) {
            throw $this->notFound();
        }

        return $resolved;
    }

    /**
     * The version a `projects/{project}/versions/{version}` pair names, or 404.
     *
     * In the trait rather than in each controller because
     * {@see ProjectVersion::locate()} resolves the *pair* — a
     * version slug is unique only within its project — and three controllers
     * need it. Copied, the second copy is where somebody resolves the version
     * by slug alone and finds another project's.
     */
    protected function locateVersion(string $project, string $version): ProjectVersion
    {
        $resolved = ProjectVersion::locate($project, $version);

        if (! $resolved instanceof ProjectVersion) {
            throw $this->notFound();
        }

        return $resolved;
    }

    /** The one 404 body, as a throwable so a caller cannot forget to return it. */
    protected function notFound(): HttpResponseException
    {
        return new HttpResponseException(new JsonResponse(['error' => 'not_found'], 404));
    }
}
