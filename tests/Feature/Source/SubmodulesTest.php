<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Source;

use App\Builds\BuildFailure;
use App\Models\Repository;
use App\Source\Submodules;
use Tests\TestCase;

/**
 * 🛑 RM-583 (§8.3.5): what the fetcher is told to check out, from the
 * repository's opt-in and the configuration's `submodules`.
 *
 * Both were accepted and ignored, so a site built without its submodules and
 * nobody was told; and `recursive: true`, which §8.3.5 cannot give, passed in
 * silence.
 */
final class SubmodulesTest extends TestCase
{
    public function test_an_opted_in_repository_fetches_every_submodule_unless_told_otherwise(): void
    {
        $this->assertSame(['DOCUP_SUBMODULES' => 'all', 'DOCUP_SUBMODULES_EXCLUDE' => ''], Submodules::environment($this->repository(true), null));
        $this->assertSame(
            ['DOCUP_SUBMODULES' => "vendor/theme\nshared", 'DOCUP_SUBMODULES_EXCLUDE' => 'shared'],
            Submodules::environment($this->repository(true), $this->config("submodules:\n  include: [vendor/theme, shared]\n  exclude: [shared]\n")),
        );
        $this->assertSame([], Submodules::environment($this->repository(true), $this->config("submodules:\n  exclude: all\n")));
    }

    public function test_a_repository_that_has_not_opted_in_fetches_none(): void
    {
        $this->assertSame([], Submodules::environment($this->repository(false), null));
        $this->assertSame([], Submodules::environment($this->repository(false), $this->config("submodules:\n  exclude: all\n")));
    }

    /** 🛑 Asked for and not opted in: the build says so, rather than building without them. */
    public function test_asking_for_submodules_without_the_opt_in_fails_the_build(): void
    {
        try {
            Submodules::environment($this->repository(false), $this->config("submodules:\n  include: all\n"));
            $this->fail('submodules were asked for and silently not fetched');
        } catch (BuildFailure $failure) {
            $this->assertSame('config.submodules_not_enabled', $failure->identifier());
        }
    }

    /** 🛑 §8.3.5 has no recursion to give, and a build without it is refused rather than run. */
    public function test_recursive_submodules_fail_the_build(): void
    {
        try {
            Submodules::environment($this->repository(true), $this->config("submodules:\n  include: all\n  recursive: true\n"));
            $this->fail('recursive: true passed in silence');
        } catch (BuildFailure $failure) {
            $this->assertSame('config.submodules_recursive', $failure->identifier());
            $this->assertStringContainsString('one level deep', $failure->userMessage());
        }
    }

    private function repository(bool $optedIn): Repository
    {
        $repository = new Repository;
        $repository->submodules_enabled = $optedIn;

        return $repository;
    }

    private function config(string $tail): string
    {
        return "version: 2\nmkdocs:\n  configuration: mkdocs.yml\n".$tail;
    }
}
