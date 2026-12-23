<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Retention\Retention;
use App\Retention\RetentionClass;

/**
 * A refusal from the dashboard's pages, in the reader's words (§9.5.2,
 * §17 P48 D2 and D3; RM-319, RM-320).
 *
 * Each sentence ends with the identifier the API answers with (§8.19.1), so
 * what a person reads on the page can be quoted against what a script was
 * told. 🛑 A refusal nobody has worded yet still names its identifier: a new
 * refusal is then visible as itself, never as a blank or a generic error.
 */
final class RefusalWording
{
    /**
     * Why a hostname was refused (`domain.*`, §8.10).
     *
     * @param  string  $identifier  the refusal's stable identifier
     * @return string the message-file sentence and the identifier
     */
    public static function domain(string $identifier): string
    {
        return self::worded('dashboard.domains.refused', $identifier);
    }

    /**
     * Why a project was not created (`project.*`, §8.2).
     *
     * @param  string  $identifier  the refusal's stable identifier
     * @return string the message-file sentence and the identifier
     */
    public static function projectCreation(string $identifier): string
    {
        return self::worded('dashboard.project_create.refused', $identifier);
    }

    /**
     * Why a token was not created or rotated (`token.*`, §8.13.6).
     *
     * @param  string  $identifier  the refusal's stable identifier
     * @return string the message-file sentence and the identifier
     */
    public static function token(string $identifier): string
    {
        return self::worded('dashboard.tokens.refused', $identifier);
    }

    /**
     * Why a team change was refused (`team.*`, §8.2.3).
     *
     * @param  string  $identifier  the refusal's stable identifier
     * @return string the message-file sentence and the identifier
     */
    public static function team(string $identifier): string
    {
        return self::worded('dashboard.teams.refused', $identifier);
    }

    /**
     * Why a role or invitation change was refused (`role.*`, `invitation.*`,
     * §12.1, §8.2.4).
     *
     * @param  string  $identifier  the refusal's stable identifier
     * @return string the message-file sentence and the identifier
     */
    public static function member(string $identifier): string
    {
        return self::worded('dashboard.members.refused', $identifier);
    }

    /**
     * Why an outgoing webhook change was refused (`webhook.*`, §8.19.4).
     *
     * @param  string  $identifier  the refusal's stable identifier
     * @return string the message-file sentence and the identifier
     */
    public static function webhook(string $identifier): string
    {
        return self::worded('dashboard.webhooks.refused', $identifier);
    }

    /**
     * Why creating an organisation was refused (`organisation.*`, `role.*`, §8.2.1).
     *
     * @param  string  $identifier  the refusal's stable identifier
     * @return string the message-file sentence and the identifier
     */
    public static function organisation(string $identifier): string
    {
        return self::worded('dashboard.installation_organisations.refused', $identifier);
    }

    private static function worded(string $group, string $identifier): string
    {
        $key = $group.'.'.str_replace('.', '_', $identifier);

        // The configured hold, not a figure in the sentence: with 365 days, "less
        // than 90 days ago" told a person to expect a hostname back too soon
        // (RM-784, B38-6).
        $worded = __($key, ['days' => (string) app(Retention::class)->days(RetentionClass::DomainTombstones)]);

        return is_string($worded) && $worded !== $key
            ? $worded.' ('.$identifier.')'
            : (string) __($group.'.other', ['code' => $identifier]);
    }
}
