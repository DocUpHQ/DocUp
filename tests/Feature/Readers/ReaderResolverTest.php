<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Auth\AccessLevel;
use App\Readers\ReaderCookies;
use App\Readers\ReaderResolver;
use App\Serving\SnapshotProject;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * {@see ReaderResolver} asked directly, for the one branch no served page
 * reaches through a domain: a request with no domain at all.
 */
final class ReaderResolverTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 §8.12.11: grants and sessions are bound to a domain. A request with
     * no domain has nothing to check them against, so it is the public's,
     * whatever cookies it carries. They are not read, and so not rejected
     * either: a cookie nobody checked is not a refused credential.
     */
    public function test_a_request_with_no_domain_is_the_publics(): void
    {
        $request = Request::create('https://docs.example.test/en/latest/', 'GET', [], [
            ReaderCookies::SESSION => 'a session handle',
            ReaderCookies::GRANT => 'a grant',
        ]);

        $reader = app(ReaderResolver::class)->establish($request, null, $this->project());

        $this->assertSame(AccessLevel::Public, $reader->context->level);
        $this->assertNull($reader->session);
        $this->assertNull($reader->grant);
        $this->assertFalse($reader->credentialRejected, 'nothing was checked, so nothing was rejected');
        $this->assertFalse($reader->context->credentialPresented);
        $this->assertNull($reader->degradedBinding);
    }

    private function project(): SnapshotProject
    {
        return new SnapshotProject(
            id: random_bytes(16),
            slug: 'no-domain',
            urlPrefix: null,
            versioningScheme: 'lang_and_version',
            routingEpoch: 0,
            visibility: 'members',
            chromeMode: 'docup',
            defaultVersionId: null,
            organisationId: random_bytes(16),
        );
    }
}
