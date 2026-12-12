<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Auth\Providers\BindingContext;

/**
 * What a reader's SSO start request is for, as {@see ReaderSso::start()}
 * resolved it.
 *
 * 🛑 Nothing here is the reader's choice except the challenge, which is only
 * ever compared, and the return path, which is normalised. The domain, the
 * project and the binding are looked up server-side.
 */
final readonly class SsoStart
{
    /**
     * @param  string  $domainId  raw 16 bytes
     * @param  string  $organisationId  the domain's organisation
     * @param  string  $projectId  raw 16 bytes, the project the return path is mounted under
     * @param  BindingContext  $binding  the project's first usable binding of the requested type
     * @param  string  $challenge  §8.12.10's S256 challenge, already checked for shape
     * @param  string  $returnPath  normalised by {@see ReaderHandoff::safeReturnPath()}
     */
    public function __construct(
        public string $domainId,
        public string $organisationId,
        public string $projectId,
        public BindingContext $binding,
        public string $challenge,
        public string $returnPath,
    ) {}
}
