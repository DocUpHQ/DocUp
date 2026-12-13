<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Artifacts;

use App\Artifacts\RootAbsoluteReferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * §8.11.5's ingest-time question, case by case (Phase 43, RM-49 B-60).
 *
 * The error that matters is a false "no": it serves a stylesheet-less page at
 * a prefix. A false "yes" only costs the project its own page there. So the
 * positive cases are the long list.
 */
final class RootAbsoluteReferencesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function rootAbsolute(): iterable
    {
        yield 'a stylesheet link' => ['<link rel="stylesheet" href="/assets/main.css">'];
        yield 'a script, single-quoted' => ["<script src='/js/app.js'></script>"];
        yield 'unquoted' => ['<img src=/logo.png>'];
        yield 'spaced' => ['<a href = "/">home</a>'];
        yield 'upper case' => ['<A HREF="/index.html">'];
        yield 'base re-anchors everything' => ['<base href="/">'];
        yield 'a form action' => ['<form action="/search/">'];
        yield 'a CSS url()' => ['<style>body{background:url(/bg.png)}</style>'];
        yield 'a quoted CSS url()' => ['<div style="background:url(\'/bg.png\')"></div>'];
        yield 'a CSS import' => ['<style>@import "/theme.css";</style>'];
        yield 'a meta refresh' => ['<meta http-equiv="refresh" content="0; url=/en/latest/">'];
        yield 'srcset, first candidate' => ['<img srcset="/a.png 1x, b.png 2x">'];
        yield 'srcset, a later candidate' => ['<img srcset="a.png 1x, /b.png 2x">'];
        yield 'a video poster' => ['<video poster="/p.jpg"></video>'];
        yield 'an SVG xlink' => ['<use xlink:href="/sprite.svg#i"></use>'];
        yield 'Sphinx-notfound-page, prefixed' => ['<link rel="stylesheet" href="/en/latest/_static/pygments.css">'];
    }

    /** @return iterable<string, array{string}> */
    public static function notRootAbsolute(): iterable
    {
        yield 'relative' => ['<link rel="stylesheet" href="assets/main.css">'];
        yield 'dot-relative' => ['<script src="./js/app.js"></script>'];
        yield 'parent-relative' => ['<img src="../logo.png">'];
        yield 'scheme-relative' => ['<script src="//cdn.example.com/x.js"></script>'];
        yield 'absolute' => ['<link href="https://fonts.example.com/f.css" rel="stylesheet">'];
        yield 'a fragment' => ['<a href="#top">top</a>'];
        yield 'mailto' => ['<a href="mailto:docs@example.com">mail</a>'];
        yield 'inline style only' => ['<style>p{color:red}</style><p>missing</p>'];
        yield 'a slash in prose' => ['<p>Try 1/2 the speed, or and/or.</p>'];
        yield 'relative srcset' => ['<img srcset="a.png 1x, b.png 2x">'];
    }

    #[DataProvider('rootAbsolute')]
    public function test_a_root_absolute_reference_is_seen(string $html): void
    {
        $this->assertTrue(RootAbsoluteReferences::in('<!doctype html><html><head></head><body>'.$html.'</body></html>'));
    }

    #[DataProvider('notRootAbsolute')]
    public function test_a_reference_that_resolves_anywhere_is_not_counted(string $html): void
    {
        $this->assertFalse(RootAbsoluteReferences::in('<!doctype html><html><head></head><body>'.$html.'</body></html>'));
    }

    /** `/\host` is scheme-relative to a browser, and so is not root-absolute. */
    public function test_a_backslash_after_the_slash_is_scheme_relative(): void
    {
        $this->assertFalse(RootAbsoluteReferences::in('<img src="/\\evil.example/x.png">'));
    }
}
