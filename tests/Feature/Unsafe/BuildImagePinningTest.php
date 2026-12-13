<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Unsafe;

use App\Unsafe\UnsafeMode;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * §8.5.14 pinning, reported — and the §20.4 flag that acknowledges it.
 *
 * This file exists because of a defect rather than a design. §20.4 reserves
 * DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES, and `config/builds.php` says that
 * `doctor` reports an unpinned image and that the flag is what a production
 * installation needs in order to boot that way. Nothing reported pinning, and
 * the flag had no reader anywhere in the codebase, until the unsafe-mode
 * registry went looking for the readers it expected to find.
 * `BuildImagePinningCheck` is now both.
 *
 * 🛑 The boot refusal is NOT here, and it does not exist anywhere: an
 * installation boots unpinned with or without the flag, so the second half of
 * `config/builds.php`'s sentence is still untrue (RM-70, S2-09). Every shipped
 * image carries a null digest by default, so refusing to boot would stop every
 * installation that has not published a pinned set, which is a release-process
 * change. This file is the reporting half, which is what §8.22.11 can honestly
 * promise today.
 *
 * One `doctor` call per test: `Illuminate\Console\Application` caches command
 * instances, so a second in-process run appends to the first run's results.
 */
final class BuildImagePinningTest extends TestCase
{
    protected function tearDown(): void
    {
        config()->set(UnsafeMode::AllowUnverifiedBuildImages->configKey(), false);

        parent::tearDown();
    }

    /** An unpinned image is named, against the section that requires pinning. */
    public function test_an_unpinned_image_is_reported(): void
    {
        config()->set('builds.images', [
            'fetch' => ['reference' => 'docup/fetch:1', 'digest' => 'sha256:'.str_repeat('a', 64)],
            'mkdocs' => ['reference' => 'docup/build-mkdocs:1', 'digest' => null],
        ]);

        $finding = $this->pinningFinding();

        $this->assertSame('warn', $finding['status']);
        $this->assertSame('SPEC 8.5.14', $finding['ref']);
        $this->assertStringContainsString('mkdocs', $finding['detail']);
        $this->assertStringNotContainsString('fetch', $finding['detail']);

        // The reason beside the rule: an operator who cannot see why pinning
        // matters turns the acknowledgement on instead of setting the digest.
        $this->assertStringContainsString('env_digest', $finding['detail']);
    }

    /**
     * 🛑 The acknowledgement is still a warning, never a pass.
     *
     * §20.4's flags record that the operator accepts a cost, not that the cost
     * stopped being paid. A flag that turned this finding green would make the
     * dashboard agree with the operator rather than with the installation,
     * which is the one thing `doctor` exists not to do.
     */
    public function test_the_acknowledgement_does_not_turn_the_finding_into_a_pass(): void
    {
        config()->set('builds.images', [
            'mkdocs' => ['reference' => 'docup/build-mkdocs:1', 'digest' => null],
        ]);
        config()->set(UnsafeMode::AllowUnverifiedBuildImages->configKey(), true);

        $finding = $this->pinningFinding();

        $this->assertSame('warn', $finding['status']);
        $this->assertSame('SPEC 20.4', $finding['ref']);
        $this->assertStringContainsString('DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES', $finding['detail']);
    }

    /** A fully pinned set is the pass, and it states how many. */
    public function test_a_fully_pinned_set_passes(): void
    {
        config()->set('builds.images', [
            'fetch' => ['reference' => 'docup/fetch:1', 'digest' => 'sha256:'.str_repeat('a', 64)],
            'mkdocs' => ['reference' => 'docup/build-mkdocs:1', 'digest' => 'sha256:'.str_repeat('b', 64)],
        ]);

        $finding = $this->pinningFinding();

        $this->assertSame('pass', $finding['status']);
        $this->assertStringContainsString('2 images pinned', $finding['detail']);
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function pinningFinding(): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $matching = array_values(array_filter(
            $results,
            static fn (array $finding): bool => $finding['check'] === 'Build image pinning',
        ));

        $this->assertCount(1, $matching, 'doctor reported no build-image pinning finding');

        return $matching[0];
    }
}
