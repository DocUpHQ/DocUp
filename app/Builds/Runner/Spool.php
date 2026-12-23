<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Runner;

use App\Builds\BuildConfig;
use App\Builds\Exceptions\RunSpecificationRefused;
use App\Builds\RunSpecification;

/**
 * The directory the worker and the runner exchange work through.
 *
 * 🛑 **Why a directory and not a queue or a socket.** §8.5.13 makes the runner
 * the sole holder of the container-runtime socket, and Phase 06's exit
 * criteria require its environment to contain "no database credentials and no
 * `APP_KEY`". A Laravel queue would hand it the database. An HTTP endpoint
 * would give a listening port to the one host that runs other tenants' code
 * moments later. A directory gives it neither, and the whole exchange can be
 * audited by listing it.
 *
 * 🛑 **Claiming is a `rename`, which is atomic.** Two runners racing for the
 * same job both call `rename(inbox/j, claimed/j)`; exactly one succeeds. That
 * is the entire mutual exclusion, and it needs no lock file. A job claimed by
 * a process that died stays in `claimed/`: nothing reaps that directory
 * (RM-791, B14-19). The worker waiting for the answer stops at its deadline
 * and fails the build as `infra.runner_did_not_answer`. A lock file would
 * need a liveness protocol of its own, which is the step row's heartbeat
 * lease, and the lease belongs on the step row where an operator can see it.
 *
 * 🛑 **The credential never crosses this directory.** A file here would be a
 * secret briefly at rest on a shared volume, which is what §9.1.7 spends an
 * envelope avoiding everywhere else. {@see CredentialChannel} is an `AF_UNIX`
 * socket, and the only thing in this directory is the rendezvous node. §8.5.7's
 * own requirement, that the credential reach *git* through a file descriptor and
 * never argv, the URL or the environment, holds as well.
 */
final readonly class Spool
{
    private const array DIRECTORIES = ['tmp', 'inbox', 'claimed', 'outbox', 'cred', 'live', 'cancel', 'release'];

    /** @param  string  $root  the spool directory */
    public function __construct(private string $root) {}

    /** The spool at `builds.spool`, or `/var/lib/docup/spool`. */
    public static function fromConfig(): self
    {
        return new self(BuildConfig::string('spool', '/var/lib/docup/spool'));
    }

    /** The spool directory. */
    public function root(): string
    {
        return $this->root;
    }

    /** Create the four directories, idempotently. */
    public function ensure(): void
    {
        foreach (self::DIRECTORIES as $directory) {
            $path = $this->root.'/'.$directory;

            if (! is_dir($path)) {
                @mkdir($path, $directory === 'cred' ? 0o700 : 0o750, true);
            }
        }
    }

    /** `<build>-<stage>`: one job per stage of a build, and collisions are a bug. */
    public function jobId(RunSpecification $spec): string
    {
        return $spec->buildId.'-'.$spec->stage->value.($spec->pass === '' ? '' : '-'.$spec->pass);
    }

    /** Where a job waits to be claimed. */
    public function inbox(string $jobId): string
    {
        return $this->root.'/inbox/'.$jobId.'.json';
    }

    /** Where a claimed job lies while it runs. Claiming is a rename into here, which is atomic. */
    public function claimed(string $jobId): string
    {
        return $this->root.'/claimed/'.$jobId.'.json';
    }

    /** Where the runner writes a job's result. */
    public function result(string $jobId): string
    {
        return $this->root.'/outbox/'.$jobId.'.json';
    }

    /** Where the build stage's output tar lands, for the worker to publish. */
    public function output(string $jobId): string
    {
        return $this->root.'/outbox/'.$jobId.'.tar';
    }

    /**
     * Where the runner streams a stage's output WHILE it runs (§8.5.21).
     *
     * 🛑 A stage's log streams here rather than crossing in the result document,
     * where a nine-minute build would produce nothing to read for nine minutes and
     * then all of it — and §8.5.23's queue position and §8.5.22's offset contract
     * both exist to be watched, not to be delivered at the end.
     *
     * The runner writes here; the worker tails it, redacts and persists.
     * The file holds whatever the container printed, so it is the one
     * place in the pipeline where an unredacted secret could appear — the
     * runner scrubs the single credential it holds before writing, and the
     * directory is inside the spool, which only the worker and the runner
     * mount.
     */
    public function liveLog(string $jobId): string
    {
        return $this->root.'/live/'.$jobId.'.ndjson';
    }

    /**
     * §8.5.23's cancellation, as a file the runner can see.
     *
     * 🛑 A file rather than a signal or a queue message, for the reason the
     * whole spool exists: the runner has no database and no listening
     * port. The worker writes this when a cancel is requested and the
     * runner's output loop checks for it on every pass, so "within 5
     * seconds" is bounded by the loop's 200 ms tick rather than by a poll
     * interval somebody tuned.
     */
    public function cancelMarker(string $jobId): string
    {
        return $this->root.'/cancel/'.$jobId;
    }

    /** Ask the runner to cancel a job, by leaving a marker it checks. */
    public function requestCancel(string $jobId): void
    {
        $this->ensure();

        @touch($this->cancelMarker($jobId));
    }

    /**
     * Ask the runner to remove a finished build's workspace (RM-564, §8.5.18).
     *
     * 🛑 Only the build stage removed it, so a build that stopped earlier (a
     * refused configuration, a failed install, a cancel, a fragment-cache hit)
     * left the checkout of a private repository on the host for good. The
     * pipeline leaves this for every build it finishes; the runner removes the
     * workspace between jobs. The marker is named by the build alone, without
     * the `-` a job id has, so neither discardBuild() nor sweep() takes it.
     *
     * @param  string  $buildHex  32 lowercase hex characters
     *
     * @throws \InvalidArgumentException when it is not a build id
     */
    public function requestRelease(string $buildHex): void
    {
        if (preg_match('/^[0-9a-f]{32}$/', $buildHex) !== 1) {
            throw new \InvalidArgumentException('not a build id');
        }

        $this->ensure();

        @touch($this->root.'/release/'.$buildHex);
    }

    /**
     * The builds whose workspaces are waiting to be removed.
     *
     * @return list<string> build ids, 32 lowercase hex characters each
     */
    public function releasesRequested(): array
    {
        $builds = [];

        foreach (glob($this->root.'/release/*') ?: [] as $path) {
            $name = basename($path);

            if (preg_match('/^[0-9a-f]{32}$/', $name) === 1) {
                $builds[] = $name;
            }
        }

        return $builds;
    }

    /** Forget a release once its workspace is gone. */
    public function forgetRelease(string $buildHex): void
    {
        if (preg_match('/^[0-9a-f]{32}$/', $buildHex) === 1) {
            @unlink($this->root.'/release/'.$buildHex);
        }
    }

    /** Whether a cancel was asked for. */
    public function cancelRequested(string $jobId): bool
    {
        return is_file($this->cancelMarker($jobId));
    }

    /** The rendezvous node for {@see CredentialChannel}; never a file of bytes. */
    public function credentialPath(string $jobId): string
    {
        return $this->root.'/cred/'.$jobId.'.sock';
    }

    /**
     * Open the credential channel for a job.
     *
     * 🛑 Opened **before** the job is submitted. A runner that claimed the
     * job first would find no socket and fetch without a credential, which
     * for a private repository is an authentication failure reported as a
     * missing ref — the most misleading answer available.
     */
    public function openCredentialChannel(string $jobId, string $credential): CredentialChannel
    {
        $this->ensure();

        return CredentialChannel::open($this->credentialPath($jobId), $credential);
    }

    /**
     * The runner's side: take the credential off the channel.
     *
     * Null when there is none, which is the ordinary case — a public
     * repository needs no credential and the worker opens no channel.
     */
    public function takeCredential(string $jobId): ?string
    {
        return CredentialChannel::receive($this->credentialPath($jobId));
    }

    /**
     * §8.5.12's verdict, for the processes that cannot run it themselves.
     *
     * 🛑 The runner holds the socket and no database; the worker and the
     * dashboard hold the database and no socket. So the self-test's result
     * crosses the one channel the trust zones share, in the one direction
     * that leaks nothing: a boolean and a sentence, written by the side
     * that has no credentials to disclose.
     */
    public function writeSelfTest(bool $passed, string $summary): void
    {
        $this->ensure();

        $temporary = $this->root.'/tmp/self-test.json';
        $document = ['passed' => $passed, 'summary' => $summary, 'at' => time()];

        file_put_contents($temporary, json_encode($document, JSON_THROW_ON_ERROR));
        @rename($temporary, $this->root.'/self-test.json');
    }

    /** @return array{passed: bool, summary: string, at: int}|null */
    public function readSelfTest(): ?array
    {
        $body = @file_get_contents($this->root.'/self-test.json');

        if ($body === false) {
            return null;
        }

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return [
            'passed' => ($decoded['passed'] ?? false) === true,
            'summary' => is_string($decoded['summary'] ?? null) ? $decoded['summary'] : '',
            'at' => is_int($decoded['at'] ?? null) ? $decoded['at'] : 0,
        ];
    }

    /**
     * Publish a job.
     *
     * 🛑 Written to `tmp/` and **renamed** into `inbox/`. A runner polling
     * `inbox/` must never see a half-written document, and `rename` within one
     * filesystem is the only way to promise that without a lock. Writing in
     * place and hoping the poll interval is longer than the write is how a
     * runner ends up parsing half a JSON object at the worst moment.
     */
    public function submit(RunSpecification $spec): string
    {
        $this->ensure();

        $jobId = $this->jobId($spec);

        /*
         * 🛑 RM-454: an answer already lying under this name is somebody else's.
         * The caller reads the first result it finds, so it would take that one
         * for its own while its job was still waiting to be claimed.
         */
        foreach ([$this->result($jobId), $this->output($jobId), $this->liveLog($jobId)] as $stale) {
            @unlink($stale);
        }

        $temporary = $this->root.'/tmp/'.$jobId.'.json';

        file_put_contents($temporary, json_encode($spec->toArray(), JSON_THROW_ON_ERROR));
        @chmod($temporary, 0o640);

        if (! rename($temporary, $this->inbox($jobId))) {
            @unlink($temporary);

            throw new \RuntimeException("could not submit job {$jobId} to the runner spool");
        }

        return $jobId;
    }

    /**
     * Claim the next job, or null.
     *
     * @return array{0: string, 1: RunSpecification}|null
     */
    public function claimNext(): ?array
    {
        $this->ensure();

        $candidates = glob($this->root.'/inbox/*.json') ?: [];
        sort($candidates, SORT_STRING);   // oldest job id first; ids are time-ordered UUIDv7 prefixes

        foreach ($candidates as $candidate) {
            $jobId = basename($candidate, '.json');

            // The claim. Exactly one caller's rename succeeds.
            if (! @rename($candidate, $this->claimed($jobId))) {
                continue;
            }

            $body = @file_get_contents($this->claimed($jobId));

            if ($body === false) {
                continue;
            }

            try {
                /** @var array<array-key, mixed> $decoded */
                $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);

                // 🛑 Re-validated by the same constructor the worker used. A
                // spool file is a file; the typed specification is trusted for
                // its shape, never for its author.
                return [$jobId, RunSpecification::fromArray($decoded)];
            } catch (\JsonException|\InvalidArgumentException $refused) {
                /*
                 * 🛑 The refusal keeps its own identifier. A spool document
                 * asking for a mount, a capability or the runtime socket is
                 * `rejected.runtime_socket_requested`; a malformed one is
                 * `rejected.run_specification_refused`. They are the same
                 * code path and very different events.
                 */
                $code = $refused instanceof RunSpecificationRefused
                    ? $refused->reason
                    : 'run_specification_refused';

                $this->writeResult($jobId, RunOutcome::rejected($refused->getMessage(), $code)->toArray());

                continue;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $result */
    public function writeResult(string $jobId, array $result): void
    {
        $this->ensure();

        $temporary = $this->root.'/tmp/'.$jobId.'.result.json';
        $document = json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        // A full disk writes part of it. Half a result is worse than none.
        if (@file_put_contents($temporary, $document) !== strlen($document)) {
            @unlink($temporary);

            throw new \RuntimeException("could not write the result of {$jobId} to the runner spool");
        }

        rename($temporary, $this->result($jobId));

        @unlink($this->claimed($jobId));
    }

    /** The result, once the runner has written it. Null while it has not. */
    public function readResult(string $jobId): ?RunOutcome
    {
        $path = $this->result($jobId);

        if (! is_file($path)) {
            return null;
        }

        $body = file_get_contents($path);

        if ($body === false) {
            return null;
        }

        /** @var array<array-key, mixed> $decoded */
        $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);

        return RunOutcome::fromArray($decoded);
    }

    /** Remove everything belonging to a finished job. */
    public function discard(string $jobId): void
    {
        foreach ([
            $this->inbox($jobId),
            $this->claimed($jobId),
            $this->result($jobId),
            $this->output($jobId),
            $this->credentialPath($jobId),
            $this->liveLog($jobId),
            $this->cancelMarker($jobId),
        ] as $path) {
            @unlink($path);
        }
    }

    /** Remove everything belonging to a finished build, whatever its jobs were called. */
    public function discardBuild(string $buildHex): void
    {
        foreach (self::DIRECTORIES as $directory) {
            foreach (glob($this->root.'/'.$directory.'/'.$buildHex.'-*') ?: [] as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * Remove what nobody came back for (RM-453).
     *
     * A worker that is killed leaves the answers to its jobs here, and a built
     * site can be gigabytes. Nothing waits longer than the longest build.
     *
     * @param  int  $seconds  how old is abandoned
     * @return int how many files
     */
    public function sweep(int $seconds): int
    {
        $removed = 0;

        foreach (self::DIRECTORIES as $directory) {
            foreach (glob($this->root.'/'.$directory.'/*-*') ?: [] as $path) {
                $changed = @filemtime($path);

                if ($changed !== false && $changed < time() - $seconds && @unlink($path)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
