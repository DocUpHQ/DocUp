<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesCliSubjects;
use App\Mcp\McpSettings;
use App\Models\User;
use App\OAuth\ClientBlocks;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:mcp` — §8.24.13's installation settings from the operator's shell,
 * which is their scripted way in: §8.13.6 lets no API token hold an
 * installation capability.
 */
final class McpSettingsCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:mcp
        {--enabled= : Whether AI agents may connect at all: on or off}
        {--anonymous= : Whether they may read public pages without signing in: on or off}
        {--origin=* : Each web origin whose pages may call the endpoint; replaces the list}
        {--no-origins : Empty the origin list}
        {--block= : Block an application by its identifier URL, or every one on a host}
        {--unblock= : Lift a block, by its id}
        {--as= : The e-mail of the person making the change; without it, the change is the system\'s}
        {--json : Print the settings as JSON}';

    protected $description = 'Show or set MCP for the whole installation, and block AI applications';

    /** Make the changes asked for, then show what is in force. */
    public function handle(McpSettings $settings, ClientBlocks $blocks): int
    {
        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if (is_string($email) && $email !== '' && ! $actor instanceof User) {
            return self::FAILURE;
        }

        try {
            $this->change($settings, $blocks, $actor?->id);
        } catch (\InvalidArgumentException $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $shown = $settings->current() + ['blocks' => $blocks->all()];

        if ($this->option('json') === true) {
            $this->line((string) json_encode($shown, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($shown as $key => $value) {
            $this->line(sprintf('  %-12s %s', $key, is_bool($value) ? ($value ? 'on' : 'off') : (string) json_encode($value, JSON_UNESCAPED_SLASHES)));
        }

        return self::SUCCESS;
    }

    /**
     * @param  string|null  $actorId  raw 16 bytes
     *
     * @throws \InvalidArgumentException when a value is refused
     */
    private function change(McpSettings $settings, ClientBlocks $blocks, ?string $actorId): void
    {
        $current = $settings->current();
        $origins = $this->listOption('origin');
        $settings->set(
            $this->toggle('enabled') ?? $current['enabled'],
            $this->toggle('anonymous') ?? $current['anonymous'],
            match (true) {
                $this->option('no-origins') === true => [],
                $origins !== [] => $origins,
                default => $current['origins'],
            },
            $actorId,
        );

        $block = $this->option('block');

        if (is_string($block) && $block !== '') {
            $this->line('  connections ended: '.$blocks->block($block, $actorId));
        }

        $unblock = $this->option('unblock');

        if (is_string($unblock) && $unblock !== '') {
            $id = Uuid::tryToBytes($unblock);

            if ($id === null || ! $blocks->unblock($id, $actorId)) {
                throw new \InvalidArgumentException('no block has the id '.$unblock);
            }
        }
    }

    private function toggle(string $option): ?bool
    {
        $value = $this->option($option);

        if (! is_string($value) || $value === '') {
            return null;
        }

        return match (strtolower($value)) {
            'on' => true,
            'off' => false,
            default => throw new \InvalidArgumentException('--'.$option.' is on or off.'),
        };
    }
}
