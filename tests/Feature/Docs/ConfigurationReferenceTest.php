<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\ConfigurationReference;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The operator manual's variable index (RM-91) says what a copied
 * `.env.example` actually sets.
 *
 * `DogfoodManualTest` proves the committed page matches the renderer. These
 * tests prove the renderer is right, against rows of the real file whose
 * answers are known. A table that rendered consistently but wrongly would pass
 * the drift check for ever.
 */
final class ConfigurationReferenceTest extends TestCase
{
    #[Test]
    public function a_live_line_is_shown_over_the_commented_example_above_it(): void
    {
        // `.env.example` quotes `# DOCUP_TELEMETRY=true` as a warning two lines above the live `=false`.
        // Showing `true` would tell an operator telemetry ships on.
        $table = ConfigurationReference::toMarkdown();

        $this->assertStringContainsString('| `DOCUP_TELEMETRY` | `false` | `config/docup.php` |', $table);
        $this->assertStringContainsString('| `DOCUP_MAINTENANCE_WINDOW` | *empty* | `config/docup.php` |', $table);
    }

    #[Test]
    public function a_variable_only_shown_commented_out_says_so(): void
    {
        $this->assertStringContainsString(
            '| `DOCUP_AUDIT_RETENTION_DAYS` | `400` (commented out) | `config/retention.php` |',
            ConfigurationReference::toMarkdown(),
        );
    }

    #[Test]
    public function every_reader_is_named_and_a_variable_outside_config_is_attributed_to_the_stack(): void
    {
        $table = ConfigurationReference::toMarkdown();

        $this->assertStringContainsString('| `DOCUP_ARTIFACT_ROOT` | `/var/lib/docup/artifacts` | `config/artifacts.php`, `config/filesystems.php` |', $table);
        // Read by compose for the published port, never by config/.
        $this->assertStringContainsString('| `DOCUP_HTTPS_PORT` | `8443` | compose and `deploy/` |', $table);
    }

    #[Test]
    public function the_table_has_one_sorted_row_per_variable(): void
    {
        $lines = explode("\n", ConfigurationReference::toMarkdown());

        $this->assertSame('| Variable | Shipped in `.env.example` | Read by |', $lines[0]);
        $this->assertSame('|---|---|---|', $lines[1]);

        $names = array_map(static fn (string $row): string => explode('`', $row)[1], array_slice($lines, 2));
        $sorted = $names;
        sort($sorted);

        $this->assertSame($sorted, $names);
        $this->assertSame(array_values(array_unique($names)), $names);
        $this->assertGreaterThan(130, count($names));
    }
}
