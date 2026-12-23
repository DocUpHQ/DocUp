<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Audit\AuditPayloads;
use App\Auth\Capability;
use App\Models\Organisation;
use App\Models\User;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The organisation's audit log, newest first (§8.22.5, §17 P48 D3; RM-320).
 *
 * The same chain `GET /api/v3/audit-events` reads, for the same capability
 * (§8.19.1): `audit.read`, held for the organisation. A project
 * administrator holds it for their project only, and the chain is the whole
 * organisation's, so the page is not theirs.
 *
 * 🛑 Read-only, and nothing here can change a row: the chain is append-only
 * in the database itself (§8.22.5), and a page that only reads it cannot be
 * a way round that.
 */
final class AuditLogController
{
    public const int PAGE = 50;

    /**
     * One page of events, filtered by day and by action.
     *
     * @throws NotFoundHttpException when the person may not read this organisation's log (§8.2.2)
     */
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $organisation = $request->attributes->get('organisation');

        abort_unless(
            $user instanceof User
                && $organisation instanceof Organisation
                && $user->can(Capability::AuditRead->value, $organisation->id),
            404,
        );

        // Actions are written in lower case, so "Token" means `token`, not a
        // refusal that left the list unfiltered (RM-785, B39-10).
        if (is_string($action = $request->query('action'))) {
            $request->merge(['action' => strtolower(trim($action))]);
        }

        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'action' => ['nullable', 'string', 'max:64', 'regex:/\A[a-z0-9_.]+\z/'],
            'before' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = DB::table('audit_events')
            ->where('chain_key', $organisation->id)
            ->orderByDesc('sequence')
            ->limit(self::PAGE + 1);

        if (isset($filters['before'])) {
            $query->where('sequence', '<', (int) $filters['before']);
        }

        if (isset($filters['from'])) {
            $query->where('occurred_at', '>=', $filters['from'].' 00:00:00.000');
        }

        if (isset($filters['to'])) {
            // Inclusive of the day named, as a person reading "to the 18th" means.
            $query->where('occurred_at', '<', Carbon::createFromFormat('!Y-m-d', $filters['to'], 'UTC')?->addDay()->toDateString().' 00:00:00.000');
        }

        if (isset($filters['action'])) {
            // The action itself, or every action under it: `token` finds
            // `token.minted` and `token.revoked`. The pattern allows no `%` or
            // `_` wildcard of its own beyond the literal `_` escaped here.
            $action = (string) $filters['action'];
            $query->where(static fn ($q) => $q
                ->where('action', $action)
                ->orWhere('action', 'like', str_replace('_', '\\_', $action).'.%'));
        }

        $rows = $query->get()->all();
        $more = count($rows) > self::PAGE;
        $page = array_slice($rows, 0, self::PAGE);

        $names = User::query()
            ->whereIn('id', array_values(array_filter(array_map(
                static fn (\stdClass $row): ?string => $row->actor_type === 'user' && is_string($row->actor_id) ? $row->actor_id : null,
                $page,
            ))))
            ->pluck('name', 'id')
            ->all();

        return Inertia::render('Organisations/AuditLog', [
            'organisation' => ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
            'events' => array_map(static fn (\stdClass $row): array => [
                'sequence' => (int) $row->sequence,
                'occurred_at' => (string) $row->occurred_at,
                'actor_type' => (string) $row->actor_type,
                'actor' => $row->actor_type === 'user' && is_string($row->actor_id) ? ($names[$row->actor_id] ?? null) : null,
                'action' => (string) $row->action,
                'subject_type' => $row->subject_type === null ? null : (string) $row->subject_type,
                'reason_code' => $row->reason_code === null ? null : (string) $row->reason_code,
                'payload' => self::payload((string) $row->action, $row->payload ?? null),
            ], $page),
            'filters' => [
                'from' => $filters['from'] ?? '',
                'to' => $filters['to'] ?? '',
                'action' => $filters['action'] ?? '',
            ],
            // The cursor for older events: the last sequence on this page.
            'older' => $more && $page !== [] ? (int) $page[count($page) - 1]->sequence : null,
            'paged' => isset($filters['before']),
            // RM-784 (B38-6): entries go after the configured period, so the page says how long.
            't' => __('dashboard.audit_log', [
                'organisation' => (string) $organisation->name,
                'days' => (string) app(Retention::class)->days(RetentionClass::AuditEvents),
            ]),
        ]);
    }

    /**
     * The payload as the page shows it: pretty-printed, with an old row's
     * chat-hook address reduced to its host (RM-515), or null when empty.
     */
    private static function payload(string $action, mixed $stored): ?string
    {
        if (! is_string($stored) || $stored === '[]' || $stored === '{}') {
            return null;
        }

        $decoded = json_decode($stored, true);

        if (! is_array($decoded)) {
            return null;
        }

        return (string) json_encode(
            (object) AuditPayloads::forReader($action, $decoded),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
