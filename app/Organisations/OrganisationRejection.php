<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Organisations;

/**
 * Why an organisation write was declined (§8.2.1).
 *
 * The identifiers are part of the public contract once shipped (§8.1.11):
 * §8.19.1's OpenAPI document names them.
 */
enum OrganisationRejection: string
{
    /** The slug cannot be a URL path segment or a subdomain label. */
    case SlugUnusable = 'organisation.slug_unusable';

    /** Reported from the unique index, never from a prior SELECT. */
    case SlugTaken = 'organisation.slug_taken';
}
