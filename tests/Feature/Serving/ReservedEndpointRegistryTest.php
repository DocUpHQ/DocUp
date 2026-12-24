<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 🛑 §20.2's reserved endpoints, held to the routes.
 *
 * The registry said it matched the routes and left out the unsubscribe link
 * and security.txt. Somebody writing edge or firewall rules from §20.2 would
 * block one-click unsubscribe, with no error anyone sees (RM-808, B24-11).
 * This is the list of every route under `/_/` and `/.well-known/`. A route
 * added or removed there fails here, and the change belongs in §20.2 as
 * well as in this list.
 */
final class ReservedEndpointRegistryTest extends TestCase
{
    /** Every method and path, as §20.2 lists them. */
    private const array REGISTRY = [
        'GET .well-known/acme-challenge/{token}',
        'GET .well-known/docup-epochs',
        'GET .well-known/docup-grant-jwks.json',
        'GET .well-known/oauth-authorization-server',
        'GET .well-known/oauth-protected-resource/mcp/{organisation}',
        'GET .well-known/security.txt',
        'GET .well-known/tdmrep.json',
        'GET _/addons',
        'GET _/addons/docup.js',
        'GET _/auth/callback',
        'GET _/auth/ldap',
        'GET _/auth/oidc/callback/{answeredAt?}',
        'GET _/auth/oidc/start',
        'GET _/auth/password',
        'GET _/auth/saml/start',
        'GET _/auth/share',
        'GET _/auth/start',
        'GET _/auth/test-login',
        'GET _/composition',
        'GET _/downloads/{language}/{version}/{format}',
        'GET _/edge/certificate',
        'GET _/edge/tls-permission',
        'GET _/health',
        'GET _/health/ready',
        'GET _/health/self-test',
        'GET _/md/{docupMdPath?}',
        'GET _/openapi/loader.js',
        'GET _/openapi/{renderer}/{file}',
        'GET _/provenance/{build}',
        'GET _/schema/docup-yaml/v1.json',
        'GET _/search',
        'GET _/theme/font/{hash}.woff2',
        'GET _/theme/{hash}.css',
        'GET _/x/{component}',
        'GET _/x/{component}/{docupXrefPath}',
        'GET|POST _/notifications/unsubscribe/{user}/{event?}',
        'POST _/analytics',
        'POST _/auth/ldap',
        'POST _/auth/logout',
        'POST _/auth/password',
        'POST _/auth/saml/acs',
        'POST _/auth/share',
        'POST _/webhook/{integration}',
    ];

    public function test_every_reserved_route_is_in_the_registry_and_nothing_else_is(): void
    {
        $served = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            if (str_starts_with($uri, '_/') || str_starts_with($uri, '.well-known/')) {
                $methods = array_values(array_diff($route->methods(), ['HEAD']));
                $served[implode('|', $methods).' '.$uri] = true;
            }
        }

        $served = array_keys($served);
        sort($served);
        $registry = self::REGISTRY;
        sort($registry);

        $this->assertSame($registry, $served, 'a route under /_/ or /.well-known/ was added or removed: update §20.2 and this list together');
    }
}
