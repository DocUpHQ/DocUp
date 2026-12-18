<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\Capability;
use App\Models\Organisation;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Notifications\NotificationEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What the outgoing webhook pages share (§8.19.4; RM-320): who may see them,
 * who may change them, which endpoint the address names, and how a new
 * secret is shown once.
 *
 * The same split as the API: `organisation.view` reads, and
 * `organisation.webhook.manage` registers, changes, rotates and replays.
 */
trait ManagesWebhooks
{
    /**
     * The person and the organisation; a 404 unless they may `$needs` here (§8.2.2).
     *
     * @return array{0: User, 1: Organisation}
     */
    private function webhooksHolder(Request $request, Capability $needs = Capability::OrganisationWebhookManage): array
    {
        $user = $request->user();
        $organisation = $request->attributes->get('organisation');

        abort_unless(
            $user instanceof User
                && $organisation instanceof Organisation
                && $user->can($needs->value, $organisation->id),
            404,
        );

        return [$user, $organisation];
    }

    /**
     * The endpoint the address names, in this organisation (the tenant scope
     * keeps the lookup inside it), or a 404.
     */
    private function endpoint(string $reference): WebhookEndpoint
    {
        $endpoint = $reference === '' ? null : (new WebhookEndpoint)->resolveRouteBinding($reference);

        abort_unless($endpoint instanceof WebhookEndpoint, 404);

        return $endpoint;
    }

    /**
     * 🛑 Where a URL may be shown. A Slack or Teams incoming-hook URL is
     * itself the credential that posts to the channel, so somebody who may
     * only read the organisation is shown the host, never the path.
     */
    private function shownUrl(WebhookEndpoint $endpoint, bool $manage): string
    {
        if ($manage) {
            return (string) $endpoint->url;
        }

        $host = parse_url((string) $endpoint->url, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /** An event in the reader's words; the identifier when it has none. */
    private function eventLabel(string $event): string
    {
        $key = 'dashboard.webhooks.events.'.str_replace('.', '_', $event);
        $worded = __($key);

        return is_string($worded) && $worded !== $key ? $worded : $event;
    }

    /**
     * The events an endpoint may subscribe to, in words (§8.19.4).
     *
     * @return list<array{value: string, label: string}>
     */
    private function deliverableEvents(): array
    {
        $events = [];

        foreach (NotificationEvent::cases() as $event) {
            if ($event->deliverableToWebhook()) {
                $events[] = ['value' => $event->value, 'label' => $this->eventLabel($event->value)];
            }
        }

        return $events;
    }

    /**
     * 🛑 §8.19.4: the signing secret, shown on the one page this leads to.
     * Flashed, so a reload or the back button does not show it again; only
     * the encrypted copy the sender signs with is kept.
     */
    private function issued(string $organisationSlug, WebhookEndpoint $endpoint, string $secret, string $status): RedirectResponse
    {
        return redirect('/o/'.$organisationSlug.'/webhooks/'.$endpoint->uuid)
            ->with('webhooks.issued', ['endpoint' => (string) $endpoint->uuid, 'secret' => $secret])
            ->with('status', $status);
    }
}
