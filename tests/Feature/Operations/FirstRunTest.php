<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * 🛑 Phase 36's first exit criterion, as tests.
 *
 * > "A clean host goes from `git clone` to a served project in under 15
 * > minutes following the README verbatim."
 *
 * The word that does the work is **verbatim**, and it earned its place. Walking
 * the README on a fresh clone once found that the shipped stack could not be
 * installed at all:
 *
 *   1. `vendor/` is gitignored, `deploy/Dockerfile` does not run
 *      `composer install`, and `compose.yaml` bind-mounts the source tree over
 *      the image's `/app`. A clone therefore has no autoloader and
 *      `php artisan` dies on line 10 of `artisan` before Laravel exists.
 *   2. `public/build/` is gitignored too, so there is no Vite manifest and
 *      every dashboard page renders a blank body.
 *   3. The audit-log command in the operator guide read the root password from
 *      `$DB_ROOT_PASSWORD` in the operator's own shell — a variable that was
 *      not in `.env.example` at all, so it expanded to nothing and the command
 *      failed with an authentication error that looked like a broken database.
 *
 * None of it was visible from a working tree. That is the same shape as
 * SPEC 8.12.22's containment self-test and the `public/robots.txt` defect
 * earlier in this phase: some properties are only true of a **deployed** stack,
 * and a test suite that runs inside a built checkout cannot see any of them.
 *
 * The first two ended when the images began to carry the built application
 * (RM-29, RM-38), so the README now has nothing to build. CI's `install` job
 * follows it word for word on a clean machine and signs in (RM-23). These
 * tests fail sooner, and name the step.
 */
final class FirstRunTest extends TestCase
{
    private const string README = 'README.md';

    /**
     * 🛑 The README needs Docker and nothing else, and builds nothing.
     *
     * "Docker with Compose v2" is the whole of its requirements. A `composer`
     * or `npm` line would mean an image that does not hold the application,
     * and every installation would be running code nothing had scanned.
     */
    public function test_the_install_steps_need_docker_and_build_nothing(): void
    {
        $steps = $this->installSteps();

        foreach (['composer', 'npm', 'node:', 'key:generate'] as $toolchain) {
            $this->assertStringNotContainsString($toolchain, $steps, "the README asks an operator to run {$toolchain}");
        }

        preg_match_all('/^```bash\n(.*?)^```/ms', $steps, $blocks);
        $commands = array_filter(explode("\n", implode('', $blocks[1])), static fn (string $line): bool => $line !== '');
        $this->assertGreaterThan(8, count($commands));

        foreach ($commands as $command) {
            $this->assertMatchesRegularExpression('/^(git|cd|cp|sed|docker compose) /', $command);
        }
    }

    /**
     * 🛑 Every secret an installation needs is made before the first
     * container is. Compose reads `.env` when it creates one, and no container
     * can write that file, so a key made later is a key nothing has.
     */
    public function test_every_secret_is_made_before_the_stack_comes_up(): void
    {
        $steps = $this->installSteps();
        $up = (int) strpos($steps, 'docker compose up -d');
        $this->assertGreaterThan(0, $up);

        $shipped = (string) file_get_contents(base_path('.env.example'));

        foreach (['APP_KEY', 'DOCUP_AUDIT_KEY', 'DB_PASSWORD', 'DB_ROOT_PASSWORD', 'DB_MAINTENANCE_PASSWORD'] as $secret) {
            $this->assertMatchesRegularExpression('/^'.$secret.'=$/m', $shipped, "the step fills in an empty {$secret}, and .env.example has none");

            $made = strpos($steps, '^'.$secret.'=$');
            $this->assertNotFalse($made, "the README never makes {$secret}");
            $this->assertLessThan($up, $made, "{$secret} is made after the containers that need it");
        }
    }

    /**
     * 🛑 RM-283: the images a build runs in are on the host before the runner
     * starts. It pulls nothing, so without them its self-test fails and no
     * project is ever built.
     */
    public function test_the_build_images_arrive_before_the_runner_starts(): void
    {
        $steps = $this->installSteps();
        $images = strpos($steps, 'docker compose -f compose.images.yaml create');

        $this->assertNotFalse($images, 'nothing puts the build images on the host');
        $this->assertLessThan((int) strpos($steps, 'docker compose up -d'), $images);
    }

    /**
     * 🛑 The manual step's password must not come from the operator's shell.
     *
     * The earlier form used `$DB_ROOT_PASSWORD`, which `.env.example` did not
     * define — so on a clean host it expanded to the empty string and MySQL
     * rejected the connection. Reading it from inside the container's own
     * environment means the operator never needs to know it and nothing of
     * theirs has to hold it.
     */
    public function test_the_manual_step_reads_the_password_from_the_container(): void
    {
        foreach ([self::README, 'docs/operator/docs/installing.md'] as $file) {
            $text = (string) file_get_contents(base_path($file));

            $this->assertStringContainsString(
                'MYSQL_ROOT_PASSWORD',
                $text,
                "{$file} must take the root password from the db container's own environment",
            );
            $this->assertStringNotContainsString(
                '-p"$DB_ROOT_PASSWORD"',
                $text,
                "{$file} still expands a host variable that a clean host does not have",
            );
        }

        // And it is defined now, with the warning that a shipped default root
        // password is a shipped default root password.
        $env = (string) file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString('DB_ROOT_PASSWORD', $env);
    }

    /**
     * 🛑 The two origins, stated before the first command rather than after it.
     *
     * SPEC 8.1.4 refuses to boot without separate registrable domains, and
     * CONTRIBUTING already says this will be "the first thing that stops your
     * container starting". An operator who reads that after step 2 has already
     * met the failure.
     */
    public function test_the_readme_states_the_two_origin_requirement_before_any_command(): void
    {
        $readme = $this->readme();

        $requirement = strpos($readme, 'different registrable domain');
        $this->assertNotFalse($requirement, 'the README must state SPEC 8.1.4 in the operator\'s words');

        $firstCommand = strpos($readme, 'git clone');
        $this->assertNotFalse($firstCommand);

        $this->assertLessThan(
            (int) $firstCommand,
            (int) $requirement,
            'the two-origin requirement belongs in the prerequisites, not after the stack has failed to start',
        );
    }

    /**
     * 🛑 The README's claims about what the installation needs, kept true.
     *
     * A README that promises the wrong things is worse than none, because an
     * operator plans around it. The one promise here with a moving number in
     * it is the doctor's check count.
     */
    public function test_the_readme_does_not_overstate_the_doctor(): void
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $checks */
        $checks = (array) json_decode(Artisan::output(), true);

        // Named in the README as things it catches. Each must be a real check.
        foreach (['DNS wildcard', 'Argon2', 'partition'] as $named) {
            $found = false;
            foreach ($checks as $check) {
                if (stripos($check['check'].' '.$check['detail'], $named) !== false) {
                    $found = true;
                    break;
                }
            }
            $this->assertTrue($found, "the README says docup:doctor catches {$named} and no check mentions it");
        }

        /*
         * 🛑 The count, which is the one number in the README that moves. It
         * is written as a figure as well as a word precisely so this can
         * assert it: a stated count that drifts is how a README starts lying
         * about the product rather than merely aging.
         */
        $this->assertMatchesRegularExpression(
            '/\((\d+)\) *\./',
            $this->readme(),
            'the README must state the check count as a figure so it can be asserted',
        );
        $matched = preg_match('/\((\d+)\) *\./', $this->readme(), $stated);
        $this->assertSame(1, $matched);
        $this->assertSame(
            count($checks),
            (int) $stated[1],
            'the README states a check count and it no longer matches the command',
        );
    }

    /**
     * 🛑 The blank-dashboard failure is diagnosed, not merely documented.
     *
     * Documentation serving does not touch Vite, so an installation with no
     * compiled assets passes every other check, serves documentation
     * correctly, and leaves its operator unable to sign in and administer any
     * of it. A failure mode that looks like a broken product is exactly what
     * `docup:doctor` is for.
     */
    public function test_doctor_reports_on_the_compiled_dashboard_assets(): void
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $checks */
        $checks = (array) json_decode(Artisan::output(), true);

        $asset = null;
        foreach ($checks as $check) {
            if ($check['check'] === 'Compiled dashboard assets') {
                $asset = $check;
                break;
            }
        }

        $this->assertNotNull($asset, 'docup:doctor must report on the Vite manifest');
        $this->assertSame('pass', $asset['status'], 'this checkout is built, so the check should pass here');

        $this->assertSame('SPEC 8.1.9', $asset['ref']);

        /*
         * 🛑 The failing path's wording is asserted in
         * {@see FirstRunCorpusTest} from the method's own source lines, not
         * from `getDocComment()`: this image runs opcache with
         * `save_comments` off, so reflection returns `false` for every
         * docblock in the application. Worth knowing before writing another
         * assertion that way.
         */
    }

    private function readme(): string
    {
        $path = base_path(self::README);

        $this->assertFileExists($path, 'Phase 36\'s first exit criterion is written in terms of the README');

        return (string) file_get_contents($path);
    }

    /** From the first install step to the one that opens the dashboard. */
    private function installSteps(): string
    {
        $readme = $this->readme();
        $start = strpos($readme, '### 1. ');
        $end = strpos($readme, '### 6. ');

        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($readme, $start, $end - $start);
    }
}
