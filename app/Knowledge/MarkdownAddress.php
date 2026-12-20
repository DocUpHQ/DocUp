<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

/**
 * §8.24.16's address for a page's Markdown: `/_/md/<page path>`, under §7.3's
 * reserved `/_/` namespace on the page's own origin.
 *
 * One home for the spelling, because three places write it — the page's
 * `rel="alternate"` link, `llms.txt`, and the controller that reads it back —
 * and an address one of them spelled differently would be a link to a 404.
 */
final class MarkdownAddress
{
    /** The reserved prefix. */
    public const string PREFIX = '/_/md';

    /** The Markdown address of a documentation path. */
    public static function for(string $page): string
    {
        return self::PREFIX.'/'.ltrim($page, '/');
    }

    /**
     * The documentation path a Markdown address is about: everything after
     * the prefix, as the page's own request would spell it.
     */
    public static function page(string $address): string
    {
        $page = substr($address, strlen(self::PREFIX));

        return $page === '' ? '/' : $page;
    }
}
