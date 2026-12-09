<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Logging;

use App\Logging\RequestId;
use PHPUnit\Framework\TestCase;

/**
 * §15.1's identifier, on its own.
 *
 * The value of a correlation identifier is entirely in its properties — it is
 * stable within one unit of work, unique between them, and not chosen by the
 * caller — so each of those gets a test here rather than being inferred from
 * the fact that a log line contains something.
 */
final class RequestIdTest extends TestCase
{
    public function test_the_identifier_is_stable_within_one_unit_of_work(): void
    {
        $id = new RequestId;

        $this->assertSame($id->value(), $id->value(), 'an identifier that changes joins nothing');
    }

    public function test_the_shape_is_a_build_id_and_two_units_of_work_differ(): void
    {
        $a = (new RequestId)->value();
        $b = (new RequestId)->value();

        // Deliberately the same shape as `bin2hex($build->id)`, so one grep
        // pattern finds either in an aggregator.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a);
        $this->assertSame(RequestId::LENGTH, strlen($a));
        $this->assertNotSame($a, $b);
    }

    /**
     * 🛑 An inbound header is never adopted as ours.
     *
     * This is the requirement, not an implementation detail: `X-Request-Id`
     * arrives from outside on every public documentation host (§8.1.4), so a
     * caller who could choose their own identifier could collide with another
     * tenant's on purpose or make their own requests unfindable by reusing one
     * value for ever.
     */
    public function test_an_inbound_identifier_does_not_become_ours(): void
    {
        $id = new RequestId;
        $ours = $id->value();

        $id->recordUpstream('chosen-by-the-caller');

        $this->assertSame($ours, $id->value());
        $this->assertSame('chosen-by-the-caller', $id->upstream());
    }

    /**
     * 🛑 The log-injection defence, and it REJECTS rather than cleans.
     *
     * One JSON object per line is what makes the output parseable, so a header
     * carrying a newline would let an anonymous caller forge whole records in
     * the operator's aggregator. Stripping the punctuation would be equally
     * safe and would leave `abclevelEMERGENCYmessagediskfull` in a field whose
     * only purpose is to be pasted into the caller's own search — a value
     * that matches nothing there is worse than no value.
     */
    public function test_a_forged_inbound_identifier_leaves_no_field_at_all(): void
    {
        $id = new RequestId;
        $id->recordUpstream("abc\n".(string) json_encode(['level' => 'EMERGENCY', 'message' => 'disk full']));

        $this->assertNull($id->upstream(), 'a mangled identifier is worse than an absent one');
    }

    /** The same for anything else that is not of the shape we will record. */
    public function test_an_unusable_inbound_identifier_is_recorded_as_nothing(): void
    {
        $id = new RequestId;

        foreach (['<<<>>>', '', 'has a space', "tab\there", 'semi;colon', str_repeat('a', 65)] as $hostile) {
            $id->recordUpstream($hostile);
            $this->assertNull($id->upstream(), 'recorded an identifier of the wrong shape: '.$hostile);
        }

        $id->recordUpstream(null);
        $this->assertNull($id->upstream());
    }

    /**
     * ...and the shapes a real CDN sends are kept verbatim, which is the
     * direction that must not regress.
     */
    public function test_a_well_formed_inbound_identifier_is_kept_verbatim(): void
    {
        foreach ([
            'cdn-trace-9f3b',
            '0HNFA2JVBJ9A8:00000001',
            'Root=1-63441c4a-abcdef012345678912345678',
            str_repeat('a', 64),
        ] as $plausible) {
            $id = new RequestId;
            $id->recordUpstream($plausible);

            // The two that contain `:` are rejected, and that is a deliberate
            // trade: `:` is a label separator in several aggregators. The
            // assertion is on the RULE, not on a guess about one vendor.
            $expected = preg_match('/^[A-Za-z0-9._\-]{1,64}$/', $plausible) === 1 ? $plausible : null;

            $this->assertSame($expected, $id->upstream(), $plausible);
        }
    }

    /**
     * 🛑 `adopt()` is the worker's path and takes only our own shape.
     *
     * The column it reads is ours, so a value that is not our shape means the
     * row was written by something else or edited by hand. Keeping the
     * worker's own identifier in that case is the honest outcome: the build
     * log still carries one and it simply joins to nothing upstream.
     */
    public function test_adoption_takes_our_shape_and_refuses_anything_else(): void
    {
        $id = new RequestId;
        $mine = $id->value();

        $id->adopt('../../etc/passwd');
        $this->assertSame($mine, $id->value());

        $id->adopt('ABCDEF0123456789abcdef0123456789');
        $this->assertSame($mine, $id->value(), 'upper case is not the shape we mint');

        $id->adopt('0123456789abcdef');
        $this->assertSame($mine, $id->value(), 'half the length is not the shape we mint');

        $theirs = '0123456789abcdef0123456789abcdef';
        $id->adopt($theirs);
        $this->assertSame($theirs, $id->value());
    }
}
