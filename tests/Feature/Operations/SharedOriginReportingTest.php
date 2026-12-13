<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Models\Domain;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * §8.10.20's acknowledgement, reported (RM-226).
 *
 * The acknowledgement is written when a mount makes a hostname shared. A
 * shared hostname without one is named by `docup:doctor`, as a warning,
 * because nobody has it on record that its projects share one origin.
 */
final class SharedOriginReportingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_shared_hostname_without_an_acknowledgement_is_named(): void
    {
        $this->sharedDomain('shared.acme.example', acknowledged: false);

        $result = $this->check('Shared origins');

        $this->assertSame('warn', $result['status'], $result['detail']);
        $this->assertStringContainsString('shared.acme.example', $result['detail']);
        $this->assertSame('SPEC 8.10.20', $result['ref']);
    }

    public function test_an_acknowledged_shared_hostname_is_not_named(): void
    {
        $this->sharedDomain('acknowledged.acme.example', acknowledged: true);

        $result = $this->check('Shared origins');

        $this->assertStringNotContainsString('acknowledged.acme.example', $result['detail']);
        $this->assertNotSame('fail', $result['status'], 'a warning at most: the state is not a fault');
    }

    private function sharedDomain(string $host, bool $acknowledged): Domain
    {
        $organisation = Organisation::query()->firstOrCreate(
            ['slug' => 'shared-origin-reporting'],
            ['name' => 'Shared Origin Reporting'],
        );

        Domain::query()->withoutGlobalScopes()->where('host', $host)->delete();

        $domain = new Domain;
        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => Carbon::now(),
            'shared_origin' => true,
            'shared_origin_acknowledged_at' => $acknowledged ? Carbon::now() : null,
        ])->save();

        return $domain;
    }

    /**
     * One named row of `docup:doctor --json`.
     *
     * @return array{status: string, detail: string, ref: string}
     */
    private function check(string $name): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{check?: string, status?: string, detail?: string, ref?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if (($result['check'] ?? null) === $name) {
                return [
                    'status' => (string) ($result['status'] ?? ''),
                    'detail' => (string) ($result['detail'] ?? ''),
                    'ref' => (string) ($result['ref'] ?? ''),
                ];
            }
        }

        $this->fail('docup:doctor no longer reports on '.$name);
    }
}
