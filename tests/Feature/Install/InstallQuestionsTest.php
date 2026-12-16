<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Install;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Laravel\Prompts\Prompt;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\TestCase;

/**
 * The installer's questions reach the person installing it (§8.1.8, RM-23).
 *
 * CI's `install` job answers them at a real terminal. The suite has no
 * terminal, and Laravel asks in another way without one, so this looks at
 * where a question would be drawn.
 */
final class InstallQuestionsTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 The migrations run inside the installer, with their output hidden.
     * Run through the `Artisan` facade they left the questions hidden too: the
     * installer stopped at an empty line and waited for an answer.
     */
    public function test_a_question_after_the_migrations_is_drawn_where_the_operator_is_looking(): void
    {
        $terminal = new BufferedOutput;

        $exit = Artisan::call('docup:install', ['--no-interaction-defaults' => true], $terminal);
        $said = $terminal->fetch();

        $this->assertSame(0, $exit, $said);
        $this->assertStringContainsString('migrations applied', $said);

        $output = (new \ReflectionMethod(Prompt::class, 'output'))->invoke(null);
        $this->assertInstanceOf(OutputInterface::class, $output);
        $output->writeln('Create the first administrator account now?');

        $this->assertStringContainsString('Create the first administrator account now?', $terminal->fetch());
    }
}
