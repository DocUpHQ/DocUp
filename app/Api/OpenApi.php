<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Api;

use App\Support\Refusal;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

/**
 * §8.19.1's OpenAPI document, generated from the thing it documents.
 *
 * 🛑 **The structure is read from the route table, not written down.** Paths,
 * methods, path parameters, which routes accept no credential and which
 * capability each one requires are all facts the application already holds, and
 * a second hand-maintained copy of them is the two-reader failure this phase
 * has found nine times — a document that says `PATCH` where the route says
 * `PUT` is worse than no document, because a generated client is built from it.
 *
 * What a generator cannot know is which resource a route answers with and what
 * that resource's fields are, so {@see Schema} declares exactly that and
 * nothing else. `OpenApiTest` then compares the whole against bodies the real
 * kernel produced, which is §8.19.1's "validated in CI against live
 * responses".
 *
 * 🛑 **Every operation carries the four refusal shapes**, and they are the
 * phase's own contract rather than boilerplate: 404 for anything unreachable
 * (§8.2.2 makes "forbidden" and "no such thing" the same bytes), 403 for a
 * capability or scope the credential lacks, 422 carrying a {@see Refusal}'s
 * stable identifier, and 429 carrying §8.19.2's. A client that cannot tell
 * them apart retries the ones it must not.
 */
final class OpenApi
{
    public const string SPECIFICATION = '3.1.0';

    /**
     * The operations that answer 503 when every place for a search is taken
     * (RM-413, `App\Search\SearchPlaces`).
     *
     * @var list<string>
     */
    private const array MAY_BE_BUSY = ['api.v3.search'];

    /**
     * Routes whose success status is not what the verb implies.
     *
     * 🛑 Derived first and **verified by the live walk**: `OpenApiTest` asserts
     * the status this class publishes is the status the kernel answered, for
     * every route it walks. So this map is corrected by a failing test rather
     * than by somebody reading controllers, and an entry nobody needs fails
     * the same way.
     *
     * @var array<string, int>
     */
    private const array STATUS_OVERRIDES = [
        'api.v3.versions.unpin' => 200,
        'api.v3.domains.verify' => 200,
        'api.v3.domain-claims.verify' => 200,
        'api.v3.builds.cancel' => 200,
        'api.v3.versions.rollback' => 200,
        // RM-373: ending sessions creates nothing, so 200 and not 201.
        'api.v3.projects.reader-sessions.revoke' => 200,
        'api.v3.reader-identities.sessions.revoke' => 200,
        // RM-366: deciding a held change creates nothing, so 200 and not 201.
        'api.v3.versions.held-change' => 200,
        // RM-408: the build runs later, on a worker, so 202 and not 201.
        'api.v3.versions.builds.store' => 202,
        'api.v3.webhook-endpoints.rotate' => 200,
        'api.v3.webhook-endpoints.deliveries.replay' => 200,
        'api.v3.collections.projects.store' => 201,
        'api.v3.components.variables.update' => 200,
        // §8.12.25 creates nothing: a 201 would promise a resource at a URL.
        'api.v3.projects.policy-simulations.store' => 200,
        'api.v3.domains.header-policies.update' => 200,
        // A probe and a transition act on a binding; neither creates one.
        'api.v3.projects.bindings.probe' => 200,
        'api.v3.repositories.webhook.store' => 200,
        'api.v3.projects.bindings.transition' => 200,
        'api.v3.organisation.bindings.probe' => 200,
        'api.v3.organisation.bindings.transition' => 200,
        'api.v3.projects.theme-revisions.publish' => 200,
        'api.v3.organisation.theme-revisions.publish' => 200,
    ];

    /**
     * The whole document.
     *
     * @return array<string, mixed>
     */
    public static function document(): array
    {
        return [
            'openapi' => self::SPECIFICATION,
            'info' => [
                'title' => 'DocUp API v3',
                'version' => '3',
                'description' => 'The REST API of a DocUp installation (§8.19.1). '
                    .'Authentication is a bearer token (§8.19.2); its rate limits are '
                    .'published by GET /api/v3.',
                'license' => ['name' => 'Apache-2.0', 'identifier' => 'Apache-2.0'],
            ],
            'servers' => [['url' => url('/api/v3')]],
            /*
             * 🛑 v3 and not v1, because §8.19.1 names "REST API v3" so that an
             * importer or a CI script written against Read the Docs' v3 finds
             * the shape it expects at the path it expects (§3, §20.4).
             */
            'security' => [['bearerAuth' => []]],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'A §8.13.6 dashboard token. Never a reader credential: '
                            .'§8.13.6 keeps the two families apart, and conflating them is how a '
                            .'long-lived automation token ends up granting documentation access.',
                    ],
                ],
                'schemas' => self::schemas(),
                'responses' => self::refusals(),
            ],
            'paths' => self::paths(),
        ];
    }

    /**
     * One schema per declared resource.
     *
     * @return array<string, mixed>
     */
    private static function schemas(): array
    {
        $schemas = [
            'Refusal' => [
                'type' => 'object',
                'description' => 'A refusal carrying a stable, namespaced identifier (§8.19.1). '
                    .'`error` is the contract and may be branched on; `message` is prose and '
                    .'may be reworded.',
                'properties' => [
                    'error' => ['type' => 'string', 'examples' => ['domain.header_value_unsafe']],
                    'message' => ['type' => 'string'],
                ],
                'required' => ['error'],
            ],
        ];

        foreach (Schema::RESOURCES as $resource => $fields) {
            $properties = [];

            foreach ($fields as $field => $declared) {
                $type = Schema::typeOf($declared);

                $properties[$field] = $field === 'id'
                    ? ['type' => $type]
                    /*
                     * Nullable everywhere else, and the asymmetry is chosen:
                     * see the note on `Schema`. A resource with no identifier
                     * is not addressable, so `id` is the one field a caller
                     * may rely on.
                     */
                    : ['type' => [$type, 'null']];
            }

            $schemas[self::schemaName($resource)] = [
                'type' => 'object',
                'properties' => $properties,
                /*
                 * 🛑 Read from the same declaration the contract test reads,
                 * not derived a second time here. A published `required` list
                 * that disagrees with the list the test enforces is the two-
                 * readers failure this phase has found ten times.
                 */
                'required' => Schema::requiredFieldsOf($resource),
            ];
        }

        return $schemas;
    }

    /**
     * The refusal responses every operation shares.
     *
     * @return array<string, mixed>
     */
    private static function refusals(): array
    {
        $body = ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Refusal']]];

        return [
            'Unauthorized' => [
                'description' => 'No credential, or one that is expired, revoked, never existed '
                    .'or presented from an address it is not bound to — all one answer, because '
                    .'distinguishing them tells somebody which stolen token is worth more effort '
                    .'(§8.13.6).',
                'content' => $body,
            ],
            'Forbidden' => [
                'description' => 'The credential lacks the capability (`forbidden`) or is scoped '
                    .'to a different subject (`out_of_scope`). §8.13.6 checks both, never one '
                    .'instead of the other.',
                'content' => $body,
            ],
            'NotFound' => [
                'description' => 'Unreachable. §8.2.2 makes an absent row, another tenant\'s row '
                    .'and a malformed identifier the same bytes, so this is also the answer for '
                    .'something that exists and is not yours.',
                'content' => $body,
            ],
            'Refused' => [
                'description' => 'A well-formed request the rules decline, carrying the service\'s '
                    .'stable identifier (§8.19.1).',
                'content' => $body,
            ],
            'RateLimited' => [
                'description' => 'Over §8.19.2\'s published limit. Carries `Retry-After`; the '
                    .'limits are published by GET /api/v3.',
                'headers' => [
                    'Retry-After' => [
                        'description' => 'Seconds to wait before retrying.',
                        'schema' => ['type' => 'integer'],
                    ],
                ],
                'content' => $body,
            ],
            'Busy' => [
                'description' => 'Every place for a search was taken (`search.busy`). Nothing is '
                    .'wrong with the request: repeat it after `Retry-After` seconds.',
                'headers' => [
                    'Retry-After' => [
                        'description' => 'Seconds to wait before retrying.',
                        'schema' => ['type' => 'integer'],
                    ],
                ],
                'content' => $body,
            ],
        ];
    }

    /**
     * Every `api/v3` path, read from the route table.
     *
     * @return array<string, mixed>
     */
    private static function paths(): array
    {
        $paths = [];

        foreach (self::routes() as $route) {
            $path = self::pathOf($route);
            $name = (string) $route->getName();

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $paths[$path][strtolower($method)] = self::operation($route, $name, $method);
            }
        }

        ksort($paths);

        return $paths;
    }

    /**
     * One operation.
     *
     * @return array<string, mixed>
     */
    private static function operation(RouteDefinition $route, string $name, string $method): array
    {
        $capability = self::capabilityOf($route);

        $fields = RequestFields::FIELDS[$name] ?? [];
        $reads = in_array(strtolower($method), ['get', 'head', 'delete'], true);

        $operation = [
            'operationId' => $name,
            'parameters' => [...self::parameters($route), ...($reads ? self::queryParameters($fields) : [])],
            'responses' => self::responses($name, $method),
        ];

        if (! $reads && $fields !== []) {
            $operation['requestBody'] = self::requestBody($fields);
        } elseif (isset(Schema::NO_REQUEST_BODY[$name])) {
            $operation['description'] = 'Takes no body. '.Schema::NO_REQUEST_BODY[$name];
        }

        if ($capability !== null) {
            /*
             * An extension rather than a description, so tooling can read it:
             * "which capability do I need" is the question an operator asks of
             * every endpoint, and the answer is in the route table.
             */
            $operation['x-docup-capability'] = $capability;
        }

        if (self::acceptsNoCredential($route)) {
            /*
             * 🛑 An empty security array is the OpenAPI way of saying "this one
             * is open", and §8.5.22 is the only legitimate case: build-log
             * visibility for anonymous readers of public projects is a
             * per-project setting, so the endpoint has to be reachable without
             * a credential in order to then refuse almost everybody.
             */
            $operation['security'] = [[], ['bearerAuth' => []]];
        }

        return $operation;
    }

    /**
     * 🛑 A write's body, from {@see RequestFields} (RM-831, §8.19.1): what the
     * controller's own `validate()` accepts, so a generated client has an
     * argument for every field and no field the server would refuse.
     *
     * Sent as JSON, or as a form when a field is a file, as an upload is.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private static function requestBody(array $fields): array
    {
        $schema = self::objectSchema($fields);
        $form = array_filter($fields, static fn (array $field): bool => ($field['type'] ?? null) === 'file') !== [];

        return [
            'required' => isset($schema['required']),
            'content' => [$form ? 'multipart/form-data' : 'application/json' => ['schema' => $schema]],
        ];
    }

    /**
     * A read's filters, and a delete's, as query parameters.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private static function queryParameters(array $fields): array
    {
        $parameters = [];

        foreach ($fields as $name => $field) {
            $parameters[] = [
                'name' => $name,
                'in' => 'query',
                'required' => ($field['required'] ?? false) === true,
                'schema' => self::fieldSchema($field),
            ];
        }

        return $parameters;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private static function objectSchema(array $fields): array
    {
        $schema = ['type' => 'object', 'properties' => []];
        $required = [];

        foreach ($fields as $name => $field) {
            $schema['properties'][$name] = self::fieldSchema($field);

            if (($field['required'] ?? false) === true) {
                $required[] = $name;
            }
        }

        if ($required !== []) {
            sort($required);
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * One field's declaration as a JSON Schema. Nullable is a type in
     * OpenAPI 3.1, and a field with no type rule takes any JSON value.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private static function fieldSchema(array $field): array
    {
        $type = $field['type'] ?? null;
        $schema = $type === 'file' ? ['type' => 'string', 'format' => 'binary'] : [];

        if (is_string($type) && $type !== 'file') {
            $schema['type'] = ($field['nullable'] ?? false) === true ? [$type, 'null'] : $type;
        }

        foreach (['format', 'enum'] as $key) {
            if (isset($field[$key]) && $field[$key] !== []) {
                $schema[$key] = $field[$key];
            }
        }

        if (is_array($field['items'] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $field['items'];
            $schema['items'] = self::fieldSchema($items);
        }

        if (is_array($field['properties'] ?? null)) {
            /** @var array<string, array<string, mixed>> $properties */
            $properties = $field['properties'];
            $schema = [...$schema, ...array_diff_key(self::objectSchema($properties), ['type' => true])];
        }

        return $schema;
    }

    /**
     * The responses one operation publishes, keyed by status.
     *
     * The key type is `int|string` rather than `string` because PHP coerces a
     * numeric-string array key to an integer, so `'200'` is 200 the moment it
     * is written. `json_encode` still emits it as an object member, which is
     * what OpenAPI needs, but a `array<string, mixed>` annotation here would
     * be a lie PHPStan is right to reject.
     *
     * @return array<int|string, mixed>
     */
    private static function responses(string $name, string $method): array
    {
        /** @var array<int|string, mixed> $responses */
        $responses = [];
        $status = self::successStatus($name, $method);
        $declared = Schema::RESPONSES[$name] ?? Schema::UNDESCRIBED;

        if ($declared === Schema::NO_BODY) {
            $responses[(string) $status] = ['description' => 'Done. No body.'];
        } elseif ($declared === Schema::UNDESCRIBED) {
            $responses[(string) $status] = [
                'description' => 'Success. '
                    .(Schema::UNDESCRIBED_REASONS[$name] ?? 'Not yet described by this document.'),
            ];
        } else {
            $resource = (string) Schema::resourceOf($name);
            $reference = ['$ref' => '#/components/schemas/'.self::schemaName($resource)];

            $properties = [
                'data' => Schema::isCollection($name)
                    ? ['type' => 'array', 'items' => $reference]
                    : $reference,
            ];

            foreach (Schema::EXTRAS[$name] ?? [] as $extra) {
                $properties[$extra] = ['description' => 'A rule this endpoint publishes (§8.19.1).'];
            }

            $responses[(string) $status] = [
                'description' => 'Success.',
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => $properties,
                    'required' => ['data'],
                    /*
                     * 🛑 Closed, because `Schema::EXTRAS` declares every
                     * member an endpoint publishes besides `data`. An open
                     * object would let an endpoint stop publishing one — a
                     * silent breaking change — without the contract noticing.
                     */
                    'additionalProperties' => false,
                ]]],
            ];
        }

        $responses['401'] = ['$ref' => '#/components/responses/Unauthorized'];
        $responses['403'] = ['$ref' => '#/components/responses/Forbidden'];
        $responses['404'] = ['$ref' => '#/components/responses/NotFound'];
        $responses['422'] = ['$ref' => '#/components/responses/Refused'];
        $responses['429'] = ['$ref' => '#/components/responses/RateLimited'];

        if (in_array($name, self::MAY_BE_BUSY, true)) {
            $responses['503'] = ['$ref' => '#/components/responses/Busy'];
        }

        return $responses;
    }

    /**
     * The status a success answers with.
     *
     * Derived from the verb and corrected by {@see self::STATUS_OVERRIDES},
     * which the live walk verifies.
     */
    public static function successStatus(string $name, string $method): int
    {
        return self::STATUS_OVERRIDES[$name] ?? match ($method) {
            'POST' => 201,
            'DELETE' => 204,
            default => 200,
        };
    }

    /**
     * The path parameters a route names.
     *
     * @return list<array<string, mixed>>
     */
    private static function parameters(RouteDefinition $route): array
    {
        $parameters = [];

        foreach ($route->parameterNames() as $parameter) {
            $parameters[] = [
                'name' => $parameter,
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'string'],
                'description' => 'A canonical UUID, or the slug where the resource has one '
                    .'(ADR 0006: an identifier that is neither is 404, never 500).',
            ];
        }

        return $parameters;
    }

    /** The capability a route's middleware requires, if any. */
    public static function capabilityOf(RouteDefinition $route): ?string
    {
        foreach ($route->gatherMiddleware() as $entry) {
            if (is_string($entry) && str_starts_with($entry, 'token.can:')) {
                return substr($entry, strlen('token.can:'));
            }
        }

        return null;
    }

    /** Whether a route is reachable with no credential at all (§8.5.22). */
    public static function acceptsNoCredential(RouteDefinition $route): bool
    {
        return in_array('api.token:optional', $route->gatherMiddleware(), true);
    }

    /** The document path, with the `api/v3` prefix removed. */
    public static function pathOf(RouteDefinition $route): string
    {
        $uri = $route->uri();

        if ($uri === 'api/v3') {
            return '/';
        }

        return '/'.substr($uri, strlen('api/v3/'));
    }

    /**
     * Every `api/v3` route, in path order.
     *
     * @return list<RouteDefinition>
     */
    public static function routes(): array
    {
        $routes = [];

        // `getRoutes()` is typed as the interface, which declares no iterator
        // even though every implementation is one.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v3')) {
                $routes[] = $route;
            }
        }

        usort($routes, static fn (RouteDefinition $a, RouteDefinition $b): int => $a->uri() <=> $b->uri());

        return $routes;
    }

    /** `componentSource` becomes `ComponentSource`, which is the OpenAPI idiom. */
    public static function schemaName(string $resource): string
    {
        return ucfirst($resource);
    }
}
