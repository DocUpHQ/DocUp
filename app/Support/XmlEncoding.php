<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * Whether a scan of an XML document's bytes sees what its parser will see.
 *
 * 🛑 DocUp refuses a document type declaration by looking for `<!DOCTYPE` in
 * the bytes, before a parser exists (§8.12.18, §8.14.11). That scan is only
 * worth something when the parser reads the same characters. A document that
 * declares UTF-7 spells `<!` as `+ADwAIQ-`, is valid UTF-8, passes the scan,
 * and has its declaration read by libxml all the same (RM-307). UTF-16 and
 * EBCDIC do it with other bytes.
 *
 * So the encoding is settled first. Each name in {@see self::READABLE} gives
 * the bytes below 0x80 their ASCII meaning, which is all the scan needs.
 */
final class XmlEncoding
{
    /**
     * The encodings a document may declare, in lower case. A document that
     * declares none is UTF-8.
     *
     * ISO-8859-1 is here because drawing programs still write it, and it cannot
     * hide markup: it differs from UTF-8 only above 0x7F.
     *
     * @var list<string>
     */
    private const array READABLE = ['utf-8', 'us-ascii', 'ascii', 'iso-8859-1'];

    /**
     * True when the document is in an encoding the byte scan can read.
     *
     * 🛑 Anything unclear is false: a declaration with no end, or one that
     * names its encoding twice or without quotes. A wrong false refuses a file
     * no identity provider or drawing program writes. A wrong true hands a
     * disguised declaration to the parser.
     */
    public static function isReadable(string $xml): bool
    {
        // UTF-16 and UTF-32 carry a NUL beside every ASCII character, and no
        // XML document may contain one.
        if (str_contains($xml, "\0")) {
            return false;
        }

        // With no declaration in ASCII the document is UTF-8, or it is in an
        // encoding libxml recognises by its first bytes, such as EBCDIC.
        if (preg_match('/\A(?:\xEF\xBB\xBF)?<\?xml\s/', $xml) !== 1) {
            return mb_check_encoding($xml, 'UTF-8');
        }

        $end = strpos($xml, '?>');

        if ($end === false) {
            return false;
        }

        $declaration = strtolower(substr($xml, 0, $end));

        return match (substr_count($declaration, 'encoding')) {
            0 => true,
            1 => preg_match('/encoding\s*=\s*(["\'])([a-z0-9._-]+)\1/', $declaration, $named) === 1
                && in_array($named[2], self::READABLE, true),
            default => false,
        };
    }
}
