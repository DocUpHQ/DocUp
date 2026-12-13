<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

use App\Support\Refusal;

/**
 * A §8.2.9 role-inheritance change or approval that was refused (RM-77).
 *
 * The messages are written for the operator who ran the command: each says
 * what would have to be different for the change to go through.
 */
final class InheritanceChangeRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        /** The second half of the `inheritance.<reason>` identifier. */
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * The actor lacks `project.inheritance.override` on the project.
     */
    public static function notAuthorised(): self
    {
        return new self('not_authorised', 'you may not change role inheritance on this project (project.inheritance.override)');
    }

    /**
     * The actor lacks `organisation.update` on the organisation.
     */
    public static function notAuthorisedForOrganisation(): self
    {
        return new self('not_authorised_for_organisation', 'you may not change this organisation\'s settings (organisation.update)');
    }

    /**
     * §8.2.9: the person approving a change is the person who asked for it.
     */
    public static function ownRequest(): self
    {
        return new self('own_request', 'a change you requested needs a different person to approve it (SPEC 8.2.9)');
    }

    /**
     * The request was approved, superseded or has lapsed.
     */
    public static function notPending(): self
    {
        return new self('not_pending', 'that request is not pending: it was approved, superseded or has lapsed');
    }

    /**
     * §8.19.1's stable identifier, `inheritance.<reason>`.
     */
    public function identifier(): string
    {
        return 'inheritance.'.$this->reason;
    }
}
