<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Egress\EgressOptions;
use App\Egress\EgressRefused;
use App\Egress\HardenedEgressClient;
use App\Exceptions\OAuthError;
use App\Support\Alphabet;
use App\Support\Uuid;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 🛑 §8.24.11's Client ID Metadata Documents: an unauthenticated visitor
 * names a URL and DocUp fetches it, so everything about the fetch is bounded.
 *
 * It goes through the one {@see HardenedEgressClient} (§4.3/7), which pins a
 * public address, refuses a redirect and stops after five seconds. Two rules
 * are this class's own: at most 5 KiB, and never a host the operator has
 * allowed to be private, because that allowance is for their own services
 * and not for whatever a stranger types into a sign-in link.
 *
 * Nothing in the document is trusted beyond what it says about itself: its
 * `client_id` must be the URL it was fetched from, and its name is shown
 * beside that URL's host, never instead of it. No logo is fetched.
 */
final readonly class MetadataDocuments
{
    /** §8.24.11: "at most 5 KiB". */
    public const int MAX_BYTES = 5120;

    /** §8.24.11: "cached at most 24 hours". */
    public const int CACHE_SECONDS = 86400;

    private const int MAX_REDIRECTS = 20;

    /**
     * @param  HardenedEgressClient  $egress  the one outbound client
     * @param  EgressOptions  $options  read only to refuse an operator's internal destinations
     */
    public function __construct(
        private HardenedEgressClient $egress,
        private EgressOptions $options,
    ) {}

    /**
     * The client a metadata URL describes, from a copy at most a day old or
     * from the document itself.
     *
     * @return OAuthClient|null null when the document is refused or missing
     *
     * @throws OAuthError `temporarily_unavailable` when a client already known
     *                    here cannot be fetched again, so that it retries
     *                    instead of discarding its grant
     */
    public function find(string $clientId): ?OAuthClient
    {
        $url = ClientIdentifier::metadataUrl($clientId);

        if ($url === null) {
            return null;
        }

        $known = DB::table('oauth_clients')->where('client_hash', hash('sha256', $url, true))->where('kind', 'metadata')->first();

        if ($known !== null && strtotime((string) $known->expires_at) > time()) {
            return self::client($known);
        }

        $body = $this->fetch($url);

        if ($body === null) {
            if ($known !== null) {
                throw OAuthError::temporarilyUnavailable();
            }

            return null;
        }

        $client = self::read($url, $body);

        if ($client === null) {
            return null;
        }

        DB::table('oauth_clients')->upsert([[
            'id' => Uuid::toBytes(Uuid::v7()),
            'kind' => 'metadata',
            'client' => $client->id,
            'name' => $client->name,
            'redirect_uris' => json_encode($client->redirectUris, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'fetched_at' => now(),
            'expires_at' => now()->addSeconds(self::CACHE_SECONDS),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['client_hash'], ['name', 'redirect_uris', 'fetched_at', 'expires_at', 'updated_at']);

        return $client;
    }

    /**
     * Forget documents past their 24 hours that nothing is connected through
     * (§20.3).
     *
     * One with a live grant stays, though its 24 hours are up and it is never
     * used without being fetched again: it is where the grant's application
     * gets the name a person sees when they decide whether to disconnect it.
     *
     * @return int how many went
     */
    public function sweep(): int
    {
        return DB::table('oauth_clients')
            ->where('kind', 'metadata')
            ->where('expires_at', '<', now())
            ->whereNotExists(static fn (Builder $grants): Builder => $grants->from('oauth_grants')
                ->whereColumn('oauth_grants.client_hash', 'oauth_clients.client_hash')
                ->whereNull('oauth_grants.revoked_at')
                ->where('oauth_grants.expires_at', '>', now()))
            ->delete();
    }

    /**
     * Whether a client's document can be fetched now, for `docup:doctor`
     * (§8.24.18). Nothing is stored.
     */
    public function reachable(string $clientId): bool
    {
        $url = ClientIdentifier::metadataUrl($clientId);

        return $url !== null && $this->fetch($url) !== null;
    }

    /** The document's bytes, or null for anything but a 200 of at most 5 KiB. */
    private function fetch(string $url): ?string
    {
        if ($this->options->permitsPrivateAddress((string) parse_url($url, PHP_URL_HOST))) {
            return self::refused('internal_destination', $url);
        }

        try {
            $response = $this->egress->get($url, ['Accept' => 'application/json']);
        } catch (EgressRefused $refused) {
            return self::refused('unreachable', $url, ['egress' => $refused->identifier()]);
        }

        if ($response->status !== 200) {
            return self::refused('not_ok', $url, ['status' => $response->status]);
        }

        return strlen($response->body) <= self::MAX_BYTES ? $response->body : self::refused('too_large', $url);
    }

    /**
     * 🛑 Say why a client's description was refused, in the log only (RM-420,
     * §8.24.11, §8.24.18).
     *
     * The person sees the same `invalid_client` page whatever the reason, so
     * the page is no oracle for what this server can reach. The operator needs
     * the reason: a server that cannot reach the internet and a description
     * DocUp does not accept look identical from outside.
     *
     * Only what DocUp wrote is logged: a fixed reason code, the host rebuilt
     * from a hostname's alphabet ({@see ClientIdentifier::host()}), and facts
     * DocUp measured (a status, an egress refusal's identifier). Never the URL
     * or anything in the document: a stranger wrote both. And at most one line
     * per reason a minute, because anybody can cause one without signing in.
     *
     * @param  array<string, int|string>  $facts
     */
    private static function refused(string $reason, string $url, array $facts = []): null
    {
        if (Cache::add('docup:oauth:client-refused:'.$reason, true, 60)) {
            Log::warning('An AI application\'s description was refused (RM-420).', [
                'reason' => $reason,
                'host' => ClientIdentifier::host($url) ?? '?',
                ...$facts,
            ]);
        }

        return null;
    }

    /**
     * 🛑 The document, checked before any of it is stored.
     */
    private static function read(string $url, string $body): ?OAuthClient
    {
        $document = json_decode($body, true, 8);

        if (! is_array($document)) {
            return self::refused('not_json', $url);
        }

        // 🛑 The document must claim the URL it was fetched from: a copy on another host is not this client.
        if (($document['client_id'] ?? null) !== $url) {
            return self::refused('client_id_mismatch', $url);
        }

        if (! self::isPublic($document)) {
            return self::refused('not_public', $url);
        }

        $redirects = self::redirects($document['redirect_uris'] ?? null);

        return $redirects === null ? self::refused('redirects_refused', $url) : new OAuthClient($url, self::name($document['client_name'] ?? null, (string) ClientIdentifier::host($url)), $redirects);
    }

    /**
     * Whether the document lets its client connect with no credential, which
     * is the only way DocUp offers one it learns of like this (§8.24.11).
     *
     * 🛑 `token_endpoint_auth_methods_supported` decides when it is there. It
     * lists every method the client can use, and the older singular field is
     * then only its preference (MCP SEP-3149). ChatGPT publishes both, and
     * prefers a signed assertion while also supporting `none`: read by its
     * preference alone, it was refused (RM-365). The client picks from what
     * DocUp's own metadata offers, so it sends no assertion here.
     *
     * A list without `none` is refused whatever the preference says, and so
     * is one that is no list: a document that asks for a credential DocUp
     * does not support is not half-accepted.
     *
     * @param  array<array-key, mixed>  $document
     */
    private static function isPublic(array $document): bool
    {
        $methods = $document['token_endpoint_auth_methods_supported'] ?? [$document['token_endpoint_auth_method'] ?? 'none'];

        return is_array($methods) && in_array('none', $methods, true);
    }

    /**
     * Redirects a client may register: `https`, or `http` on the loopback
     * interface (RFC 8252 §7.3). No fragment, no credentials.
     *
     * @return list<string>|null null when there are none, too many, or any is refused
     */
    public static function redirects(mixed $given): ?array
    {
        if (! is_array($given) || $given === [] || count($given) > self::MAX_REDIRECTS) {
            return null;
        }

        $accepted = [];

        foreach ($given as $uri) {
            $parts = is_string($uri) && strlen($uri) <= ClientIdentifier::MAX_LENGTH && preg_match('/[\x00-\x20\x7f-\xff\\\\#]/', $uri) !== 1
                ? parse_url($uri)
                : false;

            if (! is_string($uri) || ! is_array($parts) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }

            $loopback = in_array($parts['host'], OAuthClient::LOOPBACK_HOSTS, true);

            if (($parts['scheme'] ?? '') !== 'https' && ! (($parts['scheme'] ?? '') === 'http' && $loopback)) {
                return null;
            }

            /*
             * 🛑 The stored redirect is rebuilt from RFC 3986's characters,
             * never copied (RM-842). Every later redirect the authorization
             * server sends is built from this value, after an exact match
             * against it, so what leaves here is what DocUp wrote. A character
             * no URI may hold refuses the whole registration.
             */
            $rebuilt = Alphabet::only($uri, Alphabet::URI);

            if ($rebuilt === null) {
                return null;
            }

            $accepted[] = $rebuilt;
        }

        return array_values(array_unique($accepted));
    }

    /**
     * A name to show, with everything that could forge the page around it
     * removed: control and format characters, which include the bidirectional
     * overrides, and runs of whitespace.
     */
    public static function name(mixed $given, string $fallback): string
    {
        $name = is_string($given) ? (string) preg_replace(['/[\p{C}]+/u', '/\s+/u'], ['', ' '], $given) : '';
        $name = mb_substr(trim($name), 0, 120);

        return $name === '' ? mb_substr($fallback, 0, 120) : $name;
    }

    /** A stored client row, of either kind. */
    public static function client(\stdClass $row): OAuthClient
    {
        $redirects = json_decode((string) $row->redirect_uris, true);

        return new OAuthClient(
            id: (string) $row->client,
            name: (string) $row->name,
            redirectUris: is_array($redirects) ? array_values(array_filter($redirects, is_string(...))) : [],
            secretHash: is_string($row->secret_hash) ? $row->secret_hash : null,
        );
    }
}
