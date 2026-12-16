<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\NotificationSubscription;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.18.4's preference centre over §8.19.1's API.
 *
 * §8.19.1's floor names "notification subscriptions" explicitly, so this is
 * the endpoint that clears it. The contract *shape* is {@see OpenApiTest}'s
 * business; what is here is the behaviour around it — the tenant boundary, the
 * idempotence a toggle depends on, and the one thing that must not be
 * reachable: somebody else's preferences.
 */
final class NotificationSubscriptionApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = $this->user('prefs');
        $this->colleague = $this->user('colleague');

        foreach ([$this->operator, $this->colleague] as $user) {
            DB::table('role_assignments')->insert([
                'id' => Uuid::v7(),
                'organisation_id' => null,
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'scope_type' => 'installation',
                'scope_id' => null,
                'role' => Role::InstallationOwner->value,
                'source' => 'manual',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_the_collection_publishes_the_catalogue_beside_the_rows(): void
    {
        [, $token] = $this->tenant();

        $body = $this->withToken($token)
            ->getJson('/api/v3/notification-subscriptions')
            ->assertOk()
            ->json();

        $this->assertIsArray($body);
        $this->assertSame([], $body['data']);
        $this->assertContains('mail', $body['channels']);
        $this->assertContains('weekly', $body['cadences']);

        $events = array_column($body['events'], 'event');

        $this->assertContains('build.failed', $events);
        $this->assertSame(
            'project_owners',
            $body['events'][array_search('build.failed', $events, true)]['default_audience'],
        );
    }

    /**
     * 🛑 An event about one person is neither offered nor accepted: they are
     * always told, and nobody else may ask to be (RM-192).
     */
    public function test_an_event_about_one_person_is_not_a_preference(): void
    {
        [, $token] = $this->tenant();

        $events = $this->withToken($token)->getJson('/api/v3/notification-subscriptions')->assertOk()->json('events');
        $this->assertIsArray($events);

        foreach (['user.password_reset', 'user.mfa_enrolled', 'audit.export_ready', 'erasure.completed'] as $event) {
            $this->assertNotContains($event, array_column($events, 'event'));

            $this->withToken($token)
                ->postJson('/api/v3/notification-subscriptions', ['event' => $event, 'channel' => 'mail'])
                ->assertStatus(422);
        }

        $this->assertContains('member.invited', array_column($events, 'event'));
        $this->assertSame(0, NotificationSubscription::query()->count());
    }

    /**
     * 🛑 The idempotence a toggle depends on.
     *
     * A double-clicked switch must be one row. Two rows is two emails, and the
     * second is the one nobody can find to delete because the preference
     * centre only ever shows the first.
     */
    public function test_posting_the_same_preference_twice_leaves_one_row(): void
    {
        [, $token] = $this->tenant();

        $payload = ['event' => 'build.failed', 'channel' => 'mail', 'digest' => 'weekly'];

        $first = $this->withToken($token)
            ->postJson('/api/v3/notification-subscriptions', $payload)
            ->assertCreated()
            ->json('data.id');

        $second = $this->withToken($token)
            ->postJson('/api/v3/notification-subscriptions', $payload)
            ->assertCreated()
            ->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, NotificationSubscription::query()->count());
    }

    /** The wildcard is an explicit null, not an absent field. */
    public function test_a_wildcard_subscription_is_spelled_rather_than_omitted(): void
    {
        [, $token] = $this->tenant();

        $this->withToken($token)
            ->postJson('/api/v3/notification-subscriptions', ['channel' => 'mail'])
            ->assertStatus(422);

        $this->withToken($token)
            ->postJson('/api/v3/notification-subscriptions', ['event' => null, 'channel' => 'mail'])
            ->assertCreated()
            ->assertJsonPath('data.event', null)
            ->assertJsonPath('data.digest', 'immediate');
    }

    public function test_a_token_without_organisation_view_is_refused(): void
    {
        [, $token] = $this->tenant([Capability::ProjectView]);

        $this->withToken($token)
            ->getJson('/api/v3/notification-subscriptions')
            ->assertStatus(403)
            ->assertJsonPath('error', 'forbidden');
    }

    /**
     * 🛑 Another organisation's project cannot be named, and the refusal is
     * the model binding's 404 rather than a message that confirms it exists.
     */
    public function test_another_tenants_project_cannot_be_subscribed_to(): void
    {
        [, $token] = $this->tenant();
        [$otherProject] = $this->tenant();

        $this->withToken($token)
            ->postJson('/api/v3/notification-subscriptions', [
                'event' => 'build.failed',
                'channel' => 'mail',
                'project_id' => $otherProject,
            ])
            ->assertNotFound();

        $this->assertSame(0, NotificationSubscription::query()->count());
    }

    /**
     * 🛑 A colleague's preference is a 404, not a 403.
     *
     * §8.2.2's rule: distinguishing "exists but not yours" from "does not
     * exist" tells an organisation's members which of their colleagues have
     * preferences, one identifier at a time.
     */
    public function test_another_persons_preference_cannot_be_deleted(): void
    {
        [, $token, $organisation] = $this->tenant();

        $this->context->spanAllOrganisations();

        $theirs = NotificationSubscription::query()->create([
            'organisation_id' => $organisation,
            'user_id' => $this->colleague->id,
            'project_id' => null,
            'event' => 'build.failed',
            'channel' => 'mail',
            'digest' => 'immediate',
        ]);

        $id = (string) $theirs->uuid;

        $this->context->forget();

        $this->withToken($token)
            ->deleteJson('/api/v3/notification-subscriptions/'.$id)
            ->assertNotFound();

        $this->context->spanAllOrganisations();
        $this->assertSame(1, NotificationSubscription::query()->whereKey($theirs->id)->count());
        $this->context->forget();
    }

    public function test_a_preference_can_be_deleted_by_its_holder(): void
    {
        [, $token] = $this->tenant();

        $id = $this->withToken($token)
            ->postJson('/api/v3/notification-subscriptions', [
                'event' => 'build.failed',
                'channel' => 'mail',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->deleteJson('/api/v3/notification-subscriptions/'.$id)
            ->assertNoContent();

        $this->assertSame(0, NotificationSubscription::query()->count());
    }

    /**
     * 🛑 The body never names the holder.
     *
     * §8.18.4 makes a recipient list personal data; publishing the user id
     * beside each row would turn a preference list into a membership list for
     * anything that could read one.
     */
    public function test_the_body_carries_no_identity(): void
    {
        [, $token] = $this->tenant();

        $body = $this->withToken($token)
            ->postJson('/api/v3/notification-subscriptions', [
                'event' => 'build.failed',
                'channel' => 'mail',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('user_id', $body);
        $this->assertArrayNotHasKey('address', $body);
        $this->assertArrayNotHasKey('email', $body);
        $this->assertStringNotContainsString(
            $this->operator->email,
            (string) json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function user(string $label): User
    {
        return User::query()->create([
            'name' => $label,
            'email' => $label.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
    }

    /**
     * @param  list<Capability>|null  $capabilities
     * @return array{0: string, 1: string, 2: string}
     */
    private function tenant(?array $capabilities = null): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'prefs-'.bin2hex(random_bytes(4)),
            'name' => 'Preference Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->for($organisation->id);

        $project = Project::query()->create([
            'organisation_id' => $organisation->id,
            'slug' => 'manual',
            'name' => 'The Manual',
        ]);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'prefs-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [Capability::OrganisationView],
        );

        $this->context->forget();

        return [Uuid::toText($project->id), (string) $plaintext, $organisation->id];
    }
}
