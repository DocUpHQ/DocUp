<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Cli;

use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 RM-639 (§8.12.15): a project slug two organisations use names no
 * project on the command line. Slugs are unique per organisation only, and
 * a bare slug acted on whichever project the database returned first.
 */
final class AmbiguousProjectSlugTest extends TestCase
{
    use DatabaseTransactions;

    public function test_reingest_chrome_refuses_a_slug_two_organisations_use(): void
    {
        [$slug] = $this->twins();

        /** @var PendingCommand $command */
        $command = $this->artisan('docup:reingest-chrome', ['--project' => $slug]);
        $command->expectsOutputToContain('more than one organisation')->assertFailed();
        $command->run();
    }

    /** RM-636 (§8.21.3): an export refuses the slug and writes nothing; organisation/project picks one. */
    public function test_export_refuses_a_slug_two_organisations_use(): void
    {
        [$slug] = $this->twins();
        $to = sys_get_temp_dir().'/docup-twin-'.bin2hex(random_bytes(4));
        mkdir($to);

        try {
            /** @var PendingCommand $refused */
            $refused = $this->artisan('docup:export', ['--project' => [$slug], '--to' => $to, '--no-artifacts' => true]);
            $refused->expectsOutputToContain('more than one organisation')->assertFailed();
            $refused->run();

            $this->assertSame([], array_values(array_diff(scandir($to) ?: [], ['.', '..'])), '🛑 an ambiguous export wrote files');
        } finally {
            File::deleteDirectory($to);
        }
    }

    /** RM-636: docup:auth:list does not show another organisation's bindings as this project's. */
    public function test_auth_list_refuses_a_slug_two_organisations_use(): void
    {
        [$slug] = $this->twins();

        /** @var PendingCommand $command */
        $command = $this->artisan('docup:auth:list', ['--project' => $slug]);
        $command->expectsOutputToContain('more than one organisation');
        $command->assertFailed();
        $command->run();
    }

    /**
     * 🛑 A name that matches nothing fails the command. A monitor running
     * `docup:auth:probe "Engineering sign-in" --check` stayed green on exit 0
     * after the binding was renamed (RM-801, B25-13).
     */
    public function test_a_binding_or_project_that_matches_nothing_fails(): void
    {
        $this->assertSame(1, Artisan::call('docup:auth:probe', ['binding' => 'no-such-binding-'.bin2hex(random_bytes(3)), '--check' => true]));
        $this->assertSame(1, Artisan::call('docup:auth:list', ['--project' => 'no-such-project-'.bin2hex(random_bytes(3))]));

        // RM-802 (B26-13): the same for a host and a repository that do not exist.
        $this->assertSame(1, Artisan::call('docup:tls:probe', ['--host' => 'no-such-host-'.bin2hex(random_bytes(3)).'.example']));
        $this->assertSame(1, Artisan::call('docup:repositories:poll', ['--repository' => bin2hex(random_bytes(16))]));
    }

    /** Under --json, a project with no reader policy is an object, not a sentence (RM-802, B26-13). */
    public function test_policy_show_without_a_policy_prints_json(): void
    {
        [$slug, $organisations] = $this->twins();
        $output = new BufferedOutput;

        $this->assertSame(0, Artisan::call('docup:policy:show', ['project' => $organisations[0]->slug.'/'.$slug, '--json' => true], $output));
        $this->assertSame(['policy' => null, 'rules' => []], json_decode($output->fetch(), true));
    }

    /**
     * Two organisations, each with a project of one slug.
     *
     * @return array{string, list<Organisation>}
     */
    private function twins(): array
    {
        $slug = 'twin-'.bin2hex(random_bytes(3));
        $context = app(OrganisationContext::class);
        $organisations = [];

        foreach (['a', 'b'] as $suffix) {
            $context->spanAllOrganisations();
            $organisation = Organisation::query()->create(['name' => 'Twin '.$suffix, 'slug' => 'twin-'.$suffix.'-'.bin2hex(random_bytes(3))]);
            $context->for($organisation->id);
            Project::query()->create(['slug' => $slug, 'name' => 'Twin', 'visibility' => 'public']);
            $organisations[] = $organisation;
        }

        $context->forget();

        return [$slug, $organisations];
    }
}
