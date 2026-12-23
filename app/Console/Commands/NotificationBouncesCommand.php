<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\NotificationSuppression;
use App\Notifications\SuppressionReason;
use App\Notifications\Suppressions;
use Illuminate\Console\Command;

/**
 * `docup:notifications:bounces`: the addresses DocUp stopped sending to because
 * a mail server refused them, and the way to start again (§8.18.4, RM-472).
 *
 * An unsubscribe and a spam complaint are not here. The first is the person's to
 * withdraw, and nobody withdraws the second.
 */
final class NotificationBouncesCommand extends Command
{
    protected $signature = 'docup:notifications:bounces
        {--clear= : Send to this address again}
        {--json : Machine-readable output}';

    protected $description = 'List the addresses that bounced, or send to one of them again';

    /** List the bounces, or forget those of one address. */
    public function handle(OrganisationContext $context, Suppressions $suppressions): int
    {
        // An address belongs to no organisation: a bounce stops it in all of them.
        $context->spanAllOrganisations();

        $address = $this->option('clear');

        if (is_string($address) && $address !== '') {
            return $this->clear($suppressions, $address);
        }

        $bounces = NotificationSuppression::query()
            ->whereIn('reason', [SuppressionReason::HardBounce->value, SuppressionReason::SoftBounce->value])
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('address')
            ->get();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'bounces' => $bounces->map(static fn (NotificationSuppression $bounce): array => [
                    'address' => $bounce->address,
                    'reason' => $bounce->reason->value,
                    'since' => $bounce->updated_at?->toIso8601String(),
                    'until' => $bounce->expires_at?->toIso8601String(),
                    'reply' => $bounce->detail,
                ])->all(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($bounces->isEmpty()) {
            $this->components->info('No address is held back because of a bounce.');

            return self::SUCCESS;
        }

        $this->table(['Address', 'Reason', 'Until', 'The server said'], $bounces->map(static fn (NotificationSuppression $bounce): array => [
            $bounce->address,
            $bounce->reason->value,
            $bounce->expires_at?->toDateTimeString() ?? 'you clear it',
            mb_strimwidth((string) $bounce->detail, 0, 120, '…'),
        ])->all());

        return self::SUCCESS;
    }

    private function clear(Suppressions $suppressions, string $address): int
    {
        $cleared = $suppressions->forgetBounces($address);

        if ($this->option('json')) {
            $this->line((string) json_encode(['address' => $address, 'cleared' => $cleared], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } elseif ($cleared === 0) {
            $this->components->error('No bounce is recorded for '.$address.'.');
        } else {
            $this->components->info('DocUp sends to '.$address.' again.');
        }

        return $cleared === 0 ? self::FAILURE : self::SUCCESS;
    }
}
