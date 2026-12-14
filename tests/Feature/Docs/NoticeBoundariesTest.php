<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\GeneratedBlocks;
use App\Docs\NoticeBoundaries;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 §13/5: NOTICE records every licence boundary, generated from what ships (RM-151).
 *
 * NOTICE was hand-written and recorded none of the boundaries §13/5 lists.
 * The first and last tests fail on that file; the rest hold the generator to
 * the rule that a new copyleft dependency cannot ship unrecorded.
 */
final class NoticeBoundariesTest extends TestCase
{
    #[Test]
    public function notice_records_each_boundary_the_specification_names_and_is_current(): void
    {
        $notice = (string) file_get_contents(base_path('NOTICE'));

        $this->assertSame($notice, GeneratedBlocks::replace($notice, 'licence-boundaries', NoticeBoundaries::toText()), 'run `php artisan docup:docs:render`');

        foreach (['matomo/device-detector', 'LGPL-3.0-or-later', 'BUSL-1.1', 'Typesense: GPL-3.0', 'documentation (docs/)'] as $named) {
            $this->assertStringContainsString($named, $notice);
        }
    }

    #[Test]
    public function a_shipped_copyleft_dependency_with_no_recorded_boundary_cannot_be_rendered(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('acme/copyleft ships under GPL-3.0-only');

        NoticeBoundaries::toText($this->composer(['acme/copyleft', '1.0.0', ['GPL-3.0-only']]), $this->npm());
    }

    #[Test]
    public function a_dual_licence_is_taken_under_its_permissive_option_and_a_permissive_one_is_not_listed(): void
    {
        $text = NoticeBoundaries::toText(
            $this->composer(['acme/dual', '2.0.0', ['GPL-3.0-only', 'MIT']], ['acme/plain', '1.0.0', ['MIT']]),
            $this->npm(['node_modules/plain-js', '1.0.0', 'ISC', false]),
        );

        $this->assertStringContainsString('* acme/dual 2.0.0: GPL-3.0-only OR MIT. DocUp takes it under MIT.', $text);
        $this->assertStringNotContainsString('acme/plain', $text);
        $this->assertStringNotContainsString('plain-js', $text);
    }

    /** A development dependency is not distributed, so it neither appears nor needs a boundary. */
    #[Test]
    public function development_dependencies_are_neither_listed_nor_required_to_have_a_boundary(): void
    {
        $lock = (string) json_encode(['packages' => [], 'packages-dev' => [['name' => 'acme/dev-gpl', 'version' => '1.0.0', 'license' => ['GPL-3.0-only']]]]);

        $text = NoticeBoundaries::toText($lock, $this->npm(['node_modules/axe-like', '4.0.0', 'MPL-2.0', true]));

        $this->assertStringNotContainsString('acme/dev-gpl', $text);
        $this->assertStringNotContainsString('axe-like', $text);
    }

    #[Test]
    public function a_shipped_npm_copyleft_package_is_held_to_the_same_rule(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('npm:copyleft-js ships under MPL-2.0');

        NoticeBoundaries::toText($this->composer(), $this->npm(['node_modules/copyleft-js', '1.0.0', 'MPL-2.0', false]));
    }

    /**
     * The two service sentences are claims about the code: no Typesense
     * driver exists, and the Meilisearch allowlist test the NOTICE names does.
     */
    #[Test]
    public function the_service_sentences_are_true_of_the_code(): void
    {
        $this->assertSame([], glob(base_path('app/Search/Engines/*Typesense*')) ?: []);
        $this->assertFileExists(base_path('app/Search/Engines/MeilisearchEngine.php'));
        $this->assertStringContainsString(
            'function test_the_search_transport_cannot_reach_an_enterprise_feature',
            (string) file_get_contents(base_path('tests/Arch/SearchArchitectureTest.php')),
        );
    }

    /**
     * @param  array{string, string, list<string>}  ...$packages
     */
    private function composer(array ...$packages): string
    {
        return (string) json_encode(['packages' => array_map(
            static fn (array $p): array => ['name' => $p[0], 'version' => $p[1], 'license' => $p[2]],
            $packages,
        ), 'packages-dev' => []]);
    }

    /**
     * @param  array{string, string, string, bool}  ...$packages
     */
    private function npm(array ...$packages): string
    {
        $entries = ['' => ['name' => 'docup']];

        foreach ($packages as [$path, $version, $licence, $dev]) {
            $entries[$path] = ['version' => $version, 'license' => $licence, 'dev' => $dev];
        }

        return (string) json_encode(['packages' => $entries]);
    }
}
