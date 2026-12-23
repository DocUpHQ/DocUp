<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\EdgeAssertion;
use App\Auth\Providers\ReaderPresentation;
use App\Auth\Providers\TestLogins\EdgeTestLogin;
use App\Readers\ReaderInput;
use App\Readers\ReaderRejection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /_/auth/test-login`, on a documentation host: an operator proves a
 * client-certificate or trusted-header binding with a request of their own
 * (§8.12.19, RM-437).
 *
 * 🛑 It signs nobody in and sets no cookie. Without the token an operator was
 * given it is a 404, like any other address that is not there (§8.12.23).
 */
final readonly class EdgeTestLoginController
{
    /**
     * @param  EdgeTestLogin  $testLogins  the waiting test login and the driver that decides it
     * @param  OrganisationContext  $context  spans every organisation: the token says which binding
     */
    public function __construct(private EdgeTestLogin $testLogins, private OrganisationContext $context) {}

    /** Answer whether this very request satisfies the binding under test. */
    public function __invoke(Request $request): Response
    {
        $token = ReaderInput::string($request->query('token')) ?? '';

        // As ReaderResolver reads a reader's own request, so the test decides what a sign-in would.
        $presented = new ReaderPresentation(
            bearer: $request->bearerToken(),
            remoteAddress: $request->ip(),
            edge: EdgeAssertion::from($request),
        );

        try {
            $passed = $this->context->acrossAllOrganisations(fn (): ?bool => $this->testLogins->complete($token, $presented));
        } catch (BindingRefused) {
            $passed = null;
        }

        return match ($passed) {
            null => ReaderRejection::notFound(),
            true => self::text("The test login passed. The sign-in method can now be made active.\n", 200),
            false => self::text(
                "The test login did not pass: this request does not satisfy the sign-in method.\n\n"
                ."Check that you opened this address through your proxy, or with your certificate, and that\n"
                ."the proxy is in DOCUP_TRUSTED_PROXIES. Then load this page again. The link works for ten minutes.\n",
                403,
            ),
        };
    }

    private static function text(string $body, int $status): Response
    {
        return new Response($body, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
