<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Builds\RepositoryFanout;
use App\Console\Concerns\KeepsJsonOutputClean;
use App\Models\Repository;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * `docup:repositories:poll` — §8.5.3's `ls-remote` poll.
 *
 * The fallback for a repository whose webhook could not be provisioned
 * (§8.3.6's `manual_required`), and the only trigger an installation behind
 * a firewall the provider cannot reach ever gets.
 *
 * 🛑 **Provisioned repositories are not polled.** A poll beside a working
 * webhook doubles the ref advertisements against the provider for no new
 * information, and providers rate-limit — which would eventually cost the
 * repositories that have no other trigger the one trigger they do have. The
 * exception is the first time: see {@see self::candidates()}.
 */
final class PollRepositoriesCommand extends Command
{
    use KeepsJsonOutputClean;

    protected $signature = 'docup:repositories:poll
        {--repository= : Poll one repository by id (hex), whatever its webhook state}
        {--json : Machine-readable output}';

    protected $description = 'Advertise refs for repositories with no working webhook';

    /** Advertise refs for repositories with no working webhook (§8.5.3). */
    public function handle(OrganisationContext $context, RepositoryFanout $fanout): int
    {
        $context->spanAllOrganisations();

        $repositories = $this->candidates();
        $named = is_string($this->option('repository')) && $this->option('repository') !== '';

        // 🛑 A named repository that does not exist is a failure, not "0 polled" (RM-802, B26-13).
        if ($named && $repositories === []) {
            $this->components->error('No repository has the id '.$this->option('repository').'.');

            return self::FAILURE;
        }

        $polled = 0;
        $triggered = 0;
        $failed = 0;

        foreach ($repositories as $repository) {
            /*
             * Scoped to the repository's own tenant for the duration of its
             * sync, because everything below — versions, rules, requests —
             * is organisation-scoped and a span-all context would write
             * rows with no tenant resolved.
             */
            $context->for($repository->organisation_id);

            try {
                $outcome = $fanout->poll($repository);
                $triggered += count($outcome->enqueued);
            } catch (\Throwable $failure) {
                /*
                 * 🛑 One unreachable provider must not stop the batch.
                 * §8.3.1 has five providers and an installation may have
                 * repositories on all of them; a loop that threw on the
                 * first timeout would never reach the rest, and the
                 * repositories it never reached are precisely the ones with
                 * no webhook.
                 */
                $this->warnAsidePlain('poll failed for '.bin2hex($repository->id).': '.$failure->getMessage());
                $failed++;
            }

            /*
             * Whatever happened above. Left unset after a failure, a
             * repository stayed at the head of the queue and no other
             * unprovisioned one was polled (RM-802, B26-11).
             */
            try {
                $repository->forceFill(['webhook_checked_at' => now()])->save();
            } finally {
                $polled++;
                $context->spanAllOrganisations();
            }
        }

        // The scheduled sweep exits 0 with its failures counted; one named repository that failed is a failure.
        $result = $named && $failed > 0 ? self::FAILURE : self::SUCCESS;

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'polled' => $polled,
                'triggered' => $triggered,
                'failed' => $failed,
            ], JSON_THROW_ON_ERROR));

            return $result;
        }

        $this->info(sprintf('%d polled, %d triggered, %d failed', $polled, $triggered, $failed));

        return $result;
    }

    /**
     * Repositories worth polling this tick.
     *
     * 🛑 Oldest check first, and never-checked before that, so a batch
     * smaller than the number of eligible repositories still reaches every
     * one of them in rotation. Ordering by id instead would poll the same
     * fifty for ever and never touch the fifty-first.
     *
     * A repository with a working webhook is asked **once**, until its whole list
     * of refs has been compared. A push names one ref, so a webhook alone never
     * says what else the repository has, or what it no longer has (§8.6.15).
     *
     * @return list<Repository>
     */
    private function candidates(): array
    {
        $one = $this->option('repository');

        if (is_string($one) && $one !== '') {
            $bytes = @hex2bin($one);
            $repository = $bytes === false ? null : Repository::query()->find($bytes);

            return $repository instanceof Repository ? [$repository] : [];
        }

        $batch = config('webhooks.polling.batch_size');
        $interval = config('webhooks.polling.interval_minutes');
        $minutes = is_int($interval) && $interval > 0 ? $interval : 15;

        /** @var list<Repository> $repositories */
        $repositories = array_values(
            Repository::query()
                ->where('state', 'active')
                ->where(static fn (Builder $query): Builder => $query
                    ->whereIn('webhook_state', ['unprovisioned', 'manual_required', 'failed'])
                    ->orWhereNull('refs_compared_at')
                    /*
                     * 🛑 And once a day whatever the webhook's state (RM-588):
                     * a hook made by hand without an event DocUp needs, such
                     * as GitLab's tag pushes, was confirmed by its first push
                     * and never polled again, so its tags never became versions.
                     */
                    ->orWhere('refs_compared_at', '<', now()->subDay()))
                /*
                 * 🛑 Not again until DOCUP_POLL_INTERVAL_MINUTES has passed.
                 * Nothing read the setting, so every repository with no
                 * webhook was listed every five minutes, the schedule's tick,
                 * and an operator slowing it for a provider that refused the
                 * rate changed nothing (RM-780, B38-3). `--repository` above
                 * is exempt: asking for one is asking now.
                 */
                ->where(static fn (Builder $query): Builder => $query
                    ->whereNull('webhook_checked_at')
                    ->orWhere('webhook_checked_at', '<=', now()->subMinutes($minutes)))
                ->orderByRaw('webhook_checked_at IS NULL DESC')
                ->orderBy('webhook_checked_at')
                ->limit(is_int($batch) ? $batch : 50)
                ->get()
                ->all(),
        );

        return $repositories;
    }
}
