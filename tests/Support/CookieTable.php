<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Readers\ReaderCookies;

/**
 * 🛑 §12.4's cookie table as the tests hold it, written out by hand.
 *
 * Deliberately not read from {@see ReaderCookies}, which is what these names
 * check. The share cookie reached that class's list, and the count a test
 * asserted beside it, before §12.4 had a row for it (C-09): a test that asks
 * the class what the table says agrees with any cookie added to it. Change a
 * name here only with an amendment to §12.4 (§1.1).
 */
final class CookieTable
{
    /** §12.4's dashboard row. */
    public const string DASHBOARD = '__Host-docup_session';

    /**
     * §12.4's documentation-origin rows: every cookie a documentation origin
     * may set, and so every name a reader's browser may receive from one.
     *
     * @var list<string>
     */
    public const array DOCUMENTATION_ORIGIN = [
        '__Host-docup_rsess',
        '__Host-docup_grant',
        '__Host-docup_ck',
        '__Host-docup_state',
        /* §8.12.16's share link: the sixth row, which Phase 40 proposes for §12.4 (C-09). */
        '__Host-docup_share',
    ];
}
