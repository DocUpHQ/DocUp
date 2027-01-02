<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Egress\EgressOptions;
use App\Egress\HardenedEgressClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AbuseCorpus;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.11: a visitor names a URL and DocUp fetches it. What is fetched is
 * bounded, and nothing in it is believed beyond what it says about itself.
 */
final class ClientIdMetadataDocumentTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_a_client_is_known_by_its_document_and_fetched_at_most_once_a_day(): void
    {
        $this->authorize(['client_id' => self::AGENT])->assertRedirect('/oauth/authorize/sign-in');
        $this->authorize(['client_id' => self::AGENT])->assertRedirect('/oauth/authorize/sign-in');
        $this->assertSame(1, $this->transport->callsFor(self::AGENT), 'the second request used the copy');

        $row = DB::table('oauth_clients')->where('client', self::AGENT)->sole();
        $this->assertSame('Example Agent', $row->name);
        $this->assertLessThanOrEqual(86_400, strtotime((string) $row->expires_at) - time(), '🛑 cached at most 24 hours');

        // Stale: fetched again, and the change is believed.
        DB::table('oauth_clients')->update(['expires_at' => now()->subSecond()]);
        $this->publish(['redirect_uris' => ['https://agent.example.test/elsewhere']]);
        $this->authorize(['client_id' => self::AGENT])->assertStatus(400);
        $this->assertSame(2, $this->transport->callsFor(self::AGENT));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedDocuments(): iterable
    {
        yield 'another client_id' => [['client_id' => 'https://agent.example.test/other.json']];
        yield 'no client_id' => [['client_id' => null]];
        yield 'over 5 KiB' => [['client_uri' => str_repeat('x', 5200)]];
        yield 'no redirects' => [['redirect_uris' => []]];
        yield 'a redirect over http' => [['redirect_uris' => [self::REDIRECT, 'http://agent.example.test/callback']]];
        yield 'a javascript redirect' => [['redirect_uris' => ['javascript:alert(1)', self::REDIRECT]]];
        yield 'a redirect with credentials' => [['redirect_uris' => ['https://user:pw@agent.example.test/callback', self::REDIRECT]]];
        yield 'an authentication method not offered here' => [['token_endpoint_auth_method' => 'private_key_jwt']];
        yield 'a list of methods without the one offered here' => [['token_endpoint_auth_methods_supported' => ['private_key_jwt'], 'token_endpoint_auth_method' => 'none']];
        yield 'an empty list of methods' => [['token_endpoint_auth_methods_supported' => []]];
        yield 'a list of methods that is no list' => [['token_endpoint_auth_methods_supported' => 'none']];
    }

    /** @param  array<string, mixed>  $overrides */
    #[DataProvider('refusedDocuments')]
    public function test_a_document_that_breaks_a_rule_is_no_client(array $overrides): void
    {
        $this->publish($overrides);

        $refused = $this->authorize(['client_id' => self::AGENT])->assertStatus(400);

        $this->assertStringContainsString(AbuseCorpus::expect('oauth-008'), (string) $refused->getContent());
        $this->assertSame(0, DB::table('oauth_clients')->count(), 'nothing of it is kept');
    }

    /**
     * A client that prefers a signed assertion and supports none connects as
     * the public client it says it can be, all the way to its tokens.
     *
     * The fields are ChatGPT's, as it published them on 2026-12-22, when
     * DocUp refused it with `invalid_client` (RM-365, §18.31).
     */
    public function test_a_client_that_can_connect_without_a_credential_may_whatever_it_prefers(): void
    {
        $this->publish([
            'token_endpoint_auth_method' => 'private_key_jwt',
            'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
            'token_endpoint_auth_signing_alg' => 'RS256',
            'jwks_uri' => 'https://agent.example.test/jwks.json',
            'client_ip_ranges_uri' => 'https://agent.example.test/ranges.json',
        ]);

        $tokens = $this->connect($this->member());

        $this->assertNotSame('', $tokens['access_token']);
        $this->assertSame(0, $this->transport->callsFor('https://agent.example.test/jwks.json'), 'no key is fetched for a method that is not offered');
    }

    public function test_a_document_that_is_not_served_plainly_is_refused(): void
    {
        $this->transport->raw(self::AGENT, '', 302, ['location' => ['https://agent.example.test/real.json']]);
        $this->authorize(['client_id' => self::AGENT])->assertStatus(400);
        $this->assertSame(0, $this->transport->callsFor('https://agent.example.test/real.json'), '🛑 a redirect is never followed');

        $this->transport->raw(self::AGENT, 'not json');
        $this->authorize(['client_id' => self::AGENT])->assertStatus(400);

        $this->publish();
        $this->transport->json(self::AGENT, ['client_id' => self::AGENT], 404);
        $this->authorize(['client_id' => self::AGENT])->assertStatus(400);
    }

    /**
     * 🛑 RM-420 (§8.24.11, §8.24.18): the operator learns why a description
     * was refused, from the log; the person sees the same page whatever the
     * reason; and nothing a stranger wrote reaches the log.
     */
    public function test_a_refusal_is_logged_with_its_reason_and_nothing_a_stranger_wrote(): void
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = [];
        Log::listen(static function (MessageLogged $logged) use (&$lines): void {
            if (str_contains($logged->message, 'RM-420')) {
                $lines[] = $logged->context;
            }
        });

        $pages = [];
        $this->publish(['client_id' => 'https://agent.example.test/other.json?planted=<script>']);
        $pages[] = $this->authorize(['client_id' => self::AGENT])->assertStatus(400)->getContent();
        $this->transport->raw(self::AGENT, 'not json');
        $pages[] = $this->authorize(['client_id' => self::AGENT])->assertStatus(400)->getContent();
        $this->transport->json(self::AGENT, ['client_id' => self::AGENT], 404);
        $pages[] = $this->authorize(['client_id' => self::AGENT])->assertStatus(400)->getContent();
        $this->publish(['token_endpoint_auth_method' => 'private_key_jwt']);
        $pages[] = $this->authorize(['client_id' => self::AGENT])->assertStatus(400)->getContent();
        $this->publish(['redirect_uris' => ['javascript:alert(1)']]);
        $pages[] = $this->authorize(['client_id' => self::AGENT])->assertStatus(400)->getContent();
        $this->dns->stable('inside.example.test', ['169.254.169.254']);
        $pages[] = $this->authorize(['client_id' => 'https://inside.example.test/client.json'])->assertStatus(400)->getContent();

        $this->assertSame(
            ['client_id_mismatch', 'not_json', 'not_ok', 'not_public', 'redirects_refused', 'unreachable'],
            array_column($lines, 'reason'),
        );
        $this->assertSame(['agent.example.test', 'agent.example.test', 'agent.example.test', 'agent.example.test', 'agent.example.test', 'inside.example.test'], array_column($lines, 'host'));
        $this->assertSame(404, $lines[2]['status'] ?? null, 'the status DocUp saw is said');
        $this->assertNotSame('', (string) ($lines[5]['egress'] ?? ''), 'the egress refusal is named');

        foreach ($lines as $context) {
            $written = json_encode($context, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('client.json', $written, '🛑 never the URL');
            $this->assertStringNotContainsString('planted', $written, '🛑 never the document');
        }

        $this->assertCount(1, array_unique($pages), '🛑 one page for every reason: no oracle for what DocUp can reach');

        // Anybody can cause a refusal without signing in: one line a minute per reason.
        $this->publish(['client_id' => 'https://agent.example.test/other.json']);
        $this->authorize(['client_id' => self::AGENT])->assertStatus(400);
        $this->assertCount(6, $lines, 'a repeated reason was logged again within the minute');
    }

    /** 🛑 oauth-007: a sign-in link must not make DocUp read its own network. */
    public function test_a_document_at_a_private_address_is_never_fetched(): void
    {
        foreach (['169.254.169.254', '127.0.0.1', '10.0.0.5', '::1'] as $address) {
            $this->dns->stable('inside.example.test', [$address]);
            $url = 'https://inside.example.test/client.json';
            $this->publish(url: $url);

            $refused = $this->authorize(['client_id' => $url])->assertStatus(400);
            $this->assertStringContainsString(AbuseCorpus::expect('oauth-007'), (string) $refused->getContent());
            $this->assertSame(0, $this->transport->callsFor($url), $address);
        }
    }

    public function test_an_operators_internal_destination_is_not_a_place_for_a_client(): void
    {
        config(['docup.egress.internal_destinations' => ['ca.internal.test']]);
        $this->app->forgetInstance(EgressOptions::class);
        $this->app->forgetInstance(HardenedEgressClient::class);
        $this->dns->stable('ca.internal.test', ['10.0.0.9']);
        $url = 'https://ca.internal.test/client.json';
        $this->publish(url: $url);

        $this->authorize(['client_id' => $url])->assertStatus(400);
        $this->assertSame(0, $this->transport->callsFor($url), '🛑 the allowance is for the operator\'s services, not a stranger\'s URL');
    }

    /** @return iterable<string, array{string}> */
    public static function refusedIdentifiers(): iterable
    {
        yield 'http' => ['http://agent.example.test/client.json'];
        yield 'no path' => ['https://agent.example.test/'];
        yield 'a fragment' => ['https://agent.example.test/client.json#a'];
        yield 'credentials' => ['https://user:pw@agent.example.test/client.json'];
        yield 'dot segments' => ['https://agent.example.test/a/../client.json'];
        yield 'encoded dot segments' => ['https://agent.example.test/a/%2e%2e/client.json'];
        yield 'upper-case host' => ['https://AGENT.example.test/client.json'];
        yield 'markup in the host' => ['https://<b>agent</b>.example.test/client.json'];
        yield 'a backslash' => ['https://agent.example.test\\@evil.example/client.json'];
    }

    #[DataProvider('refusedIdentifiers')]
    public function test_an_identifier_with_two_readings_is_not_one(string $url): void
    {
        $this->publish(url: $url);

        $this->authorize(['client_id' => $url])->assertStatus(400);
        $this->assertSame(0, $this->transport->callsFor($url));
    }

    public function test_only_the_port_of_a_loopback_redirect_may_differ(): void
    {
        $this->authorize(['client_id' => self::AGENT, 'redirect_uri' => 'http://127.0.0.1:53121/callback'])->assertRedirect('/oauth/authorize/sign-in');

        foreach (['http://127.0.0.1:53121/other', 'http://127.0.0.1:53121/callback?x=1', 'http://localhost:53121/callback', 'https://agent.example.test:8443/callback', 'http://127.0.0.1:53121@evil.example/callback'] as $redirect) {
            $this->authorize(['client_id' => self::AGENT, 'redirect_uri' => $redirect])->assertStatus(400);
        }
    }

    public function test_a_known_client_that_cannot_be_checked_is_told_to_retry(): void
    {
        $tokens = $this->connect($this->member());
        DB::table('oauth_clients')->update(['expires_at' => now()->subSecond()]);
        $this->transport->raw(self::AGENT, 'down', 500);

        $refused = $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::AGENT, 'resource' => $this->resource()]);

        $refused->assertStatus(503)->assertJson(['error' => 'temporarily_unavailable']);
        $this->assertNull(DB::table('oauth_grants')->value('revoked_at'), 'an outage at the client\'s host ends nothing');
    }

    public function test_a_name_cannot_forge_the_page_around_it(): void
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_client_policy' => 'any']);
        $this->publish(['client_name' => "Claude\u{202E}\n\n  by \u{200B}DocUp".str_repeat('!', 200)]);
        $this->reachConsent($this->member())->assertOk();

        $name = (string) DB::table('oauth_clients')->value('name');
        $this->assertSame(120, mb_strlen($name));
        $this->assertStringStartsWith('Claude by DocUp!', $name);
    }
}
