<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Enums\LimiterName;
use App\Limits\LimiterRegistry;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * §8.24.15's limits: what is in force, and one organisation's own.
 *
 * The operator's alone, with no page and no API, for the reason
 * {@see LimiterRegistry} gives: the organisation being limited cannot be the
 * one that raises it.
 */
final class LimitsCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:limits
        {organisation? : An organisation, by slug or UUID; without one, the installation\'s limits}
        {--set=* : A limit for the organisation, as name=requests-a-minute}
        {--clear=* : A limit to return to the installation\'s, by name}
        {--as= : The e-mail of the person making the change; without it, the change is the system\'s}
        {--json : Print the limits as JSON}';

    protected $description = 'Show the limits on AI agents\' requests, or set one organisation\'s own';

    /** Show, after changing anything asked for. */
    public function handle(LimiterRegistry $limits, OrganisationContext $context): int
    {
        $reference = $this->argument('organisation');
        $organisation = is_string($reference) && $reference !== '' ? $this->resolveOrganisation($context, $reference) : null;

        if (is_string($reference) && $reference !== '' && ! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if (is_string($email) && $email !== '' && ! $actor instanceof User) {
            return self::FAILURE;
        }

        try {
            $changes = $this->changes();

            if ($changes !== [] && ! $organisation instanceof Organisation) {
                throw new \InvalidArgumentException('Name the organisation whose limit this is. The installation\'s own are set in the environment.');
            }

            if ($organisation instanceof Organisation) {
                foreach ($changes as [$limiter, $perMinute]) {
                    $limits->set($organisation, $limiter, $perMinute, $actor?->id);
                }
            }
        } catch (\InvalidArgumentException $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $shown = $limits->inForce($organisation?->id);

        if ($this->option('json') === true) {
            $this->line((string) json_encode($shown, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        foreach (LimiterName::cases() as $limiter) {
            $figure = $shown[$limiter->value];
            $this->line(sprintf('  %-20s %6d a minute%s  %s', $limiter->value, $figure['per_minute'], $figure['overridden'] ? ' (its own)' : '', $limiter->describe()));
        }

        return self::SUCCESS;
    }

    /**
     * Every change asked for, read before any is made, so a mistyped one
     * changes nothing.
     *
     * @return list<array{0: LimiterName, 1: int|null}>
     *
     * @throws \InvalidArgumentException when a name or a figure is not one
     */
    private function changes(): array
    {
        $changes = [];

        foreach ($this->listOption('set') as $given) {
            [$name, $figure] = array_pad(explode('=', $given, 2), 2, '');

            if (preg_match('/^[0-9]{1,6}$/', $figure) !== 1 || (int) $figure < LimiterRegistry::MIN || (int) $figure > LimiterRegistry::MAX) {
                throw new \InvalidArgumentException(sprintf('Write --set as name=number, the number from %d to %d.', LimiterRegistry::MIN, LimiterRegistry::MAX));
            }

            $changes[] = [self::limiter($name), (int) $figure];
        }

        foreach ($this->listOption('clear') as $name) {
            $changes[] = [self::limiter($name), null];
        }

        return $changes;
    }

    private static function limiter(string $name): LimiterName
    {
        return LimiterName::tryFrom($name) ?? throw new \InvalidArgumentException(
            'No limit is called '.$name.'. They are '.implode(', ', array_column(LimiterName::cases(), 'value')).'.',
        );
    }
}
