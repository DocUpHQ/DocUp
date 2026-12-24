<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Composition\CompositionRefused;
use App\Docs\DogfoodPlan;
use App\Docs\DogfoodProvisioner;
use App\Models\Organisation;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:dogfood` — stand DocUp's own manual up on this installation.
 *
 * §17 Phase 17: "DocUp's own documentation split across three repositories,
 * composed into one project, served by the installation itself." This is the
 * "served by the installation itself" half — the part a test cannot be, because
 * the point of dogfooding is that a real operator runs the real write path and
 * finds out what is awkward.
 *
 * It provisions the composition and stops. Builds are a webhook's or
 * `docup:repositories:poll`' job (§8.5), and a provisioning command that also
 * built would be the one place in DocUp where changing configuration
 * implicitly spends a build sandbox.
 */
final class DogfoodCommand extends Command
{
    protected $signature = 'docup:dogfood
        {--organisation= : Organisation slug; the only one, if there is only one}
        {--operator-repo= : Clone URL for the operator guide}
        {--author-repo= : Clone URL for the author guide}
        {--reference-repo= : Clone URL for the .docup.yaml reference}
        {--host=* : Custom host to serve the manual on; repeat for two (SPEC 17, Phase 37)}
        {--publish : Attach the custom hosts and gate the manual behind SSO}
        {--sso-issuer= : The identity provider issuer, an absolute https URL (required with --publish)}
        {--sso-client-id= : The client id the provider issued for this installation (required with --publish)}';

    protected $description = "Compose DocUp's own manual from its three documentation repositories";

    /**
     * @param  OrganisationContext  $context  reads across organisations, and then declares the one
     *                                        in question
     */
    public function __construct(private readonly OrganisationContext $context)
    {
        parent::__construct();
    }

    /** Compose DocUp's own manual from its three documentation repositories. */
    public function handle(DogfoodProvisioner $provisioner): int
    {
        $organisation = $this->organisation();

        if (! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        $overrides = array_filter([
            'docup-operator' => $this->stringOption('operator-repo'),
            'docup-author' => $this->stringOption('author-repo'),
            'docup-reference' => $this->stringOption('reference-repo'),
        ], is_string(...));

        $this->context->for($organisation->id);

        try {
            $version = $provisioner->provision($organisation->id, $overrides);
        } catch (CompositionRefused $refused) {
            /*
             * Reported as the identifier rather than as a stack trace: these
             * are §8.1.11 public contract and an operator searching for
             * `composition.min_access_ceiling_exceeded` should find the same
             * string the audit log holds.
             */
            $this->components->error($refused->identifier().' — '.$refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Composed '.DogfoodPlan::PROJECT.' from '.count(DogfoodPlan::guides()).' repositories.');

        foreach (DogfoodPlan::guides() as $guide) {
            $this->components->twoColumnDetail(
                $guide['name'],
                '<fg=gray>'.($guide['mount'] === '' ? '/' : '/'.$guide['mount'].'/').'</>',
            );
        }

        if ($this->option('publish') === true) {
            /*
             * 🛑 Hosts stay `pending` here. `Domains::prove()` wants a
             * `DomainVerifier`, which talks to the network, and a command
             * that proved a host because it had just written the row would
             * be claiming a name on the strength of having typed it. The
             * operator publishes the DNS record and verification follows.
             */
            $issuer = $this->stringOption('sso-issuer');
            $clientId = $this->stringOption('sso-client-id');

            /*
             * 🛑 Refused rather than defaulted. §17 Phase 37 wants the manual
             * "behind SSO", and the only way to get that wrong quietly is to
             * accept a placeholder: a binding pointing at an issuer nobody
             * controls reads as configured and gates nothing. No client secret
             * is taken here — it would land in shell history and in any
             * process listing — so the operator sets that afterwards.
             */
            if (! is_string($issuer) || ! is_string($clientId)) {
                $this->components->error(
                    '--publish needs --sso-issuer and --sso-client-id: the manual is served behind '
                    .'SSO, and DocUp cannot invent an identity provider. Set the client secret '
                    .'afterwards rather than on a command line.',
                );

                return self::FAILURE;
            }

            $hosts = $this->hostOption();

            /*
             * The project is re-read rather than taken from
             * `$version->project`, which Larastan types nullable because the
             * relation can be. A `??` guard would be dead code here and dead
             * code hides the day it stops being dead, so the lookup is the
             * explicit one and fails loudly if the project is somehow absent.
             */
            $mounted = $provisioner->publish(
                Project::query()->where('slug', DogfoodPlan::PROJECT)->firstOrFail(),
                $organisation->id,
                $issuer,
                $clientId,
                $hosts === [] ? DogfoodPlan::HOSTS : $hosts,
            );

            $this->newLine();
            $this->components->info('Behind SSO on '.count($mounted).' custom hosts.');

            foreach ($mounted as $host) {
                $this->components->twoColumnDetail($host, '<fg=yellow>pending DNS proof</>');
            }

            $this->components->twoColumnDetail(
                DogfoodPlan::SSO_BINDING,
                '<fg=gray>'.$issuer.'</> <fg=yellow>— set the client secret</>',
            );
        }

        $this->newLine();
        $this->components->bulletList([
            'Version '.Uuid::toText($version->id).' is composed and not yet published.',
            'Push to a guide, or run `php artisan docup:repositories:poll`, to build it.',
            'The same pages build without DocUp: `mkdocs build --strict`.',
        ]);

        return self::SUCCESS;
    }

    /**
     * The `--host` values, as a list of strings.
     *
     * Laravel types a repeatable option as `array<array-key, mixed>`, and
     * §9.4 runs Larastan at level 8 repo-wide, so the narrowing is explicit
     * rather than asserted with a docblock nobody checks.
     *
     * @return list<string>
     */
    private function hostOption(): array
    {
        return array_values(array_filter((array) $this->option('host'), is_string(...)));
    }

    /**
     * The organisation to provision into.
     *
     * Named explicitly, or inferred only when there is exactly one — an
     * installation with several tenants must not have its manual land in
     * whichever one sorted first.
     */
    private function organisation(): ?Organisation
    {
        return $this->context->acrossAllOrganisations(function (): ?Organisation {
            $slug = $this->stringOption('organisation');

            if (is_string($slug)) {
                $named = Organisation::query()->where('slug', $slug)->first();

                if (! $named instanceof Organisation) {
                    $this->components->error('No organisation with slug "'.$slug.'".');
                }

                return $named;
            }

            /** @var list<Organisation> $all */
            $all = array_values(Organisation::query()->limit(2)->get()->all());

            if ($all === []) {
                $this->components->error('No organisation exists yet; run `php artisan docup:install` first.');

                return null;
            }

            if (count($all) > 1) {
                $this->components->error('Several organisations exist; name one with --organisation=<slug>.');

                return null;
            }

            return $all[0];
        });
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
