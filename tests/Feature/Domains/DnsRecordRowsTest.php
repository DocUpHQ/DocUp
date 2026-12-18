<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Api\Presenter;
use App\Auth\OrganisationContext;
use App\Domains\DnsRecordRows;
use App\Domains\Domains;
use App\Models\Domain;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 🛑 §8.10.8: the rows the dashboard's two domain pages show are the
 * records the API tells an operator to publish (RM-320).
 *
 * The two answers come from one source, {@see Presenter::dns()}. These hold
 * that the page's rows are that answer, field for field, and nothing else:
 * an operator copying from the page and one reading the API must publish
 * the same records.
 */
final class DnsRecordRowsTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'docup.origins.docs' => 'docs.docup.test',
            'domains.ingress_addresses' => ['192.0.2.10', '2001:db8::10'],
        ]);

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Rows Co', 'slug' => 'rows-'.bin2hex(random_bytes(4))]);
        $context->forget();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** A subdomain: the proving record, and the routing ones, exactly as the API gives them. */
    public function test_a_subdomains_rows_are_the_apis_records(): void
    {
        $domain = $this->add('docs.rows-'.bin2hex(random_bytes(3)).'.example.com');
        $rows = DnsRecordRows::of($domain);
        $api = Presenter::dns($domain);

        $this->assertFalse($rows['apex']);
        $this->assertSame($this->plain($api['records']), $rows['required']);
        $this->assertSame($this->plain($api['alternatives']), $rows['alternatives']);
        $this->assertNotSame([], $rows['required']);

        foreach ([...$rows['required'], ...$rows['alternatives']] as $row) {
            $this->assertSame(['type', 'name', 'value'], array_keys($row));
            $this->assertNotSame('', $row['type']);
            $this->assertNotSame('', $row['name']);
            $this->assertNotSame('', $row['value']);
        }
    }

    /** An apex says so, because an apex cannot take a CNAME and the page explains what to do instead. */
    public function test_an_apex_is_marked_as_one(): void
    {
        $domain = $this->add('rows-'.bin2hex(random_bytes(3)).'.com');
        $rows = DnsRecordRows::of($domain);
        $api = Presenter::dns($domain);

        $this->assertTrue($api['is_apex']);
        $this->assertTrue($rows['apex']);
        $this->assertSame($this->plain($api['records']), $rows['required']);
        $this->assertSame($this->plain($api['alternatives']), $rows['alternatives']);
    }

    private function add(string $host): Domain
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);

        try {
            return app(Domains::class)->add($this->organisation->id, $host);
        } finally {
            $context->forget();
        }
    }

    /**
     * The API's records as the three fields a person copies.
     *
     * @return list<array{type: string, name: string, value: string}>
     */
    private function plain(mixed $records): array
    {
        $this->assertIsArray($records);
        $rows = [];

        foreach ($records as $record) {
            $this->assertIsArray($record);
            $rows[] = ['type' => (string) $record['type'], 'name' => (string) $record['name'], 'value' => (string) $record['value']];
        }

        return $rows;
    }
}
