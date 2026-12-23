<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Access\ReaderPolicies;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Bindings;
use App\Serving\Resolver;
use App\Serving\RoutingSnapshot;
use App\Serving\SnapshotVersion;
use App\Support\Uuid;

/**
 * Which sign-in method a reader is sent to for one page (§8.12.3, RM-438).
 *
 * Asked twice in one sign-in, on the documentation origin and again on the
 * dashboard, so both ends ask here and get the same answer.
 *
 * A project may have several methods in service: two providers while it moves
 * from one to the other, or one for staff and one for customers. The rule that
 * protects the page may name the one it accepts, and that one is chosen, because
 * signing in through another would only bring the reader back to a refusal.
 * Otherwise it is the oldest of the first type found, which is a stated answer
 * and not a good one: §8.12.3 gives no precedence between two methods at one scope.
 */
final readonly class SignInMethods
{
    /**
     * The types a person signs in through. The others are presented with the
     * request, or are no sign-in at all.
     */
    private const array INTERACTIVE = ['oidc', 'saml', 'ldap', 'password'];

    /**
     * @param  Bindings  $bindings  the methods in force for a project
     * @param  ReaderPolicies  $policies  which of them the page's rules name
     * @param  Resolver  $resolver  which version and path the reader asked for
     */
    public function __construct(
        private Bindings $bindings,
        private ReaderPolicies $policies,
        private Resolver $resolver,
    ) {}

    /**
     * @param  string  $returnPath  the page the reader wants, on this host
     * @param  string|null  $type  one type only, for the page that serves it
     */
    public function forPath(RoutingSnapshot $snapshot, string $returnPath, ?string $type = null): ?BindingContext
    {
        $match = $snapshot->matchFor($returnPath);

        if ($match === null) {
            return null;
        }

        $project = $match->mount->project;

        $usable = array_values(array_filter(
            $this->bindings->contextsFor($project->id, $project->organisationId, $project->authzEpoch),
            static fn (BindingContext $binding): bool => $binding->isUsable()
                && in_array($binding->type, $type === null ? self::INTERACTIVE : [$type], true),
        ));

        if (count($usable) > 1) {
            $route = $this->resolver->resolveRoute($snapshot, $returnPath);

            if ($route->version instanceof SnapshotVersion) {
                $named = $this->policies->bindingsNamedAt($project, $route->version->slug, $route->language, $route->remainder);

                foreach ($usable as $binding) {
                    if (in_array(Uuid::toText($binding->id), $named, true)) {
                        return $binding;
                    }
                }
            }
        }

        return $usable[0] ?? null;
    }
}
