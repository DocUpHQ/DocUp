<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

/**
 * A §8.2.9 role-inheritance change or approval that was refused (RM-77).
 *
 * The messages are written for the operator who ran the command: each says
 * what would have to be different for the change to go through.
 */
final class InheritanceChangeRefused extends \RuntimeException
{
    public static function notAuthorised(): self
    {
        return new self('you may not change role inheritance on this project (project.inheritance.override)');
    }

    public static function notAuthorisedForOrganisation(): self
    {
        return new self('you may not change this organisation\'s settings (organisation.update)');
    }

    public static function ownRequest(): self
    {
        return new self('a change you requested needs a different person to approve it (SPEC 8.2.9)');
    }

    public static function notPending(): self
    {
        return new self('that request is not pending: it was approved, superseded or has lapsed');
    }
}
