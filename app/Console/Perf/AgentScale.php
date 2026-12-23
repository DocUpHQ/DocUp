<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Perf;

use App\Artifacts\Publisher;
use App\Artifacts\TarArchiveWriter;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Mcp\ToolDefinitions;
use App\Models\Organisation;
use App\Models\ProjectVersion;
use App\Projects\Projects;
use App\Search\Indexer;
use App\Support\SecretToken;
use App\Support\Uuid;
use App\Versions\DefaultVersionPointer;
use Illuminate\Support\Facades\DB;

/**
 * The part of §9.2's seed that agents need: what they may read, the
 * connections they hold, and one page of the size `fetch` is budgeted at.
 *
 * - One seeded organisation exposes its 25 public projects, §8.24.5's most
 *   for one search, each indexed on the three channels §8.16.9 allows.
 * - 100,000 live connections, each with its access and refresh token, so the
 *   token check looks one up among as many as §9.2 names.
 * - One 32 KiB page, published by the real `Publisher` and indexed by the
 *   real `Indexer`, because `fetch` reads the build's file list and its
 *   knowledge section and a hand-written row would skip one of them.
 */
final readonly class AgentScale
{
    /** The AI application every seeded connection belongs to. `.invalid` never resolves (RFC 2606). */
    public const string CLIENT = 'https://agent.perfseed.example.invalid/client.json';

    /** Live connections, §9.2's figure for the token check. */
    public const int GRANTS = 100_000;

    /** The channels §8.16.9 indexes: default, stable and latest. */
    public const int CHANNELS = 3;

    /**
     * The organisation holding the measured page. Kept by `--fresh`: a
     * published project is more rows than a seed should learn to delete, and
     * the page never differs.
     */
    public const string PAGE_ORGANISATION = 'perf-agent-page';

    /** The page's address within its version. */
    public const string PAGE = 'reference.html';

    /** How many people hold the seeded connections between them. */
    private const int READERS = 1_000;

    /** Rows in one insert. */
    private const int CHUNK = 1_000;

    /**
     * @param  OrganisationContext  $context  §8.2.1's tenancy, declared for the page's own organisation
     * @param  Projects  $projects  creates the page's project, as every project is
     * @param  DefaultVersionPointer  $defaultVersion  points it at its one version
     * @param  Publisher  $publisher  publishes the page
     * @param  Indexer  $indexer  indexes it
     */
    public function __construct(
        private OrganisationContext $context,
        private Projects $projects,
        private DefaultVersionPointer $defaultVersion,
        private Publisher $publisher,
        private Indexer $indexer,
    ) {}

    /**
     * Let agents read an organisation's public projects, each from a
     * canonical address, which is where §8.24.5 cites a page.
     *
     * @param  string  $organisation  raw 16-byte key
     * @return int how many projects agents may now read there
     */
    public function expose(string $organisation): int
    {
        DB::table('organisations')->where('id', $organisation)->update(['agent_access' => 'opt_in', 'agent_client_policy' => 'any']);
        $projects = DB::table('projects')->where('organisation_id', $organisation)->where('visibility', 'public')->pluck('id')->all();
        DB::table('projects')->whereIn('id', $projects)->update(['agent_exposure' => 'exposed']);

        foreach ($projects as $project) {
            // One canonical mount per project, as every real project has.
            $mount = DB::table('domain_mounts')->where('project_id', $project)->where('path_prefix', '')->orderBy('id')->value('id');
            DB::table('domain_mounts')->where('id', $mount)->update(['mode' => 'canonical']);
        }

        return count($projects);
    }

    /**
     * Open {@see self::GRANTS} connections, written as `Grants` writes them.
     *
     * The secrets are random and thrown away: nobody can use these, and the
     * measurement opens its own through the real `Grants`.
     *
     * @param  string  $organisation  raw 16-byte key
     * @param  string  $marker  the prefix that `--fresh` removes people by
     */
    public function connect(string $organisation, string $marker, int $grants = self::GRANTS): void
    {
        $now = now();
        $people = [];

        for ($i = 0; $i < self::READERS; $i++) {
            $people[] = [
                'id' => Uuid::v7(),
                'name' => 'Perf Seed Reader '.$i,
                'email' => $marker.$i.'@example.invalid',
                // No password hash matches this, so nobody signs in as them.
                'password' => '!',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('users')->insert($people);
        $slug = (string) DB::table('organisations')->where('id', $organisation)->value('slug');
        $resource = 'https://perfseed.example.invalid/mcp/'.$slug;

        for ($written = 0; $written < $grants; $written += self::CHUNK) {
            $rows = [];
            $tokens = [];

            for ($i = 0, $n = min(self::CHUNK, $grants - $written); $i < $n; $i++) {
                $grant = Uuid::v7();
                $rows[] = [
                    'id' => $grant,
                    'organisation_id' => $organisation,
                    'client' => self::CLIENT,
                    'resource' => $resource,
                    'user_id' => $people[($written + $i) % self::READERS]['id'],
                    'expires_at' => $now->copy()->addDays(30),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                foreach (['access' => $now->copy()->addHour(), 'refresh' => $now->copy()->addDays(30)] as $kind => $expires) {
                    $hash = SecretToken::hash(SecretToken::generate());
                    $tokens[] = [
                        'id' => Uuid::v7(),
                        'grant_id' => $grant,
                        'organisation_id' => $organisation,
                        'kind' => $kind,
                        'secret_hash_prefix' => substr($hash, 0, 12),
                        'secret_hash' => $hash,
                        'expires_at' => $expires,
                        'created_at' => $now,
                    ];
                }
            }

            DB::table('oauth_grants')->insert($rows);
            DB::table('oauth_tokens')->insert($tokens);
        }
    }

    /** Publish and index the measured page, once per database. */
    public function publishPage(): void
    {
        if (DB::table('organisations')->where('slug', self::PAGE_ORGANISATION)->exists()) {
            return;
        }

        // All of it or none: a half-made page would be found next time and kept.
        DB::transaction($this->makePage(...));
    }

    private function makePage(): void
    {
        $this->context->spanAllOrganisations();
        $organisation = Organisation::query()->create(['name' => 'Perf Agent Page', 'slug' => self::PAGE_ORGANISATION]);
        $organisation->forceFill(['agent_access' => 'opt_in', 'agent_client_policy' => 'any'])->save();
        $this->context->for($organisation->id);
        // Mounted on its own host below: a default subdomain would take the canonical mode from it.
        $project = $this->projects->create($organisation->id, self::PAGE_ORGANISATION, 'Perf Agent Page', visibility: AccessLevel::Public, defaultSubdomain: false);
        $project->forceFill(['agent_exposure' => 'exposed'])->save();
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'listed' => true,
            'active' => true,
        ])->save();

        $domain = Uuid::v7();
        $now = now();
        DB::table('domains')->insert([
            'id' => $domain, 'organisation_id' => $organisation->id, 'host' => self::PAGE_ORGANISATION.'.example.invalid',
            'kind' => 'custom', 'state' => 'active', 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'domain_id' => $domain, 'project_id' => $project->id,
            'path_prefix' => '', 'mode' => 'canonical', 'mount_exposure' => 'inherit', 'position' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);

        // A directory only this process can open, so nobody can put a link where the archive goes.
        $directory = sys_get_temp_dir().'/perf-page-'.bin2hex(random_bytes(16));
        mkdir($directory, 0700);
        $archive = $directory.'/page.tar.gz';

        try {
            TarArchiveWriter::write($archive, ['html/index.html' => '<html><body><main><h1>Home</h1></main></body></html>', 'html/'.self::PAGE => self::page()]);
            $this->publisher->publishUpload($version, $archive);
        } finally {
            if (is_file($archive)) {
                unlink($archive);
            }

            rmdir($directory);
        }

        $this->defaultVersion->set($project->refresh(), $version->refresh());
        $project->forceFill(['resolved_latest_version_id' => $version->id])->save();
        $this->indexer->indexProject($project->refresh());
        $this->context->forget();
    }

    /**
     * Forget a previous seed's connections and the people who held them.
     *
     * @param  list<string>  $organisations  raw 16-byte keys
     */
    public function remove(array $organisations, string $marker): void
    {
        DB::table('oauth_tokens')->whereIn('organisation_id', $organisations)->delete();
        DB::table('oauth_grants')->whereIn('organisation_id', $organisations)->delete();
        DB::table('users')->where('email', 'like', $marker.'%@example.invalid')->delete();
    }

    /** A page of several sections whose Markdown is just over one `fetch` answer. */
    private static function page(): string
    {
        $body = '<h1 id="reference">Reference</h1>';

        for ($section = 0, $bytes = 0; $bytes <= ToolDefinitions::FETCH_BYTES; $section++) {
            $text = str_repeat('Setting '.$section.' changes how the service starts, and takes effect when it restarts. ', 25);
            $body .= '<h2 id="setting-'.$section.'">Setting '.$section.'</h2><p>'.$text.'</p>';
            $bytes += strlen($text);
        }

        return '<html><head><title>Reference</title></head><body><main>'.$body.'</main></body></html>';
    }
}
