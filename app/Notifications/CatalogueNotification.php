<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Auth\OrganisationContext;
use App\Branding\Email\EmailSlot;
use App\Branding\Email\EmailSlots;
use App\Branding\Email\EmailVariables;
use App\Branding\Themes;
use App\Branding\ThemeTarget;
use App\Branding\TokenRefused;
use App\Builds\FailureCatalogue;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;

/**
 * The message a §8.18.1 event gets when nothing bespoke exists for it.
 *
 * 🛑 **A floor, not a replacement.** Five events have their own notification
 * class because their prose matters — {@see BuildFailed} quotes
 * {@see FailureCatalogue} so the email and the dashboard say the
 * same sentence (§8.5.15), {@see DomainFailing} carries the TXT record and the
 * deadline. The other twelve had nothing, and an event in a catalogue with no
 * message is a subscription an operator can tick that then delivers silence.
 * So this exists to make "subscribed" mean "told", and
 * {@see Notifications::send()} reaches for it only when the producer passed no
 * message of its own.
 *
 * 🛑 **Identifiers and codes, never prose from the subject's data** (§8.22.5).
 * The body is the event's own sentence plus the identifiers the producer
 * passed. A generic message that interpolated whatever it was handed would be
 * the one place repository content, a commit subject or a path could reach a
 * mailbox nobody audits — and it would do it for every event at once.
 */
final class CatalogueNotification extends Notification
{
    /**
     * Keys worth naming in a body, in the order a reader wants them.
     *
     * A declared list rather than everything in `$data`, because a producer
     * adding a key for a webhook receiver must not thereby change what an
     * email says — and §8.22.5's rule is easier to hold to when the set is
     * written down than when it is "whatever was passed".
     *
     * @var list<string>
     */
    private const array NAMED = [
        'project', 'version', 'domain', 'host', 'identifier',
        'failure_identifier', 'quota', 'limit', 'count', 'actor', 'role', 'expires',
    ];

    /** @param array<string, mixed> $data */
    public function __construct(
        private readonly NotificationEvent $event,
        private readonly array $data = [],
        private readonly ?string $projectId = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** The event's description and facts, in the organisation's e-mail slots. */
    public function toMail(object $notifiable): MailMessage
    {
        [$slots, $variables] = $this->branding();

        $message = (new MailMessage)
            ->subject('['.$this->event->value.'] '.$this->event->describe())
            ->greeting(self::plain($this->slot($slots, EmailSlot::Greeting, $variables)) ?? $this->event->describe());

        $intro = $this->slot($slots, EmailSlot::Intro, $variables);

        if ($intro !== null) {
            $message->line($intro);
        }

        foreach (self::NAMED as $key) {
            $value = $this->data[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $message->line($key.': '.$value);

                continue;
            }

            if (is_int($value)) {
                $message->line($key.': '.$value);
            }
        }

        // §8.22.5: a link is where the thing is, never the thing itself. Every
        // page one of these names asks for a session first.
        $url = $this->data['url'] ?? null;

        if (is_string($url) && $url !== '') {
            $message->action('Open in DocUp', $url);
        }

        $message->line('Event: '.$this->event->value);

        $outro = $this->slot($slots, EmailSlot::Outro, $variables);

        if ($outro !== null) {
            $message->line($outro);
        }

        $signoff = $this->slot($slots, EmailSlot::Signoff, $variables);

        if ($signoff !== null) {
            $message->salutation((string) self::plain($signoff));
        }

        $footer = $this->slot($slots, EmailSlot::FooterNote, $variables);

        if ($footer !== null) {
            $message->line($footer);
        }

        return $message;
    }

    /**
     * 🛑 §8.14.13's slots for this mail's project, and the values its
     * placeholders may name (RM-56 D1-04).
     *
     * A tenant's validated, stored slots are read here; without that, every
     * mail would be this class's fixed text. The values are
     * DocUp's own — the installation's, the organisation's and the project's
     * names — never anything from the event's payload, so §8.22.5's rule for
     * this class holds for the tenant's text too. Read across organisations
     * because a queued send carries no tenant context, and only these three
     * names are read.
     *
     * @return array{0: EmailSlots, 1: array<string, string|null>}
     */
    private function branding(): array
    {
        $project = $this->projectId === null
            ? null
            : app(OrganisationContext::class)->acrossAllOrganisations(
                fn (): ?Project => Project::query()->find($this->projectId),
            );

        $organisation = $project === null
            ? null
            : app(OrganisationContext::class)->acrossAllOrganisations(
                static fn (): ?Organisation => Organisation::query()->find($project->organisation_id),
            );

        $slots = Themes::make($project?->organisation_id, $project?->id)->emailSlots(new ThemeTarget(
            organisationId: $project?->organisation_id,
            projectId: $project?->id,
        ));

        $installation = config('app.name');
        $url = $this->data['url'] ?? null;

        return [$slots, [
            'installation' => is_string($installation) ? $installation : 'DocUp',
            'organisation' => $organisation?->name,
            'project' => $project?->name,
            /*
             * 🛑 The intro slot offers `{action_url}`, and nothing supplied
             * it, so an intro that used it was dropped from every mail
             * (RM-799, B30-8). It is the same address as the action button.
             */
            'action_url' => is_string($url) && $url !== '' ? $url : null,
        ]];
    }

    /**
     * A slot's text without its markup, for the greeting and the sign-off.
     *
     * The mail template prints those two as escaped text rather than HTML, so
     * they are handed over as plain strings and escaped there once; the
     * Markdown a tenant may use in them is emphasis at most, and losing it is
     * better than printing its tags.
     */
    private static function plain(?HtmlString $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $text = trim(html_entity_decode(strip_tags($html->toHtml()), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        /*
         * 🛑 Printed with its brackets escaped by the secured Markdown
         * encoding AppServiceProvider turns on (RM-664), so text the slot's
         * own parser left alone cannot become a link or an image when the
         * template parses Markdown again.
         */
        return $text === '' ? null : $text;
    }

    /**
     * One slot's HTML, or null to keep this class's own text.
     *
     * 🛑 A slot that cannot render — it names `{project}` on a mail with no
     * project, say — falls back to the default rather than failing the send:
     * the draft was validated when it was saved (§8.14.6), and a notification
     * that never arrives because of its greeting is §8.18.5's silent failure.
     *
     * @param  array<string, string|null>  $variables
     */
    private function slot(EmailSlots $slots, EmailSlot $slot, array $variables): ?HtmlString
    {
        if (! $slots->has($slot)) {
            return null;
        }

        $allowed = array_intersect_key($variables, array_flip(EmailVariables::availableTo($slot)));

        try {
            $html = $slots->render($slot, EmailVariables::escape($allowed));
        } catch (TokenRefused $refused) {
            /*
             * The mail still goes without the slot, but not silently: an
             * operator whose intro vanished from every mail had no line to
             * find (RM-799, B30-8).
             */
            Log::warning('An email slot was left out of a notification.', [
                'slot' => $slot->value,
                'event' => $this->event->value,
                'reason' => $refused->rejection->value,
            ]);

            return null;
        }

        return $html === null ? null : new HtmlString($html);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event->value,
            'project' => $this->projectId === null ? null : bin2hex($this->projectId),
        ];
    }
}
