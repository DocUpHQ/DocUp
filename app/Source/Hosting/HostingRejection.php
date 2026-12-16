<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

/** Why a provider's API could not do what was asked (§8.3.6, §8.3.7). */
enum HostingRejection: string
{
    /** DocUp has no client for this provider's API. */
    case ProviderUnsupported = 'hosting.provider_unsupported';

    /** There is no credential, or it is a key or an app and the API wants a token. */
    case NoApiToken = 'hosting.no_api_token';

    /** The provider does not accept the token: it is wrong, expired or revoked. */
    case Unauthorised = 'hosting.unauthorised';

    /**
     * The token is good and may not do this. A provider answers 404 as well
     * as 403 for it, to keep a private repository's existence private.
     */
    case Forbidden = 'hosting.forbidden';

    /** The provider lists repositories one owner at a time, and none was named. */
    case OwnerRequired = 'hosting.owner_required';

    /** A cursor or an owner that DocUp did not hand out. */
    case BadRequest = 'hosting.bad_request';

    /** The provider understood, and will not take what it was sent: most often an address it cannot reach. */
    case Rejected = 'hosting.rejected';

    /** The provider wants fewer requests. */
    case RateLimited = 'hosting.rate_limited';

    /** The answer was not the document the provider's API describes. */
    case UnexpectedAnswer = 'hosting.unexpected_answer';

    /** §8.3.9's client refused or could not complete the request. */
    case Unreachable = 'hosting.unreachable';

    /** Somebody else is setting up the same webhook at this moment. */
    case Busy = 'hosting.busy';

    /**
     * Whether a person has to act at the provider, as opposed to trying again.
     *
     * It decides §8.3.6's two words for the operator: `manual_required` comes
     * with the steps, and `failed` comes with the reason.
     */
    public function needsManualSteps(): bool
    {
        return in_array($this, [self::ProviderUnsupported, self::NoApiToken, self::Unauthorised, self::Forbidden], true);
    }
}
