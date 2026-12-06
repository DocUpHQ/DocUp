<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Analytics\AnalyticsContract;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §10.7's `page_views`, `search_queries`, `page_feedback` and `broken_links`,
 * plus the daily salt that keys the first three.
 *
 * ## 🛑 The shape the requirement forces, and the two it forbids
 *
 * §8.17.3: "Storage MUST be daily rollups only, **keyed by a daily-rotating
 * salted visitor hash**, with **no IP, user-agent or cookie column present in
 * the schema**, asserted by a schema test."
 *
 * That single sentence rules out both of the obvious designs.
 *
 * It rules out a **hit table** — one row per request — because that is not a
 * rollup, and because a request-level row with a timestamp is a behavioural
 * trail whether or not the identifier is hashed.
 *
 * And it rules out a **counter table** — one row per (day, path) with `views`
 * and `uniques` — because nothing can count uniques without remembering who it
 * has already seen, so the "uniques" column would either be a lie or be backed
 * by a visitor list stored somewhere this schema does not admit.
 *
 * What is left is the one shape the requirement actually describes: the visitor
 * hash is **part of the key**. One row per (day, project, domain, path,
 * visitor) carrying a view count. A reader who opens the same page forty times
 * in a day is one row with `views = 40`; unique visitors is
 * `COUNT(DISTINCT visitor_hash)`; total views is `SUM(views)`. Both figures are
 * derivable and neither needs a second table.
 *
 * ## 🛑 Why the salt is a table and not a Valkey key
 *
 * Valkey is mandatory (§11.1) and a 48-hour TTL would rotate and destroy the
 * salt with no job to write. It was rejected for a reason that is about the
 * figure rather than the privacy: an eviction under memory pressure loses the
 * current day's salt mid-day, the next request mints a new one, and every
 * visitor already counted that day is counted a second time. The operator reads
 * a unique-visitor number that silently doubled, with nothing in any log saying
 * so. A row in InnoDB does not evict.
 *
 * The honest cost is written down rather than argued away: a database row lands
 * in backups beside the hashes it keys, so a backup taken within the rotation
 * window can re-link that day's visitors. §8.22.9 has already decided this —
 * "Backups are 'beyond use' per ICO guidance, with the rotation window as the
 * effective latency" — and that clause is the reason this is acceptable, not an
 * excuse found afterwards.
 *
 * ## 🛑 Destroyed, not archived
 *
 * §8.17.3: "the rotated salt MUST be **destroyed, not archived** — otherwise
 * the personal data you claimed to have discarded is still there."
 *
 * So there is no `deleted_at` on `analytics_salts`, no `superseded` state and no
 * history table. Rotation is a `DELETE`. A soft delete here would satisfy every
 * test that checks "yesterday's salt is not in use" while leaving the bytes that
 * re-identify ninety days of readers one `WHERE` clause away.
 *
 * ## 🛑 No `organisation_id` on any of the four
 *
 * Each carries `project_id` with a cascading foreign key, and the tenant is
 * reached through the project — the same decision §8.16.11 records for the
 * search tables, for a different reason. Here it is that §8.17.8 rolls up "per
 * project, with a per-domain breakdown dimension", so the project is the grain
 * and a denormalised tenant column would be a second answer to a question the
 * project row already answers.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * One row per UTC day, holding the secret that keys that day's visitor
         * hashes.
         *
         * 🛑 Deliberately NOT `tokenHash()`. §9.1.4's rule — "tokens are CSPRNG
         * bytes stored as a SHA-256 hash, never UUIDv7" — is about values that
         * arrive from outside and are *compared*. This value never arrives and
         * is never compared: it is a key, used to compute an HMAC, and a hash
         * of it would be useless for that. It is CSPRNG, which is the half of
         * §9.1.4 that does apply, and it is 🛑 never emitted anywhere a request
         * can reach.
         */
        Schema::create('analytics_salts', function (Blueprint $table): void {
            $table->uuidKey();

            /*
             * 🛑 §8.17.4: "The analytics day boundary MUST be **UTC**". A DATE
             * column with no time and no zone, and the rotation job reads
             * `now()->utc()`. The documentation states that changing the
             * boundary later breaks historical comparability, which is why
             * there is no setting here to change it with.
             */
            $table->date('day')->unique();

            /*
             * 32 CSPRNG bytes. VARBINARY rather than BINARY so the length is
             * the value's own rather than padded, and `random_bytes(32)` is
             * what §9.1.4 means by CSPRNG.
             */
            $table->binary('salt', 32);

            /*
             * Created only. 🛑 No `updated_at`: a salt that was updated would
             * be a salt that re-keyed a day already counted, splitting that
             * day's visitors across two hash spaces. The unique index on `day`
             * and the absence of an update path are the same guarantee stated
             * twice.
             */
            $table->timestamp('created_at')->nullable();
        });

        /*
         * §8.17.3's daily rollup. One row per (day, project, domain, path,
         * visitor).
         */
        Schema::create('page_views', function (Blueprint $table): void {
            $table->uuidKey();

            /*
             * §8.17.8's grain. Cascading, because analytics about a project
             * that no longer exists is a figure nobody can interpret and a
             * personal-data retention nobody authorised.
             */
            $table->uuidForeign('project_id');
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();

            /*
             * 🛑 §8.17.8's "per-domain breakdown dimension, so N domains
             * serving the same content produce one comprehensible figure".
             *
             * NOT NULL, and that is a uniqueness decision rather than a
             * modelling one: MySQL permits unlimited NULLs in a unique index,
             * so a nullable domain would let two rows for the same visitor,
             * path and day both insert and double the view count. Every page
             * view arrives on a host that resolved to a domain row, so the
             * value is always known.
             *
             * The cascade's cost is stated: deleting a domain deletes its share
             * of the project's history. The alternative is a dangling id the
             * admin UI cannot label, which is worse for the one thing this
             * dimension exists to do.
             */
            $table->uuidForeign('domain_id');
            $table->foreign('domain_id')->references('id')->on('domains')->cascadeOnDelete();

            /* 🛑 §8.17.4's UTC day. See `analytics_salts.day`. */
            $table->date('day');

            /*
             * The document path as the resolver canonicalised it, relative to
             * the host — `/en/latest/guide/` and never an absolute URL. The
             * same discipline §8.16.5 applies to a search document's path, for
             * a different reason: a stored absolute URL would make the same
             * page under two domains two different pages, which is precisely
             * the comprehensible-figure problem §8.17.8 names.
             */
            $table->string('path', AnalyticsContract::PATH_BYTES);
            $table->binary('path_hash', 20, true)->storedAs('UNHEX(SHA1(path))');

            /*
             * 🛑 §8.17.3's "daily-rotating salted visitor hash", and the only
             * identifier in this schema.
             *
             * `HMAC-SHA256(day_salt, truncated_ip)`, computed in memory, with
             * neither input ever written — which is what makes the schema test
             * in `tests/Feature/Analytics` able to assert that no IP,
             * user-agent or cookie column exists anywhere in this schema. The
             * truncated address is the **only** input, and
             * `App\Analytics\VisitorHash` records why the obvious second one
             * (a user-agent family) is deliberately absent.
             *
             * 32 bytes because that is SHA-256's output; truncating it would
             * raise the collision rate, and a collision here merges two readers
             * into one.
             */
            $table->binary('visitor_hash', 32, true);

            /*
             * 🛑 The rollup. §8.17.3's "daily rollups only" lives in this
             * column: a second view by the same visitor of the same page on the
             * same day increments it rather than inserting a row, so there is
             * no per-request trail to reconstruct an order of visits from.
             */
            $table->unsignedInteger('views')->default(1);

            /*
             * 🛑 Written at MIDNIGHT UTC of the row's day, never at the moment
             * of the request - see {@see \App\Analytics\AnalyticsRecorder::stamp()}.
             *
             * The claim three lines up was false while these held request
             * times. The row is keyed by (day, project, path, visitor), so
             * `created_at` was when that visitor first opened that page and
             * `updated_at` when they last did; comparing the pair across one
             * visitor's rows for a day orders their visits to the minute. The
             * trail the counter removed from the rows was still there in the
             * metadata beside them.
             */
            $table->timestamps();

            /*
             * The rollup key. `day` leads because the purge (§20.3, 90 days)
             * deletes by day and because every report is bounded by a date
             * range, and the upsert that increments `views` matches on the whole
             * tuple.
             */
            $table->unique(['day', 'project_id', 'domain_id', 'path_hash', 'visitor_hash'], 'page_views_rollup_unique');

            /* The admin UI's own read: one project, one date range. */
            $table->index(['project_id', 'day']);
        });

        /*
         * §8.17.5's search queries. The same rollup shape as `page_views`, for
         * the same reason — k-anonymity is `COUNT(DISTINCT visitor_hash)`, and
         * a counter table could not compute it.
         */
        Schema::create('search_queries', function (Blueprint $table): void {
            $table->uuidKey();

            $table->uuidForeign('project_id');
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();

            $table->date('day');

            /*
             * 🛑 §8.17.5: "query redaction **before** storage".
             *
             * This column holds the output of `App\Analytics\QueryRedactor`,
             * never what the reader typed. The ordering is the whole of the
             * protection: redaction applied on display would mean the raw query
             * was already on disk, already in a backup, and already in the
             * binlog — and §17's Phase 30 note records why that window is the
             * thing being avoided, because reader queries carry product names,
             * customer names and occasionally a credential typed into the wrong
             * box.
             *
             * 255 rather than 512: a query longer than that is not a query, and
             * the redactor truncates. A short column is also a small blast
             * radius for the thing it is holding.
             */
            $table->string('query', 255);
            $table->binary('query_hash', 20, true)->storedAs('UNHEX(SHA1(query))');

            /* §8.17.3's hash, as on `page_views`. */
            $table->binary('visitor_hash', 32, true);

            $table->unsignedInteger('searches')->default(1);

            /*
             * The result count the most recent occurrence saw.
             *
             * A query that returns nothing is the single most actionable
             * documentation signal there is, and it is in the same class as the
             * two §8.17.7 names explicitly — "documentation-quality signals".
             * The most recent count rather than a history: a running list would
             * reintroduce the per-request trail the rollup shape exists to
             * avoid, for a figure nobody reports.
             */
            $table->unsignedInteger('results_found')->default(0);

            /*
             * 🛑 How many of those searches found nothing - a counter, not a
             * flag derived from `results_found`.
             *
             * The first version had no such column and the report computed
             * `SUM(CASE WHEN results_found = 0 THEN searches END)`. That is
             * wrong on the row this table is shaped to produce: one visitor who
             * searches the same thing twice in a day is ONE row with
             * `searches = 2` and `results_found` holding only the later
             * outcome. If the first search found nothing and the second found
             * something, the CASE scored zero unsuccessful searches; in the
             * other order it scored two. Either way the §8.17.5 signal an
             * operator acts on - which questions the documentation fails to
             * answer - was derived from the wrong number.
             *
             * `results_found` stays, because "what the latest search returned"
             * is a different and still useful figure. It is simply not a count
             * of anything.
             */
            $table->unsignedInteger('zero_result_searches')->default(0);

            $table->timestamps();

            $table->unique(['day', 'project_id', 'query_hash', 'visitor_hash'], 'search_queries_rollup_unique');
            $table->index(['project_id', 'day']);
        });

        /*
         * §8.17.7's "was this page helpful".
         */
        Schema::create('page_feedback', function (Blueprint $table): void {
            $table->uuidKey();

            $table->uuidForeign('project_id');
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();

            $table->date('day');

            $table->string('path', AnalyticsContract::PATH_BYTES);
            $table->binary('path_hash', 20, true)->storedAs('UNHEX(SHA1(path))');

            $table->binary('visitor_hash', 32, true);

            /*
             * 🛑 A boolean, and there is no free-text column beside it.
             *
             * §8.17.7 asks for "was this page helpful" feedback, and a comment
             * box is the obvious next field. It is deliberately absent: a
             * free-text field on an unauthenticated endpoint is a channel for
             * personal data — the reader's own, or a third party's — into a
             * table this migration classifies as pseudonymous, with no
             * redaction machinery in front of it and no moderation queue
             * behind it. §8.17.5's redactor exists for search queries because
             * search queries are unavoidable; a comment box is avoidable, so it
             * is avoided.
             */
            $table->boolean('helpful');

            $table->timestamps();

            /*
             * One answer per visitor, per page, per day — a reader who changes
             * their mind updates the row rather than adding a vote, which is
             * what keeps the ratio meaningful without storing a vote history.
             */
            $table->unique(['day', 'project_id', 'path_hash', 'visitor_hash'], 'page_feedback_rollup_unique');
            $table->index(['project_id', 'day']);
        });

        /*
         * §8.17.7's "404 and `Referer` broken-link reports".
         */
        Schema::create('broken_links', function (Blueprint $table): void {
            $table->uuidKey();

            $table->uuidForeign('project_id');
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();

            $table->date('day');

            /* The path that 404'd, canonicalised as `page_views.path` is. */
            $table->string('path', AnalyticsContract::PATH_BYTES);
            $table->binary('path_hash', 20, true)->storedAs('UNHEX(SHA1(path))');

            /*
             * 🛑 The referring URL with its query string and fragment stripped
             * at write, by `App\Analytics\RefererTrimmer`.
             *
             * A `Referer` is third-party content rather than the visitor's
             * identity, which is why it may be stored at all — but a referring
             * URL's *query string* carries session identifiers, search terms
             * and single-use links routinely, and none of that is needed to
             * answer the only question this table exists to answer: which page
             * links to a document that is not there. Origin and path answer it.
             *
             * Nullable because a 404 reached by typing a URL has no referrer,
             * and that row is still worth having: a broken link in somebody's
             * bookmark or in a published book is a broken link.
             */
            $table->string('referer', 512)->nullable();
            $table->binary('referer_hash', 20, true)->storedAs("UNHEX(SHA1(COALESCE(referer, '')))");

            /*
             * 🛑 No `visitor_hash` on this table, and its absence is the
             * design.
             *
             * A broken link is a property of the link, not of who followed it,
             * and `hits` needs no visitor identity to be useful. So this table
             * holds no identifier at all — which also means it is the one of
             * the four that can be captured without the privacy posture the
             * other three need, and `projects.broken_link_reports_enabled` is
             * therefore a separate switch from `projects.analytics_enabled`.
             *
             * The cost: one reader refreshing a 404 forty times registers forty
             * hits. Accepted, because this is a quality signal and not a
             * traffic figure, and inflating it misleads nobody about a person.
             */
            $table->unsignedInteger('hits')->default(1);

            $table->timestamps();

            $table->unique(['day', 'project_id', 'path_hash', 'referer_hash'], 'broken_links_rollup_unique');
            $table->index(['project_id', 'day']);
        });

        /*
         * 🛑 Both default FALSE, which is exit criterion 3 — "Analytics is off
         * on a fresh install" — expressed where a fresh install reads it.
         *
         * §8.17.1's reason is not squeamishness: "EDPB Guidelines 2/2023 v2.0
         * place cookieless and IP-derived designs inside ePrivacy Article 5(3)
         * … **'Cookieless means consent-free' MUST NOT be written into this
         * product.**" A default of true would be that sentence written into the
         * product in the only place it really counts.
         */
        Schema::table('projects', function (Blueprint $table): void {
            $table->boolean('analytics_enabled')->default(false);
            $table->boolean('broken_link_reports_enabled')->default(false);
        });

        DataClassification::annotate('analytics_salts', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['day', 'operational', 'not_applicable', 'analytics_salt', "🛑 §8.17.4's UTC day"],
            ['salt', 'secret', 'not_applicable', 'analytics_salt', '🛑 §8.17.3: CSPRNG, destroyed not archived at 24 hours (§20.3)'],
            ['created_at', 'operational', 'not_applicable', 'analytics_salt', null],
        ]);

        DataClassification::annotate('page_views', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['project_id', 'operational', 'not_applicable', 'analytics_rollup', "§8.17.8's rollup grain"],
            ['domain_id', 'operational', 'not_applicable', 'analytics_rollup', "§8.17.8's per-domain breakdown dimension"],
            ['day', 'operational', 'not_applicable', 'analytics_rollup', "🛑 §8.17.4's UTC day boundary"],
            ['path', 'content', 'content', 'analytics_rollup', 'the document path, relative to the host'],
            ['path_hash', 'derived', 'not_applicable', 'analytics_rollup', '§9.1.5 companion hash'],
            ['visitor_hash', 'pseudonymous', 'not_applicable', 'analytics_rollup', '🛑 §8.17.3 HMAC(daily salt, truncated IP); §8.22.9 makes reader erasure impossible by design'],
            ['views', 'derived', 'not_applicable', 'analytics_rollup', "🛑 §8.17.3's rollup counter — no per-request row exists"],
            ['created_at', 'operational', 'not_applicable', 'analytics_rollup', null],
            ['updated_at', 'operational', 'not_applicable', 'analytics_rollup', null],
        ]);

        DataClassification::annotate('search_queries', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['project_id', 'operational', 'not_applicable', 'search_queries', "§8.17.8's rollup grain"],
            ['day', 'operational', 'not_applicable', 'search_queries', "🛑 §8.17.4's UTC day boundary"],
            ['query', 'pseudonymous', 'not_applicable', 'search_queries', '🛑 §8.17.5: redacted before storage, never as typed'],
            ['query_hash', 'derived', 'not_applicable', 'search_queries', '§9.1.5 companion hash, over the redacted value'],
            ['visitor_hash', 'pseudonymous', 'not_applicable', 'search_queries', "🛑 §8.17.3's daily hash; the k-anonymity count is over this column"],
            ['searches', 'derived', 'not_applicable', 'search_queries', 'rollup counter'],
            ['results_found', 'derived', 'not_applicable', 'search_queries', 'most recent result count, not a count of anything'],
            ['zero_result_searches', 'derived', 'not_applicable', 'search_queries', "§8.17.5's signal: how many of those searches found nothing"],
            ['created_at', 'operational', 'not_applicable', 'search_queries', null],
            ['updated_at', 'operational', 'not_applicable', 'search_queries', null],
        ]);

        DataClassification::annotate('page_feedback', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['project_id', 'operational', 'not_applicable', 'analytics_rollup', "§8.17.7's grain"],
            ['day', 'operational', 'not_applicable', 'analytics_rollup', "🛑 §8.17.4's UTC day boundary"],
            ['path', 'content', 'content', 'analytics_rollup', 'the document the feedback is about'],
            ['path_hash', 'derived', 'not_applicable', 'analytics_rollup', '§9.1.5 companion hash'],
            ['visitor_hash', 'pseudonymous', 'not_applicable', 'analytics_rollup', "🛑 §8.17.3's daily hash; one answer per visitor per page per day"],
            ['helpful', 'derived', 'not_applicable', 'analytics_rollup', '🛑 a boolean; there is deliberately no free-text column'],
            ['created_at', 'operational', 'not_applicable', 'analytics_rollup', null],
            ['updated_at', 'operational', 'not_applicable', 'analytics_rollup', null],
        ]);

        DataClassification::annotate('broken_links', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['project_id', 'operational', 'not_applicable', 'analytics_rollup', "§8.17.7's grain"],
            ['day', 'operational', 'not_applicable', 'analytics_rollup', "🛑 §8.17.4's UTC day boundary"],
            ['path', 'content', 'content', 'analytics_rollup', 'the path that 404\'d'],
            ['path_hash', 'derived', 'not_applicable', 'analytics_rollup', '§9.1.5 companion hash'],
            ['referer', 'pseudonymous', 'not_applicable', 'analytics_rollup', '🛑 §8.17.7: origin and path only — query string and fragment stripped at write'],
            ['referer_hash', 'derived', 'not_applicable', 'analytics_rollup', '§9.1.5 companion hash, total over NULL'],
            ['hits', 'derived', 'not_applicable', 'analytics_rollup', '🛑 no visitor_hash on this table, so a refresh inflates this'],
            ['created_at', 'operational', 'not_applicable', 'analytics_rollup', null],
            ['updated_at', 'operational', 'not_applicable', 'analytics_rollup', null],
        ]);

        DataClassification::annotate('projects', [
            ['analytics_enabled', 'operational', 'not_applicable', null, '🛑 §8.17.1: off by default; exit criterion 3'],
            ['broken_link_reports_enabled', 'operational', 'not_applicable', null, '§8.17.7: separate switch, because that table holds no identifier'],
        ]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn(['analytics_enabled', 'broken_link_reports_enabled']);
        });

        /*
         * 🛑 The project columns' annotations are forgotten by name, not by
         * table. `DataClassification::forget()` without a column list deletes
         * every annotation for `projects` — including the forty-odd an earlier
         * migration wrote — and `docup:classify --check` would then fail on
         * columns this migration never touched.
         */
        DataClassification::forget('projects', ['analytics_enabled', 'broken_link_reports_enabled']);

        foreach (['broken_links', 'page_feedback', 'search_queries', 'page_views', 'analytics_salts'] as $table) {
            Schema::dropIfExists($table);
            DataClassification::forget($table);
        }
    }
};
