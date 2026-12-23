<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Seo;

use App\Seo\AiCrawlers;
use App\Seo\RobotsTxt;
use Tests\TestCase;

/**
 * §8.24.17: "The default is the installation's, shipped as allow, so an
 * upgrade changes no installation's `robots.txt`."
 *
 * The two files below are what `RobotsTxt::render()` wrote before §8.24.17
 * existed, kept as literals. They are the snapshot: a change that altered a
 * single byte of either, with nothing refused, fails here.
 */
final class RobotsTxtSnapshotTest extends TestCase
{
    private const string BEFORE_INDEXABLE = "User-agent: *\nAllow: /\n\nDisallow: /_/\n\nSitemap: https://docs.example.test/sitemap.xml\n";

    private const string BEFORE_ALIAS = "User-agent: *\nDisallow: /\n";

    public function test_with_nothing_refused_the_file_is_byte_identical_to_before(): void
    {
        $this->assertSame(self::BEFORE_INDEXABLE, RobotsTxt::render(true, 'https://docs.example.test/sitemap.xml'));
        $this->assertSame(self::BEFORE_INDEXABLE, RobotsTxt::render(true, 'https://docs.example.test/sitemap.xml', []));
        $this->assertSame(self::BEFORE_ALIAS, RobotsTxt::render(false, null));
    }

    public function test_an_alias_or_preview_host_still_disallows_everything_whatever_is_refused(): void
    {
        $this->assertSame(self::BEFORE_ALIAS, RobotsTxt::render(false, null, ['GPTBot', 'ClaudeBot']));
    }

    public function test_a_refused_agent_gets_a_group_of_its_own_ahead_of_everyone_else(): void
    {
        $robots = RobotsTxt::render(true, null, ['GPTBot', 'ClaudeBot'], '/docs');

        $this->assertSame(
            "User-agent: GPTBot\nDisallow: /docs/\n\nUser-agent: ClaudeBot\nDisallow: /docs/\n\nUser-agent: *\nAllow: /\n\nDisallow: /_/\n",
            $robots,
        );
    }

    /**
     * 🛑 The shipped list: every token is a robots.txt token and nothing that
     * could end the line, every kind is one of the three, and every entry
     * names its operator's own page.
     */
    public function test_the_shipped_list_is_well_formed_and_covers_every_kind(): void
    {
        $list = AiCrawlers::list();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $list['reviewed']);
        $this->assertNotSame([], $list['agents']);

        $kinds = [];

        foreach ($list['agents'] as $agent) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $agent['token']);
            $this->assertStringStartsWith('https://', $agent['source'], $agent['token'].' cites its operator');
            $this->assertNotSame('', $agent['operator'], $agent['token']);
            $kinds[$agent['category']] = true;
        }

        $this->assertSame(['training', 'search', 'user'], array_keys(array_intersect_key(array_flip(array_keys(AiCrawlers::KINDS)), $kinds)));
        $this->assertCount(count($list['agents']), array_unique(array_column($list['agents'], 'token')), 'no token twice');
    }

    public function test_inherit_takes_the_installation_default_and_only_refuse_refuses(): void
    {
        config(['docup.ai_crawlers.training' => 'refuse', 'docup.ai_crawlers.search' => 'something else']);

        $this->assertSame('refuse', AiCrawlers::effective('training', 'inherit'));
        $this->assertSame('allow', AiCrawlers::effective('training', 'allow'));
        $this->assertSame('allow', AiCrawlers::effective('search', 'inherit'), 'anything but refuse reads as allow');
        $this->assertSame('refuse', AiCrawlers::effective('user', 'refuse'));
        $this->assertTrue(AiCrawlers::reservesTdm('inherit'));
        $this->assertFalse(AiCrawlers::reservesTdm('allow'));
    }
}
