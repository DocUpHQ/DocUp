<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Source;

use App\Source\RepositoryUrl;
use App\Source\SourceRefused;
use App\Source\SourceRejection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 RM-842: every part of a repository address is rebuilt from an allowlist
 * before it becomes the build's fetch argument or the egress client's URL.
 * An address a provider really gives is unchanged by it; a character no URI
 * path may hold is refused rather than passed on.
 */
final class RepositoryUrlCharactersTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function unchanged(): array
    {
        return [
            'https' => ['https://github.com/octo/docs.git', 'https://github.com/octo/docs'],
            'ssh' => ['ssh://git@gitlab.example.test:2222/group/sub/docs.git', 'ssh://git@gitlab.example.test:2222/group/sub/docs'],
            'scp syntax' => ['git@github.com:octo/docs.git', 'ssh://git@github.com/octo/docs'],
            'percent escapes' => ['https://dev.example.test/org/My%20Project/_git/docs', 'https://dev.example.test/org/My%20Project/_git/docs'],
            'a UTF-8 path' => ["https://git.example.test/team/caf\xC3\xA9", "https://git.example.test/team/caf\xC3\xA9"],
            'an upper-case scheme' => ['HTTPS://github.com/octo/docs', 'https://github.com/octo/docs'],
        ];
    }

    #[DataProvider('unchanged')]
    public function test_an_address_a_provider_gives_keeps_its_canonical_form(string $given, string $canonical): void
    {
        $this->assertSame($canonical, RepositoryUrl::parse($given)->canonical);
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'a quote' => ['https://github.com/octo/do"cs'],
            'an angle bracket' => ['https://github.com/octo/<docs>'],
            'a backslash' => ['https://github.com/octo\\docs'],
            'a caret' => ['https://github.com/octo/do^cs'],
            'a backtick' => ['https://github.com/octo/do`id`cs'],
            'a brace' => ['https://github.com/octo/{docs}'],
            'a pipe' => ['https://github.com/octo/do|cs'],
            'a square bracket in the path' => ['https://github.com/octo/do[cs]'],
            'a quote in the account' => ['ssh://gi"t@github.com/octo/docs'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_character_no_uri_path_may_hold_is_refused(string $given): void
    {
        try {
            RepositoryUrl::parse($given);
            $this->fail("{$given} was accepted");
        } catch (SourceRefused $refused) {
            $this->assertSame(SourceRejection::Malformed, $refused->rejection);
        }
    }
}
