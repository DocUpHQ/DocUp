<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Auth\Providers\BindingContext;

/**
 * What an agent's sign-in leg is for, as {@see AgentSignIn::start()} resolved
 * it: this browser's pending request, and a binding its organisation offers.
 */
final readonly class AgentSignInStart
{
    /**
     * @param  PendingAuthorization  $pending  this browser's request, still open
     * @param  BindingContext  $binding  active, and offered by the request's organisation
     */
    public function __construct(
        public PendingAuthorization $pending,
        public BindingContext $binding,
    ) {}
}
