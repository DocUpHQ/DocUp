<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Exceptions\McpError;

/**
 * The MCP method dispatcher (§8.24.3, §8.24.4): one JSON-RPC request in, one
 * result out, nothing kept between the two.
 *
 * The transport has already decided the revision, checked the headers and
 * established the principal; this maps a method to its answer and stamps
 * what revision 2026-07-28 asks of every result. It is read-only by
 * construction: there is no method here that writes, and §8.24.4 is why.
 */
final readonly class McpServer
{
    /** How long a client may hold a result that is the same for everyone. */
    private const int PUBLIC_TTL_MS = 3_600_000;

    /** @param  McpCatalogue  $catalogue  the tools and resources */
    public function __construct(private McpCatalogue $catalogue) {}

    /**
     * Answer one request.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the result object
     *
     * @throws McpError for every refusal, which the transport renders
     */
    public function handle(string $method, array $params, McpCall $call): array
    {
        [$result, $scope] = match ($method) {
            'server/discover' => $call->isLatest() ? [$this->discover(), 'public'] : throw McpError::methodNotFound($method),
            'initialize' => $call->isLatest() ? throw McpError::methodNotFound($method) : [$this->initialize(), null],
            'ping' => [[], null],
            'tools/list' => [['tools' => $this->catalogue->tools()], 'public'],
            'tools/call' => [$this->callTool($params, $call), null],
            'resources/list' => [$this->catalogue->resources(self::cursor($params), $call), 'private'],
            'resources/templates/list' => [['resourceTemplates' => $this->catalogue->templates($call)], 'public'],
            'resources/read' => [$this->catalogue->readResource(self::uri($params), $call), 'private'],
            default => throw McpError::methodNotFound($method),
        };

        return $call->isLatest() ? $this->stamp($method, $result, $scope) : $result;
    }

    /**
     * `server/discover`: what this server is, for any caller.
     *
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        return [
            'supportedVersions' => Protocol::REVISIONS,
            'capabilities' => self::capabilities(),
            'serverInfo' => self::serverInfo(),
            'instructions' => Protocol::INSTRUCTIONS,
        ];
    }

    /**
     * 2025-11-25's `initialize`, answered without a session: there is no
     * `Mcp-Session-Id` to issue, because nothing is kept (§8.24.3).
     *
     * @return array<string, mixed>
     */
    private function initialize(): array
    {
        return [
            'protocolVersion' => Protocol::COMPATIBLE,
            'capabilities' => self::capabilities(),
            'serverInfo' => self::serverInfo(),
            'instructions' => Protocol::INSTRUCTIONS,
        ];
    }

    /**
     * `tools/call`, its name and arguments checked for shape.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(array $params, McpCall $call): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (! is_string($name) || $name === '') {
            throw McpError::invalidParams('A tool call names its tool.');
        }

        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw McpError::invalidParams('A tool call\'s arguments are an object.');
        }

        /** @var array<string, mixed> $arguments */
        return $this->catalogue->callTool($name, $arguments, $call);
    }

    /**
     * What revision 2026-07-28 asks of every result: `resultType`, the
     * caching hints on a list or a read, and the server's identity.
     *
     * 🛑 `cacheScope` is `private` unless the result is the same for every
     * caller (§8.24.3). A list of resources is the principal's own, so it is
     * private with no lifetime; the tool list and the server description are
     * the same for everyone.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function stamp(string $method, array $result, ?string $scope): array
    {
        $result['resultType'] = 'complete';

        if (in_array($method, Protocol::CACHEABLE_METHODS, true)) {
            $result['ttlMs'] = $scope === 'public' ? self::PUBLIC_TTL_MS : 0;
            $result['cacheScope'] = $scope === 'public' ? 'public' : 'private';
        }

        $meta = is_array($result['_meta'] ?? null) ? $result['_meta'] : [];
        $meta[Protocol::META_SERVER_INFO] = self::serverInfo();
        $result['_meta'] = $meta;

        return $result;
    }

    /**
     * §8.24.4: tools and resources, nothing else; no subscriptions and no
     * list-change notifications, because a stateless server has nobody to
     * notify.
     *
     * @return array<string, array<string, bool>>
     */
    private static function capabilities(): array
    {
        return [
            'tools' => ['listChanged' => false],
            'resources' => ['subscribe' => false, 'listChanged' => false],
        ];
    }

    /** @return array{name: string, version: string} */
    private static function serverInfo(): array
    {
        $release = config('docup.release');

        return ['name' => 'DocUp', 'version' => is_string($release) && $release !== '' ? $release : 'unreleased'];
    }

    /** @param  array<string, mixed>  $params */
    private static function cursor(array $params): ?string
    {
        $cursor = $params['cursor'] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /** @param  array<string, mixed>  $params */
    private static function uri(array $params): string
    {
        $uri = $params['uri'] ?? null;

        if (! is_string($uri) || $uri === '') {
            throw McpError::invalidParams('A resource read names its URI.');
        }

        return $uri;
    }
}
