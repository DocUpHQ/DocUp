<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Auth\OrganisationContext;
use App\Branding\CascadeLevel;
use App\Branding\ThemeRevisions;
use App\Branding\TokenRefused;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\CatalogueNotification;
use App\Notifications\NotificationEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 🛑 §8.14.13's e-mail slots, applied (RM-56 D1-04).
 *
 * A tenant's slots were once validated on save and then never read:
 * every mail was the catalogue's fixed text, and the slot tests proved the
 * parser rather than the feature. These render the mail a subscriber
 * receives and read it.
 */
final class CatalogueEmailSlotsTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('branding');

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Slot & Co',
            'slug' => 'slots-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'slots-'.bin2hex(random_bytes(3)),
            'name' => 'The Slot Manual',
            'visibility' => 'public',
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The published project slots are in the mail, with DocUp's own values
     * substituted and HTML-escaped: the organisation's `&` arrives as `&amp;`.
     */
    public function test_a_published_projects_slots_are_in_the_mail_it_receives(): void
    {
        $this->publishAt(CascadeLevel::Project, (string) $this->project->id, [
            'greeting' => 'Hello from {organisation}',
            'outro' => 'Read more about **{project}**.',
            'signoff' => 'The {organisation} docs team',
        ]);

        $html = $this->render($this->project);

        $this->assertStringContainsString('Hello from Slot &amp; Co', $html);
        // The mail theme inlines its CSS onto every element, so the tag is matched with its attributes.
        $this->assertMatchesRegularExpression('/<strong\b[^>]*>The Slot Manual<\/strong>/', $html);
        $this->assertStringContainsString('The Slot &amp; Co docs team', $html);

        // The catalogue's own content is still there: the slots frame it.
        $this->assertStringContainsString('Event: '.NotificationEvent::BuildFailed->value, $html);
    }

    /**
     * 🛑 RM-664 (§8.14.13): a greeting with a link the slot syntax does not
     * read is refused, and one stored before is never an image in the mail.
     * The mail template parses Markdown again, so `![x]( https://… )` was a
     * tracking pixel in DocUp's own mail.
     */
    public function test_a_link_the_slot_syntax_does_not_read_never_reaches_the_mail(): void
    {
        $pixel = '![x]( https://evil.example/p.png )';

        try {
            $this->publishAt(CascadeLevel::Project, (string) $this->project->id, ['greeting' => $pixel]);
            $this->fail('🛑 a slot with an unread link was accepted');
        } catch (TokenRefused) {
            // Refused on the way in.
        }

        $this->publishAt(CascadeLevel::Project, (string) $this->project->id, ['greeting' => 'Hello']);
        DB::table('theme_revisions')
            ->where('scope_id', $this->project->id)
            ->update(['email' => json_encode(['greeting' => $pixel])]);

        $html = $this->render($this->project);

        $this->assertStringNotContainsString('<img', $html, '🛑 a tenant put an image in DocUp\'s mail');
    }

    /** Without slots the catalogue's own greeting is the mail's. */
    public function test_a_project_with_no_slots_gets_the_catalogue_text(): void
    {
        $html = $this->render($this->project);

        $this->assertStringContainsString(NotificationEvent::BuildFailed->describe(), $html);
        $this->assertStringNotContainsString('Hello from', $html);
    }

    /**
     * 🛑 A project slot overrides the organisation's for that slot only, and
     * the organisation's other slots still apply — the token cascade's rule.
     */
    public function test_the_project_rung_overrides_the_organisations_slot_by_slot(): void
    {
        $this->publishAt(CascadeLevel::Organisation, (string) $this->organisation->id, [
            'greeting' => 'Organisation greeting',
            'footer_note' => 'Organisation footer',
        ]);
        $this->publishAt(CascadeLevel::Project, (string) $this->project->id, [
            'greeting' => 'Project greeting',
        ]);

        $html = $this->render($this->project);

        $this->assertStringContainsString('Project greeting', $html);
        $this->assertStringNotContainsString('Organisation greeting', $html);
        $this->assertStringContainsString('Organisation footer', $html);
    }

    /**
     * 🛑 A slot that cannot render on this mail falls back to the default
     * rather than failing the send: an installation intro naming `{project}`
     * on a mail that has no project is skipped, and the mail still goes.
     */
    public function test_a_slot_naming_a_value_this_mail_lacks_is_skipped_not_fatal(): void
    {
        $this->publishAt(CascadeLevel::Installation, null, [
            'intro' => 'About {project}.',
            'greeting' => 'Installation greeting',
        ]);

        $html = $this->render(null);

        $this->assertStringContainsString('Installation greeting', $html);
        $this->assertStringNotContainsString('About', $html);
        $this->assertStringContainsString('Event: '.NotificationEvent::BuildFailed->value, $html);
    }

    /**
     * 🛑 An intro linking `{action_url}` carries the mail's own link. Nothing
     * supplied the value, so the intro was dropped from every mail, with no
     * log line (RM-799, B30-8).
     */
    public function test_an_intro_linking_the_action_url_carries_the_mails_link(): void
    {
        $this->publishAt(CascadeLevel::Project, (string) $this->project->id, [
            'intro' => 'Your build finished. [See it]({action_url})',
        ]);

        $url = 'https://docup.test/o/'.$this->organisation->slug.'/builds/1';
        $notification = new CatalogueNotification(
            NotificationEvent::BuildFailed,
            ['project' => $this->project->slug, 'url' => $url],
            $this->project->id,
        );

        $html = (string) $notification->toMail(User::factory()->make())->render();

        // The template inlines styles into the tag, so the address and the label are matched apart.
        $this->assertMatchesRegularExpression('~Your build finished\. <a href="'.preg_quote($url, '~').'"[^>]*>See it</a>~', $html);
    }

    /** And a slot left out is logged, so an operator can find why (RM-799, B30-8). */
    public function test_a_slot_left_out_of_a_mail_is_logged(): void
    {
        $log = Log::spy();

        $this->publishAt(CascadeLevel::Installation, null, ['intro' => 'About {project}.']);

        $this->render(null);

        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context): bool => $context['slot'] === 'intro')
            ->once();
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<string, string> $email */
    private function publishAt(CascadeLevel $level, ?string $scopeId, array $email): void
    {
        $organisationId = $level === CascadeLevel::Installation ? null : (string) $this->organisation->id;
        $revisions = ThemeRevisions::make($organisationId, $level === CascadeLevel::Project ? $scopeId : null);

        $draft = $revisions->draft(
            level: $level,
            scopeId: $scopeId,
            organisationId: $organisationId,
            tokens: [],
            email: $email,
        );

        $revisions->publish($draft);
    }

    private function render(?Project $project): string
    {
        $notification = new CatalogueNotification(
            NotificationEvent::BuildFailed,
            ['project' => $project->slug ?? 'none'],
            $project?->id,
        );

        return (string) $notification->toMail(User::factory()->make())->render();
    }
}
