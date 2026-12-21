<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Enums;

/**
 * §8.24.8's three principals. 🛑 Never a dashboard user's roles (§19/60): a
 * reader identity, a reader token or nobody.
 */
enum McpPrincipalKind: string
{
    /** A reader, authorised through OAuth by an installation or organisation binding. */
    case ReaderIdentity = 'reader_identity';

    /** A reader token (§8.12.16) whose audience includes `mcp`; its own project only. */
    case ReaderToken = 'reader_token';

    /** Nobody: public content of exposed projects, where the operator allows it. */
    case Anonymous = 'anonymous';
}
