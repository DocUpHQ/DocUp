<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Versions\DefaultVersionPointer;
use App\Versions\VersionRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.6.14's operator half: point a project's default version at a version.
 *
 * 🛑 RM-317. §8.6.14 says the pointer "MUST be settable by an operator and by
 * an automation rule". Automation, the importers and the dogfood provisioner
 * all set it; no route or command did. The fallback is the `latest` or
 * `stable` channel, which a repository's refs decide, so a project published
 * only by upload never had a default and its address, `/`, was a 404 for
 * every reader.
 *
 * 🛑 Through {@see DefaultVersionPointer::set()}, never the column: that is
 * where the audit row and the routing-epoch bump are, and a pointer written
 * without the bump would leave `/` redirecting to the old default from the
 * routing cache.
 */
final class DefaultVersionController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  DefaultVersionPointer  $pointer  the one writer of `projects.default_version_id`
     */
    public function __construct(private readonly DefaultVersionPointer $pointer) {}

    /**
     * Make this version the project's default (§8.6.14).
     *
     * @throws VersionRefused when the version is not active, which the pointer refuses
     */
    public function __invoke(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);
        $owner = $resolved->project;

        if (! $owner instanceof Project) {
            throw $this->notFound();
        }

        $this->pointer->set($owner, $resolved, $this->actor($request));

        return new JsonResponse(['data' => Presenter::version($resolved)]);
    }
}
