<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Support\Refusal;

/**
 * A project write that will not be performed.
 *
 * Thrown rather than returned, for the reason `CollectionRefused` and
 * `DomainRefused` are: a result object that must be inspected is one somebody
 * eventually does not inspect.
 */
final class ProjectRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly ProjectRejection $rejection,
        public readonly string $detail = '',
    ) {
        parent::__construct($rejection->value.($detail === '' ? '' : ': '.$detail));
    }

    /**
     * Refuse for one of {@see ProjectRejection}'s reasons.
     *
     * @param  string  $detail  appended to the identifier after a colon; empty adds nothing
     */
    public static function of(ProjectRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail);
    }

    public function identifier(): string
    {
        return $this->rejection->value;
    }
}
