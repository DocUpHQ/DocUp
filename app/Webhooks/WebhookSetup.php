<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks;

use App\Credentials\SecretString;
use App\Source\Hosting\HostingRejection;

/**
 * What happened when DocUp set up a webhook, and what somebody needs to add it
 * by hand when it could not (§8.3.6: "surface the exact manual steps").
 */
final readonly class WebhookSetup
{
    /** The only body {@see WebhookIngestor} reads, and a choice at some providers. */
    public const string CONTENT_TYPE = 'application/json';

    /**
     * @param  string  $state  `provisioned`, `manual_required` or `failed`
     * @param  string  $address  where the provider sends its deliveries
     * @param  list<string>  $events  the events DocUp reads, by the provider's names
     * @param  HostingRejection|null  $refusal  why it was not installed
     * @param  SecretString|null  $secret  the signing secret, the one time it is shown
     */
    public function __construct(
        public string $state,
        public string $address,
        public array $events,
        public ?HostingRejection $refusal,
        public ?SecretString $secret,
    ) {}
}
