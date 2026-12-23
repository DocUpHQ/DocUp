<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\ApiTokens;
use App\Auth\MfaEnforcement;
use App\Auth\Role;
use App\Auth\RoleResolver;
use App\Auth\SessionStamps;
use App\Models\BreakGlassGrant;
use App\Models\Project;
use App\Models\User;
use App\Notifications\BreakGlassOpened;
use App\Notifications\NotificationAudience;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Readers\ReaderSessions;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.12.20's break-glass read override, and the **one** place it is opened.
 *
 * > "An installation-owner **break-glass** read override MUST exist behind MFA,
 * > step-up re-authentication and a mandatory reason, rate-limited to 3/hour,
 * > raising an operator alert and audited."
 *
 * Five requirements in one sentence, and the reason they are all enforced here
 * rather than in a controller is the one {@see ApiTokens} gives for
 * minting: a second activation path is a second place to forget one of them.
 * The route also carries `App\Http\Middleware\RequireRecentAuthentication`, which is defence
 * in depth and better UX — it redirects to the confirmation page rather than
 * throwing — but the service does not trust it.
 *
 * ## 🛑 The override does not decide anything
 *
 * §4.3/7 allows exactly one decider and §12.3 names it. So this class does
 * **not** grant access: it records a grant, and {@see EffectiveAccess} reads
 * one named field on {@see ReaderContext} as a conjunct of its own with its own
 * {@see AccessReason}. Three consequences follow, and all three are the point:
 *
 * 1. A break-glass allow is **distinguishable** in §20.3's decision log and in
 *    the `X-DocUp-Decision` header. An override that looked like an ordinary
 *    allow would satisfy the feature and defeat the audit requirement.
 * 2. It cannot override §8.12.19's degraded-binding 503 or §8.12.21's stale
 *    search index, because both are evaluated before it. Neither is a policy
 *    refusal — one is an outage and the other is a known-stale copy of
 *    authorisation facts — so there is nothing there for an owner to override.
 * 3. It can never be publicly cached. §9.3.2 forbids a public cache directive
 *    on private content, and an override's allow is the most private there is.
 *
 * ## 🛑 Why the reason and the rate limit live in a table
 *
 * A session flag would satisfy "an override exists" and leave nobody able to
 * answer "who read what, and why". And the rate limit is counted from the
 * grants table rather than a cache bucket: a Valkey counter resets on a flush,
 * an eviction or a restart, so "3 per hour" would hold only while the cache
 * happened to be healthy — and the one time the limit matters is an incident,
 * which is also when somebody is restarting things.
 */
final readonly class BreakGlass
{
    /**
     * How long a window stays open.
     *
     * 🛑 §8.12.20 does not give a number, so this one is argued rather than
     * picked: fifteen minutes is §8.13.3's dashboard idle timeout, which is the
     * longest the owner's own session survives unattended. A window outliving
     * the session that opened it would be an override nobody is present for.
     */
    public const int WINDOW_MINUTES = 15;

    /** §8.12.20's limit, in words: "rate-limited to 3/hour". */
    public const int MAX_PER_HOUR = 3;

    /**
     * 🛑 The floor on §8.12.20's "mandatory reason".
     *
     * Mandatory has to mean more than NOT NULL, which a single character
     * satisfies. Forty characters and four distinct words is about one
     * sentence — enough that somebody reading it in six months learns
     * something, and little enough that it is not an obstacle during an
     * incident.
     */
    public const int MIN_REASON = 40;

    public const int MIN_REASON_WORDS = 4;

    /** The column's width, and what keeps the field answerable in a review. */
    public const int MAX_REASON = 500;

    /**
     * @param  RoleResolver  $roles  the actor's roles, which decide whether a
     *                               window may be opened or closed
     * @param  Session  $session  the actor's own session, whose second-factor and
     *                            confirmation stamps a window needs
     * @param  Notifications  $notifications  how the installation's owners hear
     *                                        that a window was opened
     */
    public function __construct(
        private RoleResolver $roles,
        private Session $session,
        private Notifications $notifications,
    ) {}

    /**
     * 🛑 Open a window, or refuse with the precondition that was not met.
     *
     * @param  int|null  $now  injected for tests; `time()` otherwise
     *
     * @throws BreakGlassRefused
     */
    public function open(User $actor, Project $project, string $reason, ?int $now = null): BreakGlassGrant
    {
        $now ??= time();
        $reason = trim($reason);

        /*
         * 🛑 In this order, because the order decides what the owner is told
         * first — and "you are not an installation owner" is more useful than
         * "your reason is too short" to somebody who will never be allowed to
         * do this at all.
         */
        $this->assertOwner($actor);
        $this->assertSecondFactor($actor);
        $this->assertSteppedUp($actor, $now);
        $this->assertReason($actor, $reason);

        $grant = DB::transaction(function () use ($actor, $project, $reason, $now): BreakGlassGrant|BreakGlassRejection {
            /*
             * 🛑 §8.12.20's "3/hour" is counted under this actor's row lock,
             * in the transaction that inserts the grant (C-17).
             *
             * Counted before the transaction, two concurrent requests from one owner
             * could both read two grants and both insert a third, so the limit would be a
             * check-then-act race: three per hour per request rather than per person. The
             * `users` row is the lock because the limit is per person, and
             * every open by this person takes it first, so the second waits
             * for the first to commit and then counts its grant.
             *
             * A refusal is RETURNED, not thrown, so that this transaction
             * commits nothing and releases the lock, and {@see self::refuse()}
             * then audits it outside. Thrown in here, the rollback would take
             * the refusal's own audit record with it, and every refused
             * attempt is audited.
             */
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->value('id');

            $rejection = $this->rateRejection($actor, $project, $now);

            if ($rejection instanceof BreakGlassRejection) {
                return $rejection;
            }

            $grant = new BreakGlassGrant;

            $grant->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'user_id' => $actor->id,
                'reason' => $reason,
                'opened_at' => date('Y-m-d H:i:s.v', $now),
                'expires_at' => date('Y-m-d H:i:s.v', $now + self::WINDOW_MINUTES * 60),
            ])->save();

            Audit::record(
                action: 'authz.break_glass.opened',
                actorType: ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actor->id,
                subjectType: 'break_glass_grant',
                subjectId: $grant->id,
                /*
                 * 🛑 §8.22.5 (RM-520): the grant, never its typed reason. The
                 * reason is free text written under pressure and may name a
                 * person; in the insert-only chain it could never be erased.
                 * The grant row keeps it, and survives erasure as a security
                 * record with the reason overwritten, so the subject id here
                 * leads a review to it for as long as it may be read.
                 */
                payload: [
                    'project' => bin2hex($project->id),
                    'window_minutes' => self::WINDOW_MINUTES,
                ],
            );

            /*
             * 🛑 The window is asked for where a session is read, and a live
             * grant means it is not read (RM-428). Without this an owner who
             * was already reading the project would get no override until their
             * grant ran out, which is most of the window.
             */
            Invalidation::bumpIdentity($project->id, 'break_glass.opened', $project->organisation_id, $actor->id);

            return $grant;
        });

        if ($grant instanceof BreakGlassRejection) {
            $this->refuse($actor, $grant);
        }

        /*
         * 🛑 §8.12.20's "raising an operator alert", outside the transaction.
         *
         * A notification that failed to send must not roll back the audit
         * record of an override that happened — the record is the requirement,
         * and an alert nobody received is a smaller problem than a window
         * nobody can see. The queue retries; the chain cannot be rewritten.
         */
        $this->alert($grant, $actor, $project);

        return $grant;
    }

    /**
     * Close a window early.
     *
     * 🛑 Distinct from letting it expire, and recorded as such: a grant closed
     * deliberately is evidence that somebody was watching, and one that ran its
     * full window is not.
     *
     * @param  BreakGlassGrant  $grant  the window to close; closing a closed one changes nothing
     * @param  User  $actor  the holder, or an installation owner
     * @param  int|null  $now  Unix seconds, for tests; the wall clock otherwise
     *
     * @throws BreakGlassRefused when the actor is neither (`break_glass.not_the_holder`), audited
     */
    public function close(BreakGlassGrant $grant, User $actor, ?int $now = null): void
    {
        /*
         * 🛑 The holder, or any installation owner, and nobody else (C-17).
         *
         * Closing narrows access, which is why it takes no step-up. It does
         * not make it everybody's to do: otherwise any signed-in member of the
         * organisation who could name a grant could end an owner's window in the
         * middle of an incident. The holder may close their
         * own window even after losing the owner role, because closing only
         * ever narrows.
         */
        if ($grant->user_id !== $actor->id
            && ! in_array(Role::InstallationOwner, $this->roles->rolesAnywhere($actor), true)) {
            $this->refuse($actor, BreakGlassRejection::NotTheHolder);
        }

        if ($grant->closed_at !== null) {
            return;
        }

        $now ??= time();

        DB::transaction(function () use ($grant, $actor, $now): void {
            $grant->forceFill(['closed_at' => date('Y-m-d H:i:s.v', $now)])->save();

            Audit::record(
                action: 'authz.break_glass.closed',
                actorType: ActorType::User,
                organisationId: $grant->organisation_id,
                actorId: $actor->id,
                subjectType: 'break_glass_grant',
                subjectId: $grant->id,
                payload: ['closed_early' => true],
            );

            // §8.12.20: closed means closed on the next request, whatever the reader is holding.
            Invalidation::bumpIdentity($grant->project_id, 'break_glass.closed', $grant->organisation_id, $actor->id);
        });
    }

    /**
     * 🛑 The serving path's one question: does this dashboard user hold an open
     * window on this project?
     *
     * Returns the grant's **id** rather than the model, because that is all
     * {@see ReaderContext} carries and all §20.3's log needs — and because a
     * model here would mean a tenancy-scoped query on a path that has no tenant
     * (§8.9.4).
     *
     * 🛑 A raw query for the same reason {@see ReaderSessions}
     * uses one: the global §8.2.1 scope cannot be satisfied on the serving
     * path, and `acrossAllOrganisations()` would be a wider hammer than one
     * `DB::table()` with both keys in its index.
     *
     * 🛑 And the caller must only ask when the session carries a `user_id`. A
     * reader-identity session and an anonymous request can never hold a grant,
     * so asking would be one index seek per request for every reader on the
     * installation to answer a question whose answer is always null.
     *
     * @param  string  $userId  raw 16 bytes
     * @param  string  $projectId  raw 16 bytes
     * @return string|null the grant id, raw 16 bytes
     */
    public function activeFor(string $userId, string $projectId, ?int $now = null): ?string
    {
        return $this->activeForEach($userId, [$projectId], $now)[$projectId] ?? null;
    }

    /**
     * {@see self::activeFor()} for several projects, in one read.
     *
     * @param  string  $userId  raw 16 bytes
     * @param  list<string>  $projectIds  raw 16 bytes each
     * @return array<string, string> the grant id by project id, for each project with an open window
     */
    public function activeForEach(string $userId, array $projectIds, ?int $now = null): array
    {
        $rows = DB::table('break_glass_grants')
            ->select('id', 'project_id')
            ->where('user_id', $userId)
            ->whereIn('project_id', $projectIds)
            ->whereNull('closed_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s.v', $now ?? time()))
            ->orderByDesc('expires_at')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        /*
         * 🛑 §8.12.20 ties the window to an installation owner, so it lasts
         * only while they are one (RM-485). An owner whose account was misused
         * to open a window, and whose role a second owner then removed, kept
         * reading every project they had opened until the windows ran out.
         * §10.8 gives a role change one request; removing the role moves the
         * permission epoch, so the reader is worked out again, and this is
         * where that reaches the window. Asked only when a window is open,
         * which is rare, so the common request pays nothing.
         */
        $user = User::query()->find($userId);

        if (! $user instanceof User || ! in_array(Role::InstallationOwner, $this->roles->rolesAnywhere($user), true)) {
            return [];
        }

        $grants = [];

        foreach ($rows as $row) {
            if (is_string($row->id) && is_string($row->project_id)) {
                // The first is the one that lasts longest.
                $grants[$row->project_id] ??= $row->id;
            }
        }

        return $grants;
    }

    /**
     * Whether to offer this person the control at all (RM-239).
     *
     * Only the first of {@see self::open()}'s preconditions, and only for the
     * dashboard's sake: the page offers the control to installation owners and
     * to nobody else. It decides nothing. {@see self::open()} still checks all
     * five, and a refusal there is what the page shows.
     */
    public function mayOffer(User $actor): bool
    {
        return in_array(Role::InstallationOwner, $this->roles->rolesAnywhere($actor), true);
    }

    /**
     * The windows open on a project now, newest first, for the dashboard
     * (RM-239): an owner in an incident needs to see what is already open, and
     * close it, without calling the route by hand.
     *
     * @return list<BreakGlassGrant>
     */
    public function openOn(Project $project, ?int $now = null): array
    {
        $now ??= time();

        return array_values(BreakGlassGrant::query()
            ->where('project_id', $project->id)
            ->whereNull('closed_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s.v', $now))
            ->orderByDesc('opened_at')
            ->get()
            ->all());
    }

    /** How many windows this person has opened in the last hour. */
    public function openedInTheLastHour(User $actor, ?int $now = null): int
    {
        $now ??= time();

        return DB::table('break_glass_grants')
            ->where('user_id', $actor->id)
            ->where('opened_at', '>', date('Y-m-d H:i:s.v', $now - 3600))
            ->count();
    }

    // ------------------------------------------------------- the preconditions

    /** @throws BreakGlassRefused */
    private function assertOwner(User $actor): void
    {
        /*
         * `rolesAnywhere` with no organisation, which resolves installation
         * scope — an installation owner's assignment is not organisation-bound.
         */
        if (! $this->mayOffer($actor)) {
            $this->refuse($actor, BreakGlassRejection::NotAnInstallationOwner);
        }
    }

    /** @throws BreakGlassRefused */
    private function assertSecondFactor(User $actor): void
    {
        if (! MfaEnforcement::isEnrolled($actor)) {
            $this->refuse($actor, BreakGlassRejection::MfaNotEnrolled);
        }

        /*
         * 🛑 And this session used it (C-17). Enrolment is a fact
         * about the account; §8.12.20's "behind MFA" is about the person at
         * the keyboard. Read from the session, like step-up below, so a
         * caller cannot vouch for it.
         */
        if (! is_int($this->session->get(SessionStamps::SECOND_FACTOR_AT))) {
            $this->refuse($actor, BreakGlassRejection::SecondFactorNotProven);
        }
    }

    /**
     * §8.13.5's five-minute window, read from the session rather than passed in.
     *
     * 🛑 Read here, not accepted as a parameter, and that is what makes it
     * unskippable: a caller who could supply the confirmation time could supply
     * `now()`. The only way to satisfy this is a session that really did
     * confirm a password within the window, which is the fact §8.12.20 asks
     * for.
     *
     * @throws BreakGlassRefused
     */
    private function assertSteppedUp(User $actor, int $now): void
    {
        $confirmedAt = $this->session->get(SessionStamps::CONFIRMED_AT);

        $fresh = is_int($confirmedAt)
            && $now - $confirmedAt < SessionStamps::SENSITIVE_MINUTES * 60;

        if (! $fresh) {
            $this->refuse($actor, BreakGlassRejection::StepUpRequired);
        }
    }

    /** @throws BreakGlassRefused */
    private function assertReason(User $actor, string $reason): void
    {
        if (mb_strlen($reason) > self::MAX_REASON) {
            $this->refuse($actor, BreakGlassRejection::ReasonTooLong);
        }

        /*
         * 🛑 A length AND a word count, because a length alone is satisfied by
         * `aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa`. Distinct words, so
         * `incident incident incident incident` does not pass either — a
         * placeholder that repeats is still a placeholder.
         */
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($reason), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $distinct = count(array_unique(array_filter($words, static fn (string $w): bool => mb_strlen($w) > 1)));

        if (mb_strlen($reason) < self::MIN_REASON || $distinct < self::MIN_REASON_WORDS) {
            $this->refuse($actor, BreakGlassRejection::ReasonTooThin);
        }
    }

    /**
     * Why a window may not open now, or null.
     *
     * 🛑 Asked only under the actor's row lock, inside the transaction that
     * inserts the grant: {@see self::open()} says why.
     */
    private function rateRejection(User $actor, Project $project, int $now): ?BreakGlassRejection
    {
        if ($this->activeFor($actor->id, $project->id, $now) !== null) {
            return BreakGlassRejection::AlreadyOpen;
        }

        if ($this->openedInTheLastHour($actor, $now) >= self::MAX_PER_HOUR) {
            return BreakGlassRejection::RateLimited;
        }

        return null;
    }

    /**
     * 🛑 Record the refusal, then throw.
     *
     * Every refused attempt is audited, not only the successful activations. A
     * sequence of refusals is exactly the signal an operator wants, and it is
     * the signal somebody who has taken an owner's session would produce while
     * working out which precondition they cannot meet.
     *
     * @throws BreakGlassRefused
     */
    private function refuse(User $actor, BreakGlassRejection $rejection): never
    {
        Audit::record(
            action: $rejection->auditAction(),
            actorType: ActorType::User,
            organisationId: null,
            actorId: $actor->id,
            subjectType: 'user',
            subjectId: $actor->id,
        );

        throw BreakGlassRefused::of($rejection);
    }

    /**
     * §8.12.20's operator alert.
     *
     * 🛑 Through {@see Notifications} rather than the mail facade, and the
     * recipient list is gone from here with it. This method used to resolve
     * installation owners itself and fan the notification out directly — one
     * of four places that each decided who hears about something, none of
     * which could consult a subscription, honour an unsubscribe or hold
     * anything for a digest. `ArchitectureTest` now refuses the shape.
     * {@see NotificationEvent::BreakGlassOpened} now carries the audience
     * ({@see NotificationAudience::InstallationOwners}) and this carries the
     * fact.
     */
    private function alert(BreakGlassGrant $grant, User $actor, Project $project): void
    {
        $this->notifications->dispatch(
            event: NotificationEvent::BreakGlassOpened,
            organisationId: $project->organisation_id,
            projectId: $project->id,
            data: [
                'project' => $project->slug,
                'actor' => bin2hex($actor->id),
                'grant' => bin2hex($grant->id),
            ],
            message: new BreakGlassOpened($grant, $actor, $project),
        );
    }
}
