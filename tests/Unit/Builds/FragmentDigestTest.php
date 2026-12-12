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
    /** The source half reads the commit and the path, without its slashes. */
    public function test_the_source_half_reads_the_commit_and_the_path_without_its_slashes(): void
    {
        $sha = str_repeat('a', 40);

        $this->assertSame(
            hash('sha256', CanonicalJson::encode(['commit_sha' => $sha, 'source_path' => 'docs'])),
            FragmentDigest::sourceDigestFor($sha, '/docs/'),
        );
        $this->assertSame(FragmentDigest::sourceDigestFor($sha, 'docs'), FragmentDigest::sourceDigestFor($sha, '/docs/'));
        $this->assertNotSame(FragmentDigest::sourceDigestFor($sha, 'docs'), FragmentDigest::sourceDigestFor($sha, 'sdk'));
        $this->assertNotSame(FragmentDigest::sourceDigestFor($sha, 'docs'), FragmentDigest::sourceDigestFor(str_repeat('b', 40), 'docs'));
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
}
