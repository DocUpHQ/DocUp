<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Audit\CanonicalJson;
use App\Builds\Fragments\FragmentDigest;
use PHPUnit\Framework\TestCase;

/**
 * The three halves §8.5.19's fragment digest is built from.
 *
 * 🛑 The fragment digest is the content key: a fragment whose digest matches
 * is served, not rebuilt. An input a half leaves out would let one build's
 * output be served for another's, so each test changes one input alone and
 * expects the half to move, and pins the half's exact encoding so a renamed
 * or dropped field cannot pass for the same key.
 */
final class FragmentDigestTest extends TestCase
{
    /** The source half reads the commit, the path without its slashes, and the ref. */
    public function test_the_source_half_reads_the_commit_and_the_path_without_its_slashes(): void
    {
        $sha = str_repeat('a', 40);

        $this->assertSame(
            hash('sha256', CanonicalJson::encode(['commit_sha' => $sha, 'source_path' => 'docs', 'ref' => 'main'])),
            FragmentDigest::sourceDigestFor($sha, '/docs/', 'main'),
        );

        // 🛑 RM-566: main and the tag v1.0 at one commit are two fragments.
        $this->assertNotSame(FragmentDigest::sourceDigestFor($sha, 'docs', 'main'), FragmentDigest::sourceDigestFor($sha, 'docs', 'v1.0'));
        $this->assertSame(FragmentDigest::sourceDigestFor($sha, 'docs', 'main'), FragmentDigest::sourceDigestFor($sha, '/docs/', 'main'));
        $this->assertNotSame(FragmentDigest::sourceDigestFor($sha, 'docs', 'main'), FragmentDigest::sourceDigestFor($sha, 'sdk', 'main'));
        $this->assertNotSame(FragmentDigest::sourceDigestFor($sha, 'docs', 'main'), FragmentDigest::sourceDigestFor(str_repeat('b', 40), 'docs', 'main'));
    }

    /**
     * The environment half reads an image with no pinned digest as
     * `unpinned`, and moves with the image, its digest and the toolchain.
     */
    public function test_the_environment_half_reads_an_image_with_no_digest_as_unpinned(): void
    {
        $this->assertSame(
            hash('sha256', CanonicalJson::encode(['image_key' => 'mkdocs', 'image_digest' => 'unpinned', 'toolchain' => 'mkdocs'])),
            FragmentDigest::envDigestFor('mkdocs', null, 'mkdocs'),
        );

        $pinned = FragmentDigest::envDigestFor('mkdocs', 'sha256:'.str_repeat('1', 64), 'mkdocs');

        $this->assertNotSame(FragmentDigest::envDigestFor('mkdocs', null, 'mkdocs'), $pinned);
        $this->assertNotSame($pinned, FragmentDigest::envDigestFor('sphinx', 'sha256:'.str_repeat('1', 64), 'mkdocs'));
        $this->assertNotSame($pinned, FragmentDigest::envDigestFor('mkdocs', 'sha256:'.str_repeat('2', 64), 'mkdocs'));
        $this->assertNotSame($pinned, FragmentDigest::envDigestFor('mkdocs', 'sha256:'.str_repeat('1', 64), 'mkdocs@2'));
    }

    /**
     * The configuration half reads no generator configuration as empty, and
     * moves with the file, the shell semantics, the build context and the
     * generator configuration.
     */
    public function test_the_configuration_half_reads_no_generator_configuration_as_empty(): void
    {
        $this->assertSame(
            hash('sha256', CanonicalJson::encode([
                'file' => 'file-digest',
                'shell_semantics' => 'strict',
                'build_context_mode' => 'component',
                'generator_configuration' => '',
            ])),
            FragmentDigest::configDigestFor('file-digest', 'strict', 'component', null),
        );

        $digest = FragmentDigest::configDigestFor('file-digest', 'strict', 'component', 'mkdocs.yml');

        foreach ([
            'the file' => FragmentDigest::configDigestFor('other-file', 'strict', 'component', 'mkdocs.yml'),
            'the shell semantics' => FragmentDigest::configDigestFor('file-digest', 'posix', 'component', 'mkdocs.yml'),
            'the build context' => FragmentDigest::configDigestFor('file-digest', 'strict', 'repository', 'mkdocs.yml'),
            'the generator configuration' => FragmentDigest::configDigestFor('file-digest', 'strict', 'component', 'docs/mkdocs.yml'),
        ] as $input => $other) {
            $this->assertNotSame($digest, $other, "{$input} did not move the configuration half");
        }
    }

    /**
     * The whole digest moves with §8.7.11's base path and with the fragment
     * version, and not with the order the public variables arrive in.
     *
     * The base path is the fifth input the constructor explains: two mounts
     * of one component at two prefixes render different links, so a fragment
     * built for one must never be served for the other, and a component built
     * `relative` (null) differs from one built at the root (''). The version
     * is bumped when the same inputs would produce different output, and a
     * bump must retire every fragment built before it.
     */
    public function test_the_digest_moves_with_the_base_path_and_the_version_and_not_with_order(): void
    {
        $digest = static fn (array $publicEnv, ?string $basePath = null, int $version = FragmentDigest::FRAGMENT_VERSION): FragmentDigest => new FragmentDigest('source', 'environment', 'configuration', $publicEnv, $version, $basePath);

        $plain = $digest(['B' => '2', 'A' => '1']);

        $this->assertSame($plain->hex(), $digest(['A' => '1', 'B' => '2'])->hex());
        $this->assertNotSame($plain->hex(), $digest(['A' => '1', 'B' => '2'], '')->hex());
        $this->assertNotSame($digest(['A' => '1'], '/sdk/')->hex(), $digest(['A' => '1'], '/api/')->hex());
        $this->assertNotSame(
            $plain->hex(),
            $digest(['A' => '1', 'B' => '2'], null, FragmentDigest::FRAGMENT_VERSION + 1)->hex(),
        );
        $this->assertSame(hex2bin($plain->hex()), $plain->bytes());
    }
}
