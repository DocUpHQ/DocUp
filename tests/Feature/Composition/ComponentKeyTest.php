<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Auth\OrganisationContext;
use App\Composition\Components;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Models\Organisation;
use App\Support\Uuid;
use App\Versions\VersionSlug;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * §8.19.1: a component key, and a version slug, can be addressed by itself.
 *
 * The API tries a UUID-shaped reference as an id first, so a key copied from
 * another component's id made requests by that key, DELETE included, act on
 * the other component; a slash cannot travel in a path segment at all
 * (RM-781, B34-9).
 */
final class ComponentKeyTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_key_shaped_like_an_identifier_or_holding_a_slash_is_refused(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $organisation = Organisation::query()->create(['name' => 'Keys', 'slug' => 'keys-'.bin2hex(random_bytes(3))]);
        $context->for($organisation->id);

        foreach ([Uuid::toText(Uuid::v7()), 'docs/api'] as $key) {
            try {
                app(Components::class)->register($organisation->id, $key, 'Bad');
                $this->fail("'{$key}' was accepted as a component key");
            } catch (CompositionRefused $refused) {
                $this->assertSame(CompositionRejection::ComponentKeyUnaddressable, $refused->rejection);
            }
        }

        $this->assertSame('docs', app(Components::class)->register($organisation->id, 'docs', 'Fine')->key);
        $context->forget();
    }

    public function test_a_version_slug_shaped_like_an_identifier_is_reserved(): void
    {
        $this->assertTrue(VersionSlug::isReserved(Uuid::toText(Uuid::v7())));
        $this->assertFalse(VersionSlug::isReserved('v1.2'));
    }
}
