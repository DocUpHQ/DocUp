<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source;

use App\Builds\BuildFailure;
use App\Builds\FailureClass;
use App\Builds\Stage;
use App\Config\ConfigParser;
use App\Config\ConfigRefused;
use App\Config\ConfigRejection;
use App\Models\Repository;

/**
 * Which submodules the fetcher checks out, as its environment (§8.3.5, RM-583).
 *
 * 🛑 Submodules were never fetched: the repository's opt-in and the
 * configuration's `submodules` keys were accepted, stored and echoed, and the
 * fetcher ran no `git submodule` command, so a site built with empty
 * submodule directories and nobody was told. Now:
 *
 *  - Only a repository that has opted in fetches any (`submodules_enabled`),
 *    and a configuration asking for submodules on one that has not fails the
 *    build saying so, rather than building without them.
 *  - With the opt-in, every submodule is fetched unless `submodules.include`
 *    names some (or `exclude: all` names none), less `submodules.exclude`.
 *  - Never recursively. `recursive: true` fails the build: §8.3.5 has no
 *    recursion to give, and building without it would be the silence this
 *    replaced.
 *
 * The values reach the fetcher as environment, which holds nothing secret;
 * the fetcher refuses a path that starts with a dash or a slash or holds `..`,
 * and its credential is scoped to the repository's own host, so a submodule
 * elsewhere is fetched without it.
 */
final class Submodules
{
    /**
     * The fetcher's environment for a checkout.
     *
     * @param  string|null  $configuration  the configuration file the probe found, or null
     * @return array<string, string> `DOCUP_SUBMODULES` (`all` or one path a line) and
     *                               `DOCUP_SUBMODULES_EXCLUDE`, or nothing when none are fetched
     *
     * @throws BuildFailure when the configuration asks for what cannot be given
     */
    public static function environment(Repository $repository, ?string $configuration): array
    {
        $declared = ['declared' => false, 'include' => null, 'exclude' => [], 'recursive' => false];

        if ($configuration !== null) {
            try {
                $declared = ConfigParser::parse($configuration, 'probe')->submodules();
            } catch (ConfigRefused) {
                // validate_config reports what is wrong with the file; nothing is fetched meanwhile.
                return [];
            }
        }

        if ($declared['recursive']) {
            throw BuildFailure::of(FailureClass::Config, ConfigRejection::SubmodulesRecursive->value, Stage::Fetch);
        }

        $asked = $declared['include'] === 'all' || (is_array($declared['include']) && $declared['include'] !== []);

        if (! $repository->submodules_enabled) {
            if ($asked) {
                throw BuildFailure::of(FailureClass::Config, ConfigRejection::SubmodulesNotEnabled->value, Stage::Fetch);
            }

            return [];
        }

        if ($declared['exclude'] === 'all' && ! $asked) {
            return [];
        }

        $include = $declared['include'];

        return [
            'DOCUP_SUBMODULES' => $include === null || $include === 'all' ? 'all' : implode("\n", $include),
            'DOCUP_SUBMODULES_EXCLUDE' => is_array($declared['exclude']) ? implode("\n", $declared['exclude']) : '',
        ];
    }
}
