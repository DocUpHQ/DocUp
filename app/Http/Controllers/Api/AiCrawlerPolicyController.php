<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Projects\AiCrawlerSettings;
use App\Seo\AiCrawlers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * §8.24.17's AI crawler policy through API v3, beside the dashboard's
 * (§8.19.1's parity): the same service, so the same rules and the same audit
 * row.
 */
final class AiCrawlerPolicyController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  AiCrawlerSettings  $settings  the one reader and writer of the policy */
    public function __construct(private readonly AiCrawlerSettings $settings) {}

    /** The project's three choices, what each comes to, and the agents each names. */
    public function index(string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse(['data' => Presenter::aiCrawlerPolicy($this->settings->describe($resolved))]);
    }

    /** Change any of the three choices; a kind left out is unchanged. */
    public function update(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $rules = [];

        foreach (array_keys(AiCrawlers::KINDS) as $kind) {
            $rules[$kind] = ['sometimes', 'string', Rule::in(AiCrawlers::CHOICES)];
        }

        /** @var array<string, string> $choices */
        $choices = $request->validate($rules);

        $this->settings->set($resolved, $choices, $this->actor($request));
        $resolved->refresh();

        return new JsonResponse(['data' => Presenter::aiCrawlerPolicy($this->settings->describe($resolved))]);
    }
}
