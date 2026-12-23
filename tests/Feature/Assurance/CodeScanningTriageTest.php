<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The scanner triage's reasons hold for every container they are given for
 * (§9.4).
 *
 * The triage dismissed findings because "in every container DocUp runs, all
 * capabilities are dropped". The build runner adds three and runs as root, so
 * for it the reason was untrue (RM-783, B41-13). A service that adds a
 * capability must now be named in the triage, which gives it its own reasons.
 */
final class CodeScanningTriageTest extends TestCase
{
    private const string TRIAGE = 'resources/assurance/code-scanning-triage.md';

    public function test_every_service_that_adds_a_capability_is_named_in_the_triage(): void
    {
        $triage = (string) file_get_contents(base_path(self::TRIAGE));
        $privileged = [];

        foreach (glob(base_path('compose*.yaml')) ?: [] as $file) {
            $compose = Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS);
            $services = is_array($compose) && is_array($compose['services'] ?? null) ? $compose['services'] : [];

            foreach ($services as $name => $service) {
                $added = is_array($service) ? ($service['cap_add'] ?? []) : [];

                // `!reset []` takes away what another file added.
                if ($added instanceof TaggedValue || $added === []) {
                    continue;
                }

                $privileged[] = (string) $name;
            }
        }

        $this->assertContains('runner', $privileged, 'the compose files were read');

        foreach (array_unique($privileged) as $name) {
            $this->assertStringContainsString('**`'.$name.'`**', $triage, 'the triage gives no reasons for `'.$name.'`, which adds capabilities');
        }
    }
}
