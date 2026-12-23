{{--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  🛑 §8.2.7's visibility-filtered project index.

  **Everything a count could be inferred from is absent, and that is the
  requirement.** §8.2.7 says a private project's absence "MUST be
  indistinguishable from non-existence", so there is no total, no "showing N
  of M", no pagination, no alphabet index with gaps in it, and no empty-state
  text that distinguishes "nothing is public here" from "nothing exists here".
  A visitor cannot tell this installation's public list from the whole of it,
  because the page was never given the second number.

  **No bundle.** Server-rendered Blade, no Inertia, no hydration: the
  documentation apex is a crawl surface (§8.2.7 names `sitemap.xml` in the same
  sentence) and a list of links should not need JavaScript to appear.
--}}
{{-- RM-786 (B42-6): a fixed default scheme is written whichever it is. Only
     `dark` was, so a `light` default still turned dark for a visitor whose
     system is dark, with a logo made for a light page. `system` writes
     nothing and follows the visitor. --}}
@php($fixedScheme = in_array($branding->tokens['scheme.default']['light'] ?? null, ['light', 'dark'], true) ? $branding->tokens['scheme.default']['light'] : null)
<!DOCTYPE html>
<html lang="en"@if ($fixedScheme !== null) data-docup-scheme="{{ $fixedScheme }}"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $branding->installationName }}</title>

    {{--
      The canonical link points at the documentation apex from BOTH hosts.
      §8.2.7 puts this page at two places; one of them is the one a crawler
      should keep, and publishing the dashboard copy as an original would be
      the duplicate content §8.11.6 exists to prevent.
    --}}
    <link rel="canonical" href="{{ $canonical }}">

    @unless ($indexable)
        {{-- The dashboard copy. `X-Robots-Tag` is not enough on its own: a page
             fetched from a link before `robots.txt` was read is stopped by this
             and by nothing else. --}}
        <meta name="robots" content="noindex">
    @endunless

    {{-- RM-313: the installation's favicon, or DocUp's while it has none. --}}
    <link rel="icon" href="{{ $branding->faviconUrl ?? \App\Branding\DocUpMark::favicon() }}">

    {{-- The installation's compiled theme: a `:root` block of `--docup-*`
         custom properties, with its own dark-scheme variants. The rules below
         name those properties and define nothing of their own. --}}
    <link rel="stylesheet" href="{{ $branding->stylesheetUrl }}">

    {{-- RM-625: the dashboard's nonce-only policy refuses an inline style
         without the nonce. The documentation apex mints none, so its cached
         copy stays the same bytes for everybody. --}}
    <style @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        *, *::before, *::after { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 3rem 1.5rem 4rem;
            background: var(--docup-color-surface-page, #fff);
            color: var(--docup-color-text-primary, #111);
            font-family: var(--docup-font-body, system-ui, -apple-system, "Segoe UI", sans-serif);
            line-height: 1.5;
        }

        .docup-index { margin: 0 auto; max-width: 52rem; }

        .docup-index__masthead {
            display: flex;
            align-items: center;
            gap: 0.875rem;
            margin-bottom: 2.5rem;
        }

        .docup-index__logo { max-height: 2.5rem; max-width: 12rem; }

        .docup-index__name {
            margin: 0;
            font-family: var(--docup-font-heading, inherit);
            font-size: 1.5rem;
            font-weight: 600;
        }

        .docup-index__list { list-style: none; margin: 0; padding: 0; }

        .docup-index__item + .docup-index__item { margin-top: 0.75rem; }

        .docup-index__link {
            display: block;
            padding: 1rem 1.125rem;
            border: 1px solid var(--docup-color-border-subtle, #e4e4e7);
            border-radius: var(--docup-radius-medium, 0.5rem);
            background: var(--docup-color-surface-raised, #fafafa);
            color: inherit;
            text-decoration: none;
        }

        .docup-index__link:hover { border-color: var(--docup-color-border-strong, #a1a1aa); }

        .docup-index__link:focus-visible {
            outline: 2px solid var(--docup-color-focus-ring, var(--docup-color-brand-primary, #2563eb));
            outline-offset: 2px;
        }

        .docup-index__title {
            font-weight: 600;
            color: var(--docup-color-text-link, var(--docup-color-brand-primary, #2563eb));
        }

        .docup-index__description {
            margin: 0.25rem 0 0;
            color: var(--docup-color-text-secondary, #52525b);
            font-size: 0.9375rem;
        }

        .docup-index__empty { color: var(--docup-color-text-secondary, #52525b); }
    </style>
</head>
<body>
    <main class="docup-index">
        <header class="docup-index__masthead">
            @if ($branding->logoUrl !== null)
                {{-- The alt text is the installation's name, which is what the
                     logo stands for. An empty alt would hide the only thing
                     identifying the page from a screen reader. --}}
                <img class="docup-index__logo" src="{{ $branding->logoUrl }}" alt="{{ $branding->installationName }}">
            @elseif (\App\Branding\DocUpMark::standsIn($branding->installationName))
                {{-- RM-313: an installation with neither a logo nor a name of
                     its own shows DocUp's logo in place of the word. Still the
                     page's heading, and its alt text is the name it shows. --}}
                <h1 class="docup-index__name">
                    {{-- With a fixed scheme, the mark for that scheme: the
                         visitor's own preference would put the ink mark on a
                         dark page. --}}
                    @if ($fixedScheme === 'dark')
                        <img class="docup-index__logo" src="{{ \App\Branding\DocUpMark::logoDark() }}" alt="{{ $branding->installationName }}" data-docup-mark>
                    @elseif ($fixedScheme === 'light')
                        <img class="docup-index__logo" src="{{ \App\Branding\DocUpMark::logo() }}" alt="{{ $branding->installationName }}" data-docup-mark>
                    @else
                        <picture>
                            <source media="(prefers-color-scheme: dark)" srcset="{{ \App\Branding\DocUpMark::logoDark() }}">
                            <img class="docup-index__logo" src="{{ \App\Branding\DocUpMark::logo() }}" alt="{{ $branding->installationName }}" data-docup-mark>
                        </picture>
                    @endif
                </h1>
            @else
                <h1 class="docup-index__name">{{ $branding->installationName }}</h1>
            @endif
        </header>

        @if ($entries === [])
            {{-- 🛑 Wording chosen so it does not distinguish "this installation
                 has private projects you cannot see" from "this installation
                 has no projects". Both say the same sentence. --}}
            <p class="docup-index__empty">No documentation is published here yet.</p>
        @else
            <ul class="docup-index__list">
                @foreach ($entries as $entry)
                    <li class="docup-index__item">
                        <a class="docup-index__link" href="{{ $entry->url }}">
                            <span class="docup-index__title">{{ $entry->name }}</span>
                            @if ($entry->description !== null && $entry->description !== '')
                                <p class="docup-index__description">{{ $entry->description }}</p>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </main>
</body>
</html>
