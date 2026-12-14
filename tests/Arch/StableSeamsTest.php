<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use App\Artifacts\ArtifactStore;
use App\Auth\Providers\AuthComponent;
use App\Auth\Providers\Federation\ProvisioningDriver;
use App\Branding\BrandingToken;
use App\Branding\Chrome\HomepageBlock;
use App\Builds\PublishSource;
use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\Runner\RunnerDriver;
use App\Builds\Toolchain\ToolchainPreset;
use App\Builds\Toolchain\ToolchainPresets;
use App\Composition\DriftGate;
use App\Composition\ModeBehaviour;
use App\Domains\DomainVerifier;
use App\Notifications\NotificationChannel;
use App\Redirects\RedirectKind;
use App\Search\SearchEngine;
use App\Serving\ArtifactHandoff;
use App\Tls\CertificateSource;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * §11.4's seams, by the name the specification gives each, mapped to the type
 * that is that seam in the code (RM-112).
 *
 * The review found six of the seam names absent. Most had been built under
 * another name: `AuthProvider` is {@see AuthComponent}, and `RedirectRuleType`
 * is {@see RedirectKind}. Nothing recorded the mapping, so a reader holding
 * the specification could not tell a renamed seam from a missing one. This is
 * that record. A seam that is renamed, removed or demoted from an interface
 * fails here, by its specification name.
 *
 * Seven seams are stable interfaces, and an interface is what a second
 * implementation needs. `DocToolAdapter` is the exception the specification
 * states: its seam is declarative YAML, so a new generator is a data file and
 * a fixture, with no class.
 */
final class StableSeamsTest extends TestCase
{
    /**
     * §11.4's stable seams. Each must be an interface (or, for the toolchain,
     * a preset format), because a stable seam is one a second implementation
     * can be written against without editing the first.
     *
     * @var array<string, class-string>
     */
    private const array STABLE = [
        'ArtifactStore' => ArtifactStore::class,
        'ArtifactHandoff' => ArtifactHandoff::class,
        'PublishSource' => PublishSource::class,
        'RunnerDriver' => RunnerDriver::class,
        'SearchEngine' => SearchEngine::class,
        'AuthProvider' => AuthComponent::class,
    ];

    /**
     * §11.4's other seams: the two unstable ones and the rest of its list.
     * These are mechanisms, not promises, so their kind is recorded rather
     * than required. An enum here is a closed set that a change to the enum
     * and a test extends.
     *
     * @var array<string, array{0: class-string, 1: 'interface'|'enum'|'class'}>
     */
    private const array OTHER = [
        'AssemblyStrategy' => [ModeBehaviour::class, 'class'],
        'NotificationChannel' => [NotificationChannel::class, 'enum'],
        'DomainVerifier' => [DomainVerifier::class, 'class'],
        'CertificateSource' => [CertificateSource::class, 'interface'],
        'RedirectRuleType' => [RedirectKind::class, 'enum'],
        'ThemeTokenGroup' => [BrandingToken::class, 'class'],
        'ChromeBlock' => [HomepageBlock::class, 'enum'],
        'PublishGate' => [DriftGate::class, 'class'],
        'ProvisioningDriver' => [ProvisioningDriver::class, 'interface'],
    ];

    #[Test]
    public function every_stable_seam_is_an_interface(): void
    {
        foreach (self::STABLE as $seam => $type) {
            $this->assertTrue(interface_exists($type), "§11.4 {$seam} is {$type}, which must be an interface");
        }
    }

    #[Test]
    public function the_toolchain_seam_is_declarative_presets(): void
    {
        // §11.4: "declarative YAML toolchain presets", where a new generator
        // is a data file plus a fixture, not code.
        $this->assertTrue(class_exists(ToolchainPreset::class));

        $files = glob(ToolchainPresets::directory().'/*.yaml');
        $this->assertIsArray($files);
        $this->assertNotEmpty($files, 'DocToolAdapter has no preset files');
    }

    #[Test]
    public function every_other_seam_exists_as_recorded(): void
    {
        foreach (self::OTHER as $seam => [$type, $kind]) {
            $reflection = new \ReflectionClass($type);

            $actual = match (true) {
                $reflection->isInterface() => 'interface',
                $reflection->isEnum() => 'enum',
                default => 'class',
            };

            $this->assertSame($kind, $actual, "§11.4 {$seam} is recorded as the {$kind} {$type}");
        }
    }

    /**
     * One driver ships. §11.4 names four (`runc`, `gvisor`, `kubernetes`,
     * `external`); the first two are container runtimes the Docker driver
     * passes to `--runtime`, and the last two are §11.5's `scale` profile,
     * a driver swap behind this seam. A second driver here is that swap.
     */
    #[Test]
    public function the_runner_seam_has_its_docker_driver(): void
    {
        $drivers = [];

        foreach (glob(app_path('Builds/Runner').'/*.php') ?: [] as $file) {
            if (preg_match('/^final (?:readonly )?class (\w+) implements [^{]*\bRunnerDriver\b/m', (string) file_get_contents($file), $match) === 1) {
                $drivers[] = $match[1];
            }
        }

        $this->assertContains(class_basename(DockerRunnerDriver::class), $drivers);
    }
}
