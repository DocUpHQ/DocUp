<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Auth\AccessLevel;

/**
 * §8.7.7's component ceiling, as the access kernel receives it: the ceiling of
 * the component that answers a path, or an explicit statement that no
 * component does.
 *
 * 🛑 A type, not `?AccessLevel`, and the reason is the whole of B-02 (Phase 40).
 * For nineteen phases the ceiling was an optional, nullable argument, and null
 * meant two different things: "no component answers this path" and "the caller
 * never passed it". The kernel could not tell them apart, so it skipped the
 * fifth conjunct for both, and the second meaning is exactly how that conjunct
 * stayed dead until Phase 31 (§18.23). It was still live in Phase 40: the
 * policy simulator never passed the ceiling, so it told an operator "allowed"
 * for a page that serving refused.
 *
 * Now the only way to say "no component" is {@see self::none()}, and every
 * parameter that takes this type has no default. A caller that forgets the
 * ceiling is a PHP error at runtime and a Larastan error before that, and a
 * caller that means "none" has to write it where a reviewer can see it.
 */
final readonly class ComponentCeiling
{
    private function __construct(private ?AccessLevel $level) {}

    /**
     * No component answers the path: the version's own build does, or the
     * question is about the version rather than any component's bytes. The
     * other four conjuncts decide alone.
     */
    public static function none(): self
    {
        return new self(null);
    }

    /** The matched component's ceiling, from the published manifest. */
    public static function of(AccessLevel $level): self
    {
        return new self($level);
    }

    /** The ceiling's level, or null when no component answers the path. */
    public function level(): ?AccessLevel
    {
        return $this->level;
    }

    /**
     * Whether the access a reader established satisfies the ceiling.
     *
     * With no component there is no ceiling to fail, so this is true: the
     * absence was stated by the caller, not inferred from a missing argument.
     */
    public function permits(AccessLevel $established): bool
    {
        return $this->level === null || $this->level->permittedBy($established);
    }
}
