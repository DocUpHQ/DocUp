<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Egress\HardenedEgressClient;
use App\Models\Organisation;
use App\Models\User;
use App\Portability\ImportOptions;
use App\Portability\ImportReport;
use App\Portability\PortabilityRefused;
use App\Portability\RtdApiSource;
use App\Portability\RtdArchiveSource;
use App\Portability\RtdImporter;
use App\Portability\RtdSource;
use Illuminate\Console\Command;

/**
 * `docup:import:rtd` — §8.21.1's Read the Docs importer.
 *
 * > §17 Phase 34: "A migrating team keeps its URLs, and anyone can leave."
 *
 * ## 🛑 `--commit` writes; the bare command does not
 *
 * The default is a dry run, which is the inverse of every other command here
 * and deliberate: see the reasoning on {@see ImportOptions}. An operator who
 * forgets the flag gets a report; an operator who forgets a `--dry-run` would
 * get a tenant.
 *
 * ## 🛑 The token comes from the environment, never from the command line
 *
 * `DOCUP_RTD_TOKEN`, read through `config('docup.rtd.token')` because the
 * `laravel` preset forbids `env()` outside configuration — and rightly, since
 * a cached config would otherwise make the token silently null. There is no
 * `--token` option. An argument is visible
 * in `ps`, in the shell's history file and in the audit trail of whatever ran
 * it; a migration is typed by a person under time pressure on a shared box,
 * which is exactly the situation where that matters. An anonymous import still
 * works for public projects, at five requests a minute rather than sixty.
 *
 * ## Why `--capture` is a first-class mode
 *
 * `--capture=<dir>` reads a directory of saved API responses instead of the
 * network. That is not a test seam: Read the Docs rate-limits, a large
 * migration is rehearsed several times before it is run for real, and the
 * capture is also the evidence of what the source said on the day — which is
 * what an operator needs when a URL turns out to be missing a week later.
 */
final class ImportRtdCommand extends Command
{
    protected $signature = 'docup:import:rtd
        {slug : The Read the Docs project slug}
        {--organisation= : The DocUp organisation slug to import into}
        {--host= : The Read the Docs host (default app.readthedocs.org; use app.readthedocs.com for Business)}
        {--capture= : Read saved API responses from this directory instead of the network}
        {--rename=* : Map a Read the Docs slug to a DocUp one, rtd-slug:docup-slug}
        {--maintainer=* : Supply a maintainer address, username:someone@example.com}
        {--domain=* : An additional custom domain to claim, which the API cannot reveal}
        {--invited-by= : The email of the user invitations are sent from}
        {--no-subprojects : Do not import subprojects}
        {--no-translations : Do not import translations}
        {--commit : Actually write. Without it nothing is kept}
        {--json : Machine-readable output}';

    protected $description = 'Import a Read the Docs project, keeping its URLs (SPEC 8.21.1)';

    public function handle(OrganisationContext $context, RtdImporter $importer): int
    {
        $slug = (string) $this->argument('slug');

        $context->spanAllOrganisations();

        $organisation = $this->organisation();

        if (! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        try {
            $source = $this->source();
            $options = $this->importOptions();
        } catch (PortabilityRefused $refused) {
            $this->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        $context->for($organisation->id);

        try {
            $report = $importer->import($organisation, $slug, $source, $options);
        } catch (PortabilityRefused $refused) {
            $this->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        return $this->render($report);
    }

    /**
     * 🛑 Exit 1 when anything needs a decision, even on a clean dry run.
     *
     * A migration is scripted, and a script reads the exit code rather than
     * the terminal. §8.21.1's four irreducible gaps — an address the API does
     * not publish, a domain it does not list, a redirect §8.11.2 has no
     * equivalent for, a slug §8.6.6 reserves — all surface as findings, and a
     * zero exit beside them would let a wrapper script conclude the project
     * had crossed whole.
     */
    private function render(ImportReport $report): int
    {
        if ($this->option('json') === true) {
            $this->line((string) json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $report->hasFindings() ? self::FAILURE : self::SUCCESS;
        }

        $this->line($report->dryRun
            ? '<fg=yellow>DRY RUN</> — nothing was written. Re-run with --commit.'
            : '<fg=green>COMMITTED</>');

        $this->line('source: '.$report->source);

        foreach ($report->projects() as $facts) {
            $this->line(sprintf(
                '  %s → %s (%s, %d versions, default %s)',
                is_string($facts['rtd'] ?? null) ? $facts['rtd'] : '?',
                is_string($facts['project'] ?? null) ? $facts['project'] : '?',
                is_string($facts['versioning_scheme'] ?? null) ? $facts['versioning_scheme'] : '?',
                is_int($facts['versions'] ?? null) ? $facts['versions'] : 0,
                is_string($facts['default_version'] ?? null) ? $facts['default_version'] : '—',
            ));
        }

        foreach ($report->collections() as $member) {
            $this->line('  /projects/'.$member['alias'].'/ → '.$member['project']);
        }

        foreach ($report->findings() as $finding) {
            $this->line('  <fg=yellow>needs you</> '.$finding['subject'].': '.$finding['detail']);
        }

        return $report->hasFindings() ? self::FAILURE : self::SUCCESS;
    }

    /** The organisation named by `--organisation`, or the only one there is. */
    private function organisation(): ?Organisation
    {
        $slug = $this->option('organisation');

        if (is_string($slug) && $slug !== '') {
            $organisation = Organisation::query()->where('slug', $slug)->first();

            if (! $organisation instanceof Organisation) {
                $this->error('No organisation with slug "'.$slug.'".');

                return null;
            }

            return $organisation;
        }

        $all = Organisation::query()->limit(2)->get();

        if ($all->count() === 1) {
            $only = $all->first();

            return $only instanceof Organisation ? $only : null;
        }

        /*
         * 🛑 Never a default when there is more than one. §8.2.1's context
         * throws rather than guessing a tenant, and an importer that picked
         * the first row would write somebody else's project into somebody
         * else's organisation — the one mistake in this command that cannot
         * be undone by deleting a project.
         */
        $this->error($all->isEmpty()
            ? 'No organisations exist yet. Create one first.'
            : 'More than one organisation exists; name one with --organisation.');

        return null;
    }

    /** @throws PortabilityRefused */
    private function source(): RtdSource
    {
        $capture = $this->option('capture');

        if (is_string($capture) && $capture !== '') {
            return new RtdArchiveSource($capture);
        }

        $host = $this->option('host');
        $token = config('docup.rtd.token');

        return new RtdApiSource(
            client: app(HardenedEgressClient::class),
            host: is_string($host) && $host !== '' ? $host : RtdApiSource::COMMUNITY_HOST,
            token: is_string($token) && $token !== '' ? $token : null,
        );
    }

    /*
     * Named `importOptions` and not `options`, which is
     * `Illuminate\Console\Command`'s own public accessor for the parsed
     * input — overriding it privately is a fatal error at class-load time,
     * not a test failure.
     */
    private function importOptions(): ImportOptions
    {
        $invitedBy = $this->option('invited-by');

        $inviter = is_string($invitedBy) && $invitedBy !== ''
            ? User::query()->where('email', mb_strtolower($invitedBy))->first()
            : null;

        if (is_string($invitedBy) && $invitedBy !== '' && ! $inviter instanceof User) {
            $this->warn('No user with email "'.$invitedBy.'"; maintainers will be reported, not invited.');
        }

        return new ImportOptions(
            dryRun: $this->option('commit') !== true,
            maintainerEmails: $this->pairs('maintainer'),
            invitedBy: $inviter instanceof User ? $inviter : null,
            includeSubprojects: $this->option('no-subprojects') !== true,
            includeTranslations: $this->option('no-translations') !== true,
            extraDomains: $this->strings('domain'),
            slugOverrides: $this->pairs('rename'),
        );
    }

    /**
     * `key:value` repeated options, lower-cased on the key.
     *
     * Split on the **first** colon, because an address cannot contain one and
     * a Read the Docs slug cannot either — but splitting on the last would
     * quietly mangle anything that ever could.
     *
     * @return array<string, string>
     */
    private function pairs(string $option): array
    {
        $pairs = [];

        foreach ($this->strings($option) as $raw) {
            $at = strpos($raw, ':');

            if ($at === false || $at === 0 || $at === strlen($raw) - 1) {
                $this->warn('Ignoring --'.$option.'="'.$raw.'"; expected key:value.');

                continue;
            }

            $pairs[mb_strtolower(substr($raw, 0, $at))] = substr($raw, $at + 1);
        }

        return $pairs;
    }

    /** @return list<string> */
    private function strings(string $option): array
    {
        $values = $this->option($option);

        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $value): string => is_string($value) ? trim($value) : '', $values),
            static fn (string $value): bool => $value !== '',
        ));
    }
}
