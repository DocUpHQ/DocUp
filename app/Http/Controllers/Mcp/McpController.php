<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Api\RateLimits;
use App\Enums\LimiterName;
use App\Enums\McpPrincipalKind;
use App\Exceptions\McpError;
use App\Exceptions\McpUnauthorised;
use App\Limits\LimiterRegistry;
use App\Mcp\AgentAccess;
use App\Mcp\AgentUsage;
use App\Mcp\McpAuthenticator;
use App\Mcp\McpCall;
use App\Mcp\McpMetrics;
use App\Mcp\McpPrincipal;
use App\Mcp\McpServer;
use App\Mcp\McpSettings;
use App\Mcp\Protocol;
use App\Mcp\ToolDefinitions;
use App\Models\Organisation;
use App\OAuth\OAuthIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.24.2's endpoint: `https://<dashboard host>/mcp/<organisation>`.
 *
 * The transport's rules are checked here, in this order, and each order has a
 * reason:
 *
 *  1. **`Origin`**, before anything about the organisation is looked up. A
 *     browser page on another origin must not learn even whether the
 *     organisation exists (DNS-rebinding and drive-by requests, §8.24.2).
 *  2. **The method.** `POST` and the CORS preflight; anything else is 405,
 *     whatever organisation it names.
 *  3. **The query string.** A credential there would be logged by every proxy
 *     on the way, so a request with any query string is refused.
 *  4. **The organisation.** Unknown, switched off at the installation, or set
 *     to `off`: one answer, byte for byte (§8.24.2).
 *  5. **The body's size**, 64 KiB, before it is parsed.
 *  6. **The credential**, from `Authorization: Bearer` only (§8.24.8).
 *  7. **The limits** per principal and per client (§8.24.15), which have no
 *     key until the credential is known.
 *  8. **The message**: one JSON object, never a batch.
 *  9. **The revision** and the transport headers (§8.24.3).
 *
 * Stateless: nothing is kept between requests and no `Mcp-Session-Id` is ever
 * sent, so any application instance answers any request.
 */
final class McpController
{
    /** Where the tool a request called waits for the histogram, on the request. */
    private const string TOOL = 'docup.mcp.tool';

    /**
     * @param  AgentAccess  $access  §8.24.1's levels
     * @param  McpAuthenticator  $authenticator  the principal, from the bearer token
     * @param  McpServer  $server  the method dispatcher
     * @param  McpMetrics  $metrics  §8.24.18's counters
     * @param  OAuthIssuer  $issuer  where the 401 sends a client to authenticate
     * @param  LimiterRegistry  $limits  §8.24.15's limits per principal and per client
     * @param  AgentUsage  $usage  §8.24.14's rollups
     */
    public function __construct(
        private readonly AgentAccess $access,
        private readonly McpAuthenticator $authenticator,
        private readonly McpServer $server,
        private readonly McpMetrics $metrics,
        private readonly OAuthIssuer $issuer,
        private readonly LimiterRegistry $limits,
        private readonly AgentUsage $usage,
    ) {}

    /** Answer one HTTP request to an organisation's MCP endpoint. */
    public function __invoke(Request $request, string $organisation): Response
    {
        $began = hrtime(true);
        $origin = $request->headers->get('Origin');

        /*
         * The allowlist's own entry, never the request's header: the value
         * written into `Access-Control-Allow-Origin` is then one the operator
         * configured, whatever the client sent.
         */
        $listed = self::origins();
        $match = $origin === null ? false : array_search($origin, $listed, true);
        $allowedOrigin = $match === false ? null : $listed[$match];

        $response = $this->answer($request, $organisation, $origin, $allowedOrigin);

        if ($allowedOrigin !== null) {
            $response->headers->set('Access-Control-Allow-Origin', $allowedOrigin);
            $response->headers->set('Access-Control-Expose-Headers', 'WWW-Authenticate');
            $response->setVary(array_values(array_unique([...$response->getVary(), 'Origin'])));
        }

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        $tool = $request->attributes->get(self::TOOL);
        $this->metrics->duration((hrtime(true) - $began) / 1_000_000_000, is_string($tool) ? $tool : null);

        return $response;
    }

    /** The response, before the headers every MCP response carries. */
    private function answer(Request $request, string $slug, ?string $origin, ?string $allowedOrigin): Response
    {
        if ($origin !== null && $allowedOrigin === null) {
            return $this->refuse('mcp.origin_refused', 403, 'transport');
        }

        if ($request->isMethod('OPTIONS')) {
            return $this->preflight($allowedOrigin);
        }

        if (! $request->isMethod('POST')) {
            return $this->refuse('mcp.method_not_allowed', 405, 'transport', ['Allow' => 'POST']);
        }

        if ((string) $request->getQueryString() !== '') {
            return $this->refuse('mcp.query_credential_refused', 400, 'transport');
        }

        $organisation = $this->access->endpointOrganisation($slug);

        if (! $organisation instanceof Organisation) {
            return $this->refuse('mcp.not_found', 404, 'not_found');
        }

        $body = $request->getContent();

        if (strlen($body) > Protocol::MAX_BODY_BYTES) {
            return $this->refuse('mcp.body_too_large', 413, 'transport');
        }

        try {
            $principal = $this->authenticator->authenticate($request, $organisation);
        } catch (McpUnauthorised $refused) {
            return $this->unauthorised($request, $organisation, $refused);
        }

        $wait = $this->throttled($principal);

        if ($wait !== null) {
            return $this->refuse(RateLimits::REFUSAL, 429, 'rate_limited', ['Retry-After' => (string) $wait]);
        }

        return $this->dispatch($request, $body, $organisation, $principal);
    }

    /** Parse one JSON-RPC message, settle its revision, and answer it. */
    private function dispatch(Request $request, string $body, Organisation $organisation, McpPrincipal $principal): Response
    {
        $message = json_decode($body, true, 64);

        if (! is_array($message)) {
            return $this->rpcError(null, new McpError(Protocol::PARSE_ERROR, 'Parse error.', 400), true, $principal, 'parse');
        }

        // §8.24.3: "batches are refused". A JSON array is a batch, or nothing.
        if ($message === [] || array_is_list($message)) {
            return $this->rpcError(null, McpError::invalidRequest('Batches are not accepted.'), true, $principal, 'batch');
        }

        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $params = $message['params'] ?? [];

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($method) || ! is_array($params)
            || ($params !== [] && array_is_list($params))
            || ($id !== null && ! is_string($id) && ! is_int($id))) {
            return $this->rpcError(is_string($id) || is_int($id) ? $id : null, McpError::invalidRequest('Not a JSON-RPC 2.0 request.'), true, $principal, 'invalid');
        }

        /** @var array<string, mixed> $params */
        $label = in_array($method, McpMetrics::METHODS, true) ? $method : 'other';
        $tool = self::toolOf($method, $params);
        $request->attributes->set(self::TOOL, $tool);

        try {
            $revision = $this->revision($request, $method, $params);

            if ($revision === Protocol::LATEST) {
                $this->checkHeaders($request, $method, $params);
            }
        } catch (McpError $error) {
            return $this->rpcError($id, $error, true, $principal, $label);
        }

        // A notification has no id and gets no JSON-RPC answer (§8.24.3).
        if (! array_key_exists('id', $message)) {
            $this->record($principal, $label, 'notification');

            return new Response('', 202);
        }

        $call = new McpCall($organisation, $principal, $revision);

        try {
            $result = $this->server->handle($method, $params, $call);
        } catch (McpError $error) {
            $response = $this->rpcError($id, $error, $call->isLatest(), $principal, $label, $tool);
            $this->count($request, $call, $method, $tool, true, $response);

            return $response;
        }

        $this->record($principal, $label, 'ok', $tool);
        $response = new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, [], JSON_UNESCAPED_SLASHES);
        $this->count($request, $call, $method, $tool, false, $response);

        return $response;
    }

    /**
     * §8.24.15's `mcp` limits: the person first, then their application in
     * this organisation. An anonymous agent has neither, and was limited by
     * its address before it got here.
     *
     * 🛑 A request refused here is counted in `/metrics` and not in the usage
     * rollup. Writing a row for each would let a flood cost more after it was
     * refused than before.
     *
     * @return int|null seconds to wait, or null to go on
     */
    private function throttled(McpPrincipal $principal): ?int
    {
        if ($principal->kind === McpPrincipalKind::Anonymous) {
            return null;
        }

        return $this->limits->hit(LimiterName::McpPrincipal, $principal->key(), $principal->organisationId)
            ?? ($principal->client === null ? null : $this->limits->hit(LimiterName::McpClient, hash('sha256', $principal->client), $principal->organisationId));
    }

    /** §8.24.14's rollup, for the two methods that read documentation. */
    private function count(Request $request, McpCall $call, string $method, ?string $tool, bool $refused, Response $response): void
    {
        if ($method === 'tools/call' || $method === 'resources/read') {
            $this->usage->record($request, $call, $method === 'tools/call' ? ($tool ?? 'unknown') : $method, $refused, strlen((string) $response->getContent()));
        }
    }

    /**
     * 🛑 §8.24.3's revision rule. A 2026-07-28 request names its revision in
     * `_meta` and repeats it in `MCP-Protocol-Version`; the two must agree,
     * or the server cannot know which the client meant. A 2025-11-25 client
     * opens with `initialize` and then names its revision in the header
     * alone. Anything else is `UnsupportedProtocolVersion`.
     *
     * @param  array<string, mixed>  $params
     */
    private function revision(Request $request, string $method, array $params): string
    {
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $claimed = $meta[Protocol::META_PROTOCOL_VERSION] ?? null;
        $header = $request->headers->get(Protocol::HEADER_VERSION);

        if (is_string($claimed)) {
            if ($header === null) {
                throw McpError::headerMismatch('Missing required '.Protocol::HEADER_VERSION.' header.');
            }

            if ($header !== $claimed) {
                throw McpError::headerMismatch(Protocol::HEADER_VERSION.' header does not match _meta.');
            }

            if ($claimed !== Protocol::LATEST) {
                throw McpError::unsupportedVersion($claimed);
            }

            return Protocol::LATEST;
        }

        if ($method === 'initialize') {
            $offered = $params['protocolVersion'] ?? null;

            if ($offered !== Protocol::COMPATIBLE) {
                throw McpError::unsupportedVersion(is_string($offered) ? $offered : '');
            }

            return Protocol::COMPATIBLE;
        }

        if ($header === Protocol::COMPATIBLE) {
            return Protocol::COMPATIBLE;
        }

        throw McpError::unsupportedVersion($header ?? '');
    }

    /**
     * 🛑 §8.24.3: "MUST refuse with `HeaderMismatch` a request whose
     * `Mcp-Method` or `Mcp-Name` header disagrees with its body." A proxy
     * routes and logs by these headers, so a request whose headers say one
     * thing and whose body does another is one that went somewhere it was not
     * checked.
     *
     * @param  array<string, mixed>  $params
     */
    private function checkHeaders(Request $request, string $method, array $params): void
    {
        $declared = $request->headers->get(Protocol::HEADER_METHOD);

        if ($declared === null) {
            throw McpError::headerMismatch('Missing required '.Protocol::HEADER_METHOD.' header.');
        }

        if ($declared !== $method) {
            throw McpError::headerMismatch(Protocol::HEADER_METHOD.' header does not match the body method.');
        }

        $expected = Protocol::nameFor($method, $params);

        if ($expected === null) {
            return;
        }

        $name = $request->headers->get(Protocol::HEADER_NAME);

        if ($name === null) {
            throw McpError::headerMismatch('Missing required '.Protocol::HEADER_NAME.' header.');
        }

        if (Protocol::decodeHeader($name) !== $expected) {
            throw McpError::headerMismatch(Protocol::HEADER_NAME.' header does not match the body.');
        }
    }

    /** The CORS preflight: answered for an allowlisted origin, 403 for any other. */
    private function preflight(?string $allowedOrigin): Response
    {
        if ($allowedOrigin === null) {
            return $this->refuse('mcp.origin_refused', 403, 'transport');
        }

        return new Response('', 204, [
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, '.Protocol::HEADER_VERSION.', '.Protocol::HEADER_METHOD.', '.Protocol::HEADER_NAME,
            'Access-Control-Max-Age' => '600',
        ]);
    }

    /**
     * §8.24.10's 401, naming the protected-resource metadata in
     * `WWW-Authenticate` with the one scope there is.
     */
    private function unauthorised(Request $request, Organisation $organisation, McpUnauthorised $refused): Response
    {
        // The issuer, not the request's Host: a client follows this pointer to find where to authenticate.
        $metadata = $this->issuer->issuer($request).'/.well-known/oauth-protected-resource/mcp/'.rawurlencode((string) $organisation->slug);
        $challenge = 'Bearer resource_metadata="'.$metadata.'", scope="docs:read"';

        if ($refused->error !== null) {
            $challenge .= ', error="'.$refused->error.'"';
        }

        Log::info('docup.mcp.request', ['organisation' => bin2hex($organisation->id), 'principal' => 'none', 'outcome' => 'unauthorised']);
        $this->metrics->refused('unauthorised');

        return new JsonResponse(['error' => $refused->error ?? 'mcp.bearer_required'], 401, ['WWW-Authenticate' => $challenge]);
    }

    /**
     * A JSON-RPC error. 🛑 Revision 2026-07-28 sends it under the error's own
     * HTTP status; a 2025-11-25 client reads errors from a 200, as its SDKs
     * expect, except for a message that could not be read at all.
     */
    private function rpcError(string|int|null $id, McpError $error, bool $latest, McpPrincipal $principal, string $method, ?string $tool = null): Response
    {
        $body = ['code' => $error->rpcCode, 'message' => $error->getMessage()];

        if ($error->data !== null) {
            $body['data'] = $error->data;
        }

        $status = $latest || in_array($error->rpcCode, [Protocol::PARSE_ERROR, Protocol::INVALID_REQUEST], true) ? $error->httpStatus : 200;
        $this->record($principal, $method, 'error', $tool, $error->rpcCode);

        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => $body], $status, [], JSON_UNESCAPED_SLASHES);
    }

    /**
     * A transport refusal, before any JSON-RPC is read: a stable identifier
     * and nothing else.
     *
     * @param  array<string, string>  $headers
     */
    private function refuse(string $identifier, int $status, string $outcome, array $headers = []): Response
    {
        $this->metrics->refused($outcome);

        return new JsonResponse(['error' => $identifier], $status, $headers);
    }

    /**
     * §8.24.18's counter and a structured log line. 🛑 No content: never a
     * query, a page, an argument or a token, only what happened.
     */
    private function record(McpPrincipal $principal, string $method, string $outcome, ?string $tool = null, ?int $code = null): void
    {
        $this->metrics->request($method, $tool, $outcome);

        Log::info('docup.mcp.request', array_filter([
            'organisation' => bin2hex($principal->organisationId),
            'principal' => $principal->kind->value,
            'method' => $method,
            'tool' => $tool,
            'outcome' => $outcome,
            'code' => $code,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * A tool's name, for counting and logging, only when it is one DocUp
     * offers: an arbitrary string from a client is not a label value, nor a
     * row of its own in the usage rollup.
     *
     * @param  array<string, mixed>  $params
     */
    private static function toolOf(string $method, array $params): ?string
    {
        $name = $method === 'tools/call' ? ($params['name'] ?? null) : null;

        return is_string($name) && in_array($name, ToolDefinitions::NAMES, true) ? $name : null;
    }

    /** @return list<string> */
    private static function origins(): array
    {
        $origins = [];

        foreach (app(McpSettings::class)->current()['origins'] as $origin) {
            if ($origin !== '') {
                $origins[] = $origin;
            }
        }

        return $origins;
    }
}
