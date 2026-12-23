<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * A stand-in for the build runner, for tests that drive BuildPipeline::run()
 * end to end without Docker. Started by Tests\Support\FakeRunner as a child
 * process, because the pipeline submits a job to the spool and then polls
 * for its result in-process (§8.5.1): something else has to answer.
 *
 * It does what RunnerCommand does with a claimed job, and nothing more:
 * claim, answer the stage, export the output directory as a tar when the
 * job asks for one, write the result. The answers come from a scenario file
 * the test wrote, so a test says what "the repository" holds and what "the
 * build" produced rather than this script deciding.
 *
 * Usage: php tests/Support/fake-runner.php <spool root> <scenario.json>
 *
 * The scenario's directory receives `jobs.jsonl`, one line per job seen, so
 * a test can assert which stages reached the runner at all, which is how a
 * fragment-cache hit is told from a rebuild.
 */

declare(strict_types=1);

use App\Builds\Runner\Spool;
use App\Builds\Stage;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\ArchiveWriter;

require __DIR__.'/../../vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'] ?? [];
[, $root, $scenarioPath] = $arguments + [null, null, null];

if (! is_string($root) || ! is_string($scenarioPath)) {
    fwrite(STDERR, "usage: fake-runner.php <spool root> <scenario.json>\n");

    exit(2);
}

/*
 * RunSpecification checks its image key against config('builds.images') when
 * a claimed job is decoded, exactly as it does in the real runner, so the
 * framework is booted for its configuration. Nothing here touches the
 * database.
 */
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$spool = new Spool($root);
$spool->ensure();

$journal = dirname($scenarioPath).'/jobs.jsonl';
$stop = dirname($scenarioPath).'/stop';

// Booted: FakeRunner::start() waits for this, so a child that cannot boot
// fails the test at once rather than as a runner that never answers.
touch(dirname($scenarioPath).'/ready');

// A test that dies without stopping this process must not leave it running.
$deadline = microtime(true) + 120;

// How many fetch jobs have been refused as the runtime would (RM-571).
$refusedFetches = 0;

while (microtime(true) < $deadline && ! is_file($stop)) {
    $claim = $spool->claimNext();

    if ($claim === null) {
        usleep(20_000);

        continue;
    }

    [$jobId, $spec] = $claim;

    /** @var array{commit_sha: string|null, commits: array<string, string>, takes_ms: int, files: list<string>, pages: array<string, string>, export: string, build_exit: int, config?: array{string, string}, refuse_fetches?: int} $scenario */
    $scenario = json_decode((string) file_get_contents($scenarioPath), true, 16, JSON_THROW_ON_ERROR);

    // Off the channel as the real runner takes it. Only the username is kept:
    // it is what a test needs to see, and it is not the secret.
    $credential = $spec->stage === Stage::Fetch ? $spool->takeCredential($jobId) : null;
    $username = $credential !== null && preg_match('/^username=(.*)$/m', $credential, $found) === 1 ? $found[1] : null;

    file_put_contents($journal, json_encode([
        'stage' => $spec->stage->value,
        'git_username' => $username,
        'export' => $spec->exportPath !== null,
        'environment' => array_keys($spec->environment),
        'edit_url' => $spec->environment['DOCUP_EDIT_URL_TEMPLATE'] ?? null,
        'base_path' => $spec->environment['DOCUP_BASE_PATH'] ?? null,
    ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);

    $result = [
        'exit_code' => 0,
        'log' => [],
        'facts' => [],
        'failure_class' => null,
        'failure_reason' => null,
        'seconds' => 0.01,
        'timed_out' => false,
        'oom_killed' => false,
    ];

    if ($spec->stage === Stage::Fetch) {
        // What the real fetch reports (§8.4.11, §18.14): the commit checked
        // out and the shape of the checkout.
        $result['facts'] = [
            'commit_sha' => $scenario['commits'][$spec->command[0] ?? ''] ?? $scenario['commit_sha'],
            'files' => $scenario['files'],
            'filter_honoured' => true,
            'partial_clone_filter' => 'blob:none',
            'shallow' => true,
            'worktree_files' => count($scenario['files']),
            'fetched_bytes' => 4096,
        ];

        // The configuration file the real fetch reads out of the checkout (§8.4.1).
        if (isset($scenario['config'])) {
            $result['facts']['config_file'] = $scenario['config'][0];
            $result['facts']['config_b64'] = base64_encode($scenario['config'][1]);
        }
    }

    // The container runtime refusing a fetch container, as the real runner reports it.
    if ($spec->stage === Stage::Fetch && $refusedFetches < ($scenario['refuse_fetches'] ?? 0)) {
        $refusedFetches++;
        $result = [...$result, 'exit_code' => 125, 'facts' => [], 'failure_class' => 'infra', 'failure_reason' => 'runtime_refused_the_container'];
    }

    if ($spec->stage === Stage::Build) {
        $result['exit_code'] = $scenario['build_exit'];
        usleep($scenario['takes_ms'] * 1000);
    }

    if ($result['exit_code'] === 0 && $spec->exportPath !== null) {
        $output = $spool->output($jobId);

        // `missing` and `empty` are the two ways an output directory can be
        // absent that the Collect stage refuses (§8.5.6).
        if ($scenario['export'] === 'tar') {
            $archive = new ArchiveWriter;

            foreach ($scenario['pages'] as $name => $contents) {
                $archive->add($name, $contents);
            }

            $archive->toTar($output);
        } elseif ($scenario['export'] === 'empty') {
            file_put_contents($output, '');
        }
    }

    $spool->writeResult($jobId, $result);
}
