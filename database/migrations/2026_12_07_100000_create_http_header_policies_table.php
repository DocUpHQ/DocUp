<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Domains\HeaderAllowlist;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.10.22's per-domain response headers, named `http_header_policies` by §10.5.
 *
 * 🛑 The table §10.5 names and nothing created. Phase 18 built both halves of
 * §8.10.22's *allowlist* — {@see HeaderAllowlist} and
 * `deploy/header-allowlist.conf`, compared byte for byte by a test — and
 * neither half had anything to permit: `HeaderAllowlist::permits()` had no
 * caller in the application, and `DomainRejection`'s case for a header outside
 * the allowlist was unreachable. §8.19.1 names header policies as an API
 * family, which is what makes this phase the one that discovers it, and
 * matches a rule this phase has already had to write down: a rule nothing
 * could violate because nothing could write the row has its first real test in
 * the endpoint that can.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('http_header_policies', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('domain_id');

            /*
             * 🛑 Stored lowercase, because HTTP field names are
             * case-insensitive and the allowlist is a lowercase list. A table
             * that held `X-Frame-Options` and `x-frame-options` as two rows
             * would be two policies for one header with the edge choosing
             * between them — §8.9.8's own argument about duplicate
             * `Cache-Control` headers, one layer up.
             *
             * 64 is generous against the allowlist's longest member
             * (`content-security-policy-report-only`, 35) and far below any
             * field-name length a server will accept.
             */
            $table->string('name', 64);

            /*
             * A Content-Security-Policy with per-host source lists is the
             * longest value this table will hold and routinely exceeds 1 KB.
             * 2048 is the column; the application caps it lower and says why,
             * because a width is not a reason.
             */
            $table->string('value', 2048);

            /*
             * Disabled rather than deleted, for `redirect_rules`' reason: the
             * common operation is "turn this off and see whether the embed
             * starts working again", and a CSP an operator had to retype from
             * memory is a CSP they will loosen.
             */
            $table->boolean('enabled')->default(true);

            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            /*
             * 🛑 One value per header per domain. Two rows for one field name
             * is the duplicate-header failure this table exists downstream of:
             * two `Content-Security-Policy` headers are not a union, they are
             * an intersection in some browsers and a first-wins in others, so
             * the policy an operator reads back is not the policy enforced.
             */
            $table->unique(['domain_id', 'name'], 'http_header_policies_domain_name_unique');

            /*
             * The serving-path read, when §8.10.22's emission half lands: every
             * enabled policy for one domain, from one index.
             */
            $table->index(['domain_id', 'enabled'], 'http_header_policies_emission_index');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('domain_id')->references('id')->on('domains')->cascadeOnDelete();
        });

        DataClassification::annotate('http_header_policies', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['domain_id', 'operational', 'not_applicable', null, '§8.10.22 is per-domain'],
            ['name', 'operational', 'not_applicable', null, '🛑 §8.10.22 allowlist member, lowercase'],
            ['value', 'content', 'content', null, "the operator's own header value"],
            ['enabled', 'operational', 'not_applicable', null, null],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('http_header_policies');
    }
};
