<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.9's knowledge sections (§10.10).
 *
 * > "`knowledge_sections` — §8.24.9's Markdown, keyed `(build_id,
 * > build_generation, path, anchor)` as `search_documents` is, with position,
 * > titles, source (`html`, `material`, `sphinx`, `openapi`), extractor version
 * > and the count of code points removed. Kept off the FULLTEXT table so that
 * > table stays the size §8.16 measured, and swept with its build's search
 * > documents."
 *
 * 🛑 No foreign key to `builds`, for the reason `search_documents` has none:
 * a cascade would turn one artifact reap into an unbatched delete of a whole
 * build's sections inside somebody else's transaction. `SearchRetention`
 * sweeps both tables by (build, generation), in batches.
 *
 * 🛑 §8.24.6: this table is where knowledge text comes from, and the only
 * place. The MCP namespace and the `/_/md/` controller read it; neither reads
 * the artifact store at request time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_sections', function (Blueprint $table): void {
            $table->uuidKey();

            // §8.16.5's key, shared with `search_documents`: build-relative,
            // never a URL, so a reused build's sections serve every mount.
            $table->binary('build_id', 16, true);
            $table->unsignedBigInteger('build_generation');
            $table->char('language', 5)->default('en');

            $table->string('path', 512);
            $table->binary('path_hash', 20, true)->storedAs('UNHEX(SHA1(path))');
            $table->string('anchor', 190)->nullable();
            $table->binary('anchor_hash', 20, true)->storedAs("UNHEX(SHA1(COALESCE(anchor, '')))");

            $table->string('title', 512)->default('');
            $table->string('heading_path', 1024)->default('');
            $table->string('page_title', 512)->default('');

            // §8.24.9: at most 256 KiB per page, so a section fits MEDIUMTEXT.
            $table->mediumText('markdown');

            $table->unsignedInteger('position')->default(0);
            $table->enum('source', ['html', 'material', 'sphinx', 'openapi']);
            $table->unsignedSmallInteger('extractor_version');

            // §8.24.9's removals; `flagged` > 0 is the hidden-text flag.
            $table->unsignedInteger('removed_code_points')->default(0);
            $table->unsignedInteger('flagged_code_points')->default(0);

            $table->datetime('created_at', 3)->nullable();

            $table->unique(
                ['build_id', 'build_generation', 'path_hash', 'anchor_hash'],
                'knowledge_sections_section_unique',
            );
        });

        DataClassification::annotate('knowledge_sections', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['build_id', 'operational', 'not_applicable', 'builds', '🛑 §8.16.5: keyed to the build, never to a URL'],
            ['build_generation', 'operational', 'not_applicable', null, "§8.16.7's generation, swept with search_documents"],
            ['language', 'operational', 'not_applicable', null, "the version's content language"],
            ['path', 'content', 'content', 'artifact', '§8.16.5: relative to the build'],
            ['path_hash', 'derived', 'not_applicable', null, '§9.1.5 companion hash'],
            ['anchor', 'content', 'content', 'artifact', "the heading's own id; NULL before the first heading"],
            ['anchor_hash', 'derived', 'not_applicable', null, 'makes the unique index total, as on search_documents'],
            ['title', 'content', 'content', 'artifact', "the section's heading"],
            ['heading_path', 'content', 'content', 'artifact', 'the ancestor headings'],
            ['page_title', 'content', 'content', 'artifact', "the page's own title, for citations"],
            ['markdown', 'content', 'content', 'artifact', '§8.24.9: invisible code points already removed'],
            ['position', 'derived', 'not_applicable', null, 'document order within the page'],
            ['source', 'operational', 'not_applicable', null, 'html, material, sphinx or openapi'],
            ['extractor_version', 'operational', 'not_applicable', null, 'which extractor wrote it'],
            ['removed_code_points', 'operational', 'not_applicable', null, '§8.24.9: every invisible code point removed'],
            ['flagged_code_points', 'operational', 'not_applicable', null, '§8.24.9: tags, bidi controls, selector runs'],
            ['created_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('knowledge_sections');

        Schema::dropIfExists('knowledge_sections');
    }
};
