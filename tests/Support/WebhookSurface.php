<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use Tests\Arch\ArchitectureTest;
use Tests\Feature\Webhooks\WebhookRouteTest;

/**
 * Every webhook-shaped path this application is allowed to have, declared once.
 *
 * 🛑 **Two tests enforce §8.19.3's "no second webhook endpoint" and they look
 * at different things, which is why they stay separate and this does not.**
 * {@see ArchitectureTest::test_no_route_file_declares_a_second_webhook_endpoint()}
 * greps the route files' source text, so it catches a route that is declared
 * but never registered — behind a feature flag, inside a conditional, in a file
 * nothing loads yet. {@see WebhookRouteTest::test_no_other_route_accepts_a_webhook_shaped_path()}
 * reads the live route table, so it catches a route that is registered but not
 * declared in a route file — a closure in a service provider, a package's own
 * routes. Neither subsumes the other.
 *
 * What they must not each own is the **expectation**. Nine management routes
 * were once added with the first test updated and not the second, which then
 * failed in CI with the same message about the same requirement — the
 * recurring shape of a control that is correct everywhere it is called and is
 * not called everywhere. One declaration, two readers.
 */
final class WebhookSurface
{
    /**
     * 🛑 §8.19.3's one signed delivery route.
     *
     * > "An **unsigned** generic webhook endpoint MUST NOT exist — Read the
     * > Docs ships one and it is a build-trigger oracle."
     *
     * In the `_/` namespace, which is how the partition tells an ingress route
     * from a management one without a list of names.
     */
    public const INGRESS = '_/webhook/{integration}';

    /**
     * §8.19.4's management surface, by distinct path.
     *
     * None of these receives a delivery: each sits inside the `api/v3` group
     * behind `api.token` and a `token.can:` capability. Another path is a
     * decision somebody records here rather than a route nothing notices.
     *
     * @var list<string>
     */
    public const MANAGEMENT = [
        // §8.3.6: sets up a repository's webhook at its provider. It receives
        // nothing from one.
        'repositories/{repository}/webhook',
        'webhook-endpoints',
        'webhook-endpoints/{endpoint}',
        'webhook-endpoints/{endpoint}/deliveries',
        'webhook-endpoints/{endpoint}/deliveries/{delivery}',
        'webhook-endpoints/{endpoint}/deliveries/{delivery}/replay',
        'webhook-endpoints/{endpoint}/rotate',
    ];

    /**
     * The dashboard's own, which sit behind a session, a capability and,
     * for every change, a step-up window. None receives a delivery: they
     * manage §8.19.4's outgoing endpoints (RM-320) and §8.3.6's repository
     * set-up, which shares its path with the API's.
     *
     * Relative to `o/{organisation}/`, as routes/web.php spells them.
     *
     * @var list<string>
     */
    public const array DASHBOARD = [
        'repositories/{repository}/webhook',
        'webhooks',
        'webhooks/{endpoint}',
        'webhooks/{endpoint}/deliveries/{delivery}/replay',
        'webhooks/{endpoint}/secret',
    ];

    /** The dashboard routes' prefix in the live route table. */
    private const string DASHBOARD_PREFIX = 'o/{organisation}';

    /**
     * The management paths as the live route table spells them, sorted.
     *
     * @param  string  $prefix  the route group's prefix, with no trailing slash
     * @return list<string>
     */
    public static function management(string $prefix = ''): array
    {
        $paths = array_map(
            static fn (string $path): string => $prefix === '' ? $path : $prefix.'/'.$path,
            self::MANAGEMENT,
        );

        // `sort()` reindexes in place, so the result is already a list.
        sort($paths);

        return $paths;
    }

    /**
     * Every management path as the route files spell them, sorted: the
     * API's and the dashboard's, which may share a path.
     *
     * @return list<string>
     */
    public static function declared(): array
    {
        $paths = array_values(array_unique([...self::MANAGEMENT, ...self::DASHBOARD]));
        sort($paths);

        return $paths;
    }

    /**
     * The dashboard's paths as the live route table spells them, sorted.
     *
     * @return list<string>
     */
    public static function dashboard(): array
    {
        $paths = array_map(static fn (string $path): string => self::DASHBOARD_PREFIX.'/'.$path, self::DASHBOARD);
        sort($paths);

        return $paths;
    }

    /**
     * Split webhook-shaped paths into the ingress half and everything else.
     *
     * @param  list<string>  $paths
     * @return array{0: list<string>, 1: list<string>} ingress, then the rest
     */
    public static function partition(array $paths): array
    {
        $ingress = [];
        $rest = [];

        foreach (array_values(array_unique($paths)) as $path) {
            /*
             * On the `_/` namespace rather than on a name, because that is the
             * property §8.19.3 is about: `_/` is the reserved ingress prefix
             * (§8.9.3), and a delivery route outside it would be one a project
             * path could shadow.
             */
            if (str_starts_with($path, '_/') || str_contains($path, '/_/')) {
                $ingress[] = $path;

                continue;
            }

            $rest[] = $path;
        }

        sort($ingress);
        sort($rest);

        return [$ingress, $rest];
    }
}
