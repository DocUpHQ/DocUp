<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Access\ReaderContext;

/**
 * What one session is on each of several projects, read together.
 *
 * An agent's search asks about up to 25 projects in one request (§8.24.5), and
 * {@see ReaderResolver::establishAs()} would read the same user, roles and
 * identity for each. {@see ReaderResolver::knownOn()} reads them once and this
 * carries them.
 *
 * 🛑 It holds facts, not decisions, and lives for one request. Each project
 * still goes through `establishAs()` and `EffectiveAccess` on its own (§12.3),
 * and nothing here may be kept: a role removed must change the next answer.
 */
final readonly class KnownReader
{
    /**
     * @param  string  $sessionId  the session these were read for
     * @param  array<string, ReaderContext>  $contexts  by raw project id
     * @param  array<string, string>  $breakGlass  open grants (§8.12.20), by raw project id
     * @param  string|null  $bindingId  the binding that vouched for the reader
     */
    public function __construct(
        private string $sessionId,
        private array $contexts,
        private array $breakGlass,
        public ?string $bindingId,
    ) {}

    /**
     * What the session is on one project.
     *
     * @throws \LogicException when it was not read for this session and project,
     *                         because a guess here would be an access decision
     */
    public function contextOn(SessionRecord $session, string $projectId): ReaderContext
    {
        if (! hash_equals($this->sessionId, $session->id) || ! isset($this->contexts[$projectId])) {
            throw new \LogicException('These reader facts were not read for this session and project.');
        }

        return $this->contexts[$projectId];
    }

    /** The open break-glass grant on one project, raw 16 bytes, or null. */
    public function breakGlassOn(string $projectId): ?string
    {
        return $this->breakGlass[$projectId] ?? null;
    }
}
