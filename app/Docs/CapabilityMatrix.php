<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

use App\Auth\Capability;
use App\Auth\Role;

/**
 * §12.2's capability matrix, read from the code that enforces it.
 *
 * > "Namespaced capability strings … mapped to fixed roles only, enumerable
 * > from code and rendered as a table in the operator documentation."
 *
 * Until Phase 40 (C-19) the strings were enumerable and the table was never
 * rendered, so an operator deciding which role to give somebody had to read
 * `Role::capabilities()`. Generated for the reason every other block in
 * {@see GeneratedBlocks} is: a hand-written matrix beside the map it
 * describes is two maps, and the page is the one that goes stale. A role
 * granted a capability in code and not on the page is the dangerous
 * direction, because the page is what an operator reads before handing the
 * role out.
 */
final class CapabilityMatrix
{
    /**
     * One row per capability, in the enum's order, with the roles that hold it.
     */
    public static function toMarkdown(): string
    {
        $out = "| Capability | What it allows | Held by |\n";
        $out .= "|---|---|---|\n";

        foreach (Capability::cases() as $capability) {
            $out .= '| `'.$capability->value.'`'
                .' | '.str_replace('|', '\|', $capability->describe())
                .' | '.self::holders($capability)
                ." |\n";
        }

        return $out;
    }

    /**
     * The roles holding a capability, in the role enum's order.
     *
     * "no role" rather than an empty cell, because an empty cell reads as a
     * rendering fault and the fact it states — only a token can carry this —
     * is one an operator needs to see.
     */
    private static function holders(Capability $capability): string
    {
        $roles = [];

        foreach (Role::cases() as $role) {
            if (in_array($capability, $role->capabilities(), true)) {
                $roles[] = '`'.$role->value.'`';
            }
        }

        return $roles === [] ? 'no role' : implode(', ', $roles);
    }
}
