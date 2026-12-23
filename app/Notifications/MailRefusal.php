<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

/**
 * What a failed send says about the **recipient** (§8.18.4).
 *
 * 🛑 Usually nothing. A server that is down, a wrong password and a refused
 * sender fail for everybody, and recording them against each address stopped
 * every notification for good after one outage: the port in "smtp.example.com:587"
 * was read as a 5xx reply (RM-472).
 *
 * Symfony names the replies it was waiting for, and only `RCPT TO`, the command
 * that names the recipient, waits for these three. The answer to anything else is
 * about the server, the sender or the message.
 */
final class MailRefusal
{
    /** Symfony's words for a refused `RCPT TO`. */
    public const string OF_THE_RECIPIENT = 'Expected response code "250/251/252" but got';

    /** RFC 5321's "no such mailbox", in its three forms. */
    private const array NO_SUCH_MAILBOX = [550, 551, 553];

    /** The suppression to record against the address, or null for none. */
    public static function reasonFrom(\Throwable $failure): ?SuppressionReason
    {
        if (! $failure instanceof UnexpectedResponseException || ! str_starts_with($failure->getMessage(), self::OF_THE_RECIPIENT)) {
            return null;
        }

        $code = $failure->getCode();

        if ($code >= 400 && $code < 500) {
            return SuppressionReason::SoftBounce;
        }

        /*
         * RFC 3463's second number is the subject: 1 is the address, 2 is the
         * mailbox, and 7 is policy, such as a blocklist this server is on.
         */
        $subject = preg_match('/with message "\d{3}[ -]5\.(\d{1,3})\.\d{1,3}\b/', $failure->getMessage(), $enhanced) === 1
            ? $enhanced[1]
            : null;

        return match (true) {
            $subject === '1' => SuppressionReason::HardBounce,
            $subject === '2' => SuppressionReason::SoftBounce,
            $subject === null && in_array($code, self::NO_SUCH_MAILBOX, true) => SuppressionReason::HardBounce,
            default => null,
        };
    }
}
