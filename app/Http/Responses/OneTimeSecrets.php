<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Responses;

use Inertia\Response;

/**
 * 🛑 A secret shown once travels as Inertia flash data, never as a prop
 * (§8.13.6, RM-694).
 *
 * Inertia keeps every page's props in `window.history.state`, and Back
 * rebuilds a page from that state without asking the server: an API token,
 * an invitation link or a webhook secret sent as a prop was on screen again
 * after the person had moved on. Flash data is the one key Inertia leaves out
 * of history, so a secret sent this way is shown on the response it was
 * issued for and on no page rebuilt later.
 */
final class OneTimeSecrets
{
    /**
     * Flash each secret that is present onto the page.
     *
     * @param  array<string, mixed>  $secrets  keyed as the page reads them from `page.flash`
     */
    public static function on(Response $page, array $secrets): Response
    {
        foreach ($secrets as $key => $value) {
            if ($value !== null) {
                $page->flash($key, $value);
            }
        }

        return $page;
    }
}
