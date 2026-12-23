<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\ReaderCredentials;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Domains\DefaultSubdomain;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * `docup:share-links:issue` — issue a share link, or with `--reader-token` a
 * reader token, against one of the project's bindings (§8.12.16; RM-22).
 *
 * 🛑 **The secret is printed once.** Only its hash is stored; a lost link is
 * revoked and issued again. A share link needs an expiry (§8.12.16), and
 * `--password` reads the link's password from standard input, never from the
 * command line.
 */
final class ShareLinkIssueCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:share-links:issue
        {project : The project, as its UUID, organisation/project or slug}
        {binding : The UUID of the shared_link or reader_token binding}
        {label : What the link is for, and who has it}
        {--reader-token : Issue a reader token instead of a share link}
        {--for-agents : Let AI agents present the reader token at the MCP endpoint (SPEC 8.24.8)}
        {--expires= : When it stops working (any date PHP understands; a share link needs one)}
        {--max-uses= : How many times a share link may be opened}
        {--only-version=* : Only these version slugs (--version is the console\'s own)}
        {--path=* : Only these path prefixes}
        {--password : Also require a password, read from standard input}
        {--as= : The e-mail of the operator to record as the actor}
        {--json : Machine-readable output}';

    protected $description = 'Issue a share link or reader token, printing its secret once';

    /** Issue a share link or reader token, printing its secret once (§8.12.16). */
    public function handle(ReaderCredentials $credentials, DefaultSubdomain $subdomains, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));
        $actor = $this->actorId($this->option('as'));
        $binding = Uuid::tryToBytes((string) $this->argument('binding'));

        if ($project === null || $actor === false) {
            return self::FAILURE;
        }

        if ($binding === null) {
            $this->components->error('a binding is named by its UUID');

            return self::INVALID;
        }

        $expires = $this->option('expires');
        $maxUses = $this->wholeNumberOption('max-uses');
        $readerToken = (bool) $this->option('reader-token');

        if ($maxUses === false) {
            return self::INVALID;
        }

        /*
         * 🛑 A password asked for and not read refuses the link (RM-640). An
         * empty read meant no password, and the command printed a working
         * link to private documentation that the operator meant to protect.
         */
        $password = null;

        if ($this->option('password')) {
            $password = $this->readSecret('password');

            if ($password === '') {
                $this->components->error('--password was given and no password was read; no link was issued');

                return self::INVALID;
            }
        }

        try {
            $issued = $credentials->issue(
                project: $project,
                bindingId: $binding,
                kind: $readerToken ? 'reader_token' : 'shared_link',
                label: (string) $this->argument('label'),
                versionSlugs: $this->listOption('only-version'),
                pathPrefixes: $this->listOption('path'),
                expiresAt: is_string($expires) && $expires !== '' ? CarbonImmutable::parse($expires, 'UTC')->getTimestamp() : null,
                maxUses: $maxUses,
                password: $password,
                actorId: $actor,
                forAgents: (bool) $this->option('for-agents'),
            );
        } catch (BindingRefused $refused) {
            $this->components->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        $host = $subdomains->hostFor($project);
        $url = $readerToken || $host === null
            ? null
            : 'https://'.$host.'/?'.ReaderCredentials::SHARE_PARAMETER.'='.$issued['secret'];

        if ($this->option('json')) {
            $this->emitJson(['id' => Uuid::toText($issued['id']), 'secret' => $issued['secret'], 'url' => $url]);

            return self::SUCCESS;
        }

        $this->components->info(($readerToken ? 'reader token ' : 'share link ').Uuid::toText($issued['id']).' issued');
        $this->line('  secret (shown once): '.$issued['secret']);

        if ($url !== null) {
            $this->line('  link: '.$url);
        }

        return self::SUCCESS;
    }
}
