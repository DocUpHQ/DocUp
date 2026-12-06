<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

use App\Addons\AddonsContract;
use App\Artifacts\ChromeInjector;
use App\Http\Middleware\RequireTokenCapability;

/**
 * 🛑 §8.16.10's reader-facing search endpoint, and its envelope.
 *
 * > §8.16.10: "Search MUST support project, collection and version filters,
 * > cross-project search within a collection, a public search API, and search
 * > analytics. Query strings MUST round-trip escaped, injected filter
 * > parameters MUST be ignored, and the penalty-box limiter MUST return 429
 * > under abuse."
 *
 * Two surfaces answer this requirement and they are deliberately different
 * endpoints:
 *
 * - {@see self::PATH} — the reader's own, on the documentation host, beside
 *   {@see AddonsContract::PATH} and under §7.3's reserved first segment so no
 *   project can mount a path that shadows it. It is what §8.15.8's combobox
 *   calls, it carries the reader's cookie, and it is `private, no-store`.
 * - {@see self::API_ROUTE} — the public API, on the dashboard host, where a
 *   machine arrives with a token instead of a session.
 *
 * 🛑 They are not one endpoint with a flag. The reader's endpoint resolves its
 * project from the request's own host and path, because that is the only thing
 * §8.9.4 permits to select a project; the API's caller names the project
 * explicitly and is authorised as an API consumer. Collapsing them would mean
 * one of the two had to accept a project identifier from somewhere the other
 * forbids, and §8.9.4's "no trusted project-resolution request header exists,
 * in any environment" is an architecture test rather than a preference.
 */
final class SearchContract
{
    /**
     * Where the reader's search lives.
     *
     * 🛑 Under §7.3's reserved first segment, beside the addons payload
     * ({@see AddonsContract::PATH}) and the chrome loader
     * ({@see ChromeInjector::LOADER_PATH}). The runtime resolves it against the
     * document's own origin — a reader on a custom domain must reach it on that
     * domain, or the request would be cross-origin, carry no cookie, and be
     * answered as anonymous while the reader was signed in.
     */
    public const string PATH = '/_/search';

    /**
     * §8.16.10's "public search API", relative to the `api/v3` prefix.
     *
     * 🛑 The project is a **route segment** and not a query parameter, which is
     * the whole of how this endpoint is authorised. `token.can:project.view`
     * ({@see RequireTokenCapability}) resolves
     * `{project}` from the route and checks both that the token grants the
     * capability and that its holder genuinely holds a role conferring it *on
     * that project*. A `?project=` parameter would have been read after the
     * middleware ran, so the capability check would have been against nothing
     * — the same shape of defect as a route that forgets the middleware
     * entirely, but harder to see because the middleware is right there in the
     * list.
     *
     * The scope filters §8.16.10 names — project, collection and version —
     * arrive inside `q` and are parsed by {@see QueryParser}, exactly as they
     * do on the reader's endpoint. One syntax, one parser, one set of tests: a
     * second filter grammar for machines would be the thing that drifts.
     */
    public const string API_ROUTE = 'projects/{project}/search';

    /**
     * The query parameter carrying what the reader typed.
     *
     * 🛑 `q`, and **nothing else is read**. §8.16.12 forbids accepting a filter
     * expression "from the client in any form", so there is no `filter`, no
     * `scope`, no `project_id` and no `fq`: the scope filters are parsed out of
     * this one string by {@see QueryParser} and re-derived server-side. A
     * parameter the endpoint ignores is a parameter nobody can smuggle through,
     * which is why the ignoring is asserted rather than assumed.
     */
    public const string QUERY = 'q';

    /**
     * The document path the search is answered in the context of.
     *
     * The same parameter {@see AddonsContract}'s endpoint takes, for the same
     * reason: this endpoint's own URI is `/_/search`, so the document that
     * carries the search box has to say where it is, and the value is
     * canonicalised rather than trusted.
     */
    public const string PATH_PARAMETER = 'path';

    /** How many results the caller wants, capped at {@see SearchQuery::MAX_LIMIT}. */
    public const string LIMIT = 'limit';

    /*
     * 🛑 A fourth parameter this endpoint accepts and does not define:
     * `App\Analytics\AnalyticsContract::CONSENT`, §8.17.1's consent assertion.
     *
     * It is not declared here on purpose. The name belongs to the requirement
     * that reads it — §8.17.1's consent hook, enforced in
     * `App\Analytics\AnalyticsGate` — and a copy in this class would be a
     * second place for it to drift, on a parameter whose entire value is that
     * the chrome runtime and the server agree about its spelling.
     *
     * 🛑 It is additive in the sense §8.1.11 means, which is why
     * {@see self::VERSION} is unchanged: a caller that has never heard of it
     * sends nothing, gets the same results, the same envelope and the same
     * status. What it changes is only whether the search contributes to
     * §8.17.5's rollup — so a non-browser caller in `required` mode is answered
     * in full and counted by nothing, which is the failure direction §8.17.1
     * requires.
     */

    /**
     * The envelope version.
     *
     * 🛑 Separate from {@see AddonsContract::VERSION} and bumped for different
     * reasons — a new result field is a search change and a new notification
     * banner is an addons change — which is the same argument
     * `AddonsContract` makes for keeping its own number apart from the theme's.
     * §8.1.11's additive rule applies: a new key is not breaking, removing one
     * or changing a value's grammar is.
     */
    public const int VERSION = 1;
}
