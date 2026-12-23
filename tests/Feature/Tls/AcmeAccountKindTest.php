<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use App\Console\Commands\TlsAccountCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\TestCase;

/**
 * §8.10.14: `docup:tls:account` takes the account's kind from DOCUP_ACME_KIND
 * when `--kind` is not given, as it does the directory and the contact. Only
 * the option was read, so an internal CA set up as tls.md shows was stored as
 * public (RM-780, B37-5).
 */
final class AcmeAccountKindTest extends TestCase
{
    public function test_the_kind_falls_back_to_the_setting_and_the_option_wins(): void
    {
        config(['tls.acme.kind' => 'internal']);
        $this->assertSame('internal', $this->kindWith([]));
        $this->assertSame('public', $this->kindWith(['--kind' => 'public']));

        config(['tls.acme.kind' => 'public']);
        $this->assertSame('public', $this->kindWith([]));
        $this->assertSame('internal', $this->kindWith(['--kind' => 'internal']));

        // Anything else is public, never a value nobody chose.
        config(['tls.acme.kind' => 'mystery']);
        $this->assertSame('public', $this->kindWith([]));
    }

    /** @param  array<string, string>  $options */
    private function kindWith(array $options): string
    {
        $command = app(TlsAccountCommand::class);
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput($options, $command->getDefinition()));

        return (string) (new \ReflectionMethod($command, 'kind'))->invoke($command);
    }
}
