<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Console\ScheduleLocks;
use App\Features\Features;
use App\Operations\MaintenanceWindow;
use Illuminate\Support\Facades\Schedule;

/*
| §8.22.12's two switches, scheduled unconditionally and refusing internally.
|
| 🛑 No `->when(...)` guard here, deliberately. The command refuses when the
| flag is off and exits SUCCESS, so a default installation runs a no-op; a
| guard in the schedule would put the privacy decision in two places, and the
| one that is easy to get wrong is the one written in a cron expression.
|
| Telemetry weekly: it is an aggregate with bucketed counts, so daily would
| send the same payload seven times to learn nothing. The advisory check daily,
| because the thing it learns is "there is a vulnerability in the version you
| are running" and a week is a long time to not know that.
*/
Schedule::command('docup:telemetry --send')
    ->weeklyOn(2, '04:40')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

Schedule::command('docup:telemetry --advisories')
    ->dailyAt('04:50')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| 🛑 §20.4's closing invariant: "and every flip is audited".
|
| A `.env` flag is not flipped through the application — it is edited on a host
| and the process restarted — so there is no request to attach an event to.
| `docup:unsafe:report` reconciles instead: it compares the posture it observes
| with the last posture the audit log records, and writes an event when they
| differ. `App\Unsafe\UnsafeModes` records what that can and cannot honestly
| mean.
|
| Hourly rather than daily, and this is the whole reason for the cadence: the
| window between runs is the window in which a flag can be opened and closed
| again unaudited. An hour is short enough that doing it deliberately means
| timing a deploy against this schedule; a day is not. The run is two queries
| and usually no writes, so the cadence costs nothing.
|
| Before the anchors, so a flip observed during the day is anchored with it.
*/
Schedule::command('docup:unsafe:report')
    ->hourly()
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_HOURLY)
    ->onOneServer();

/*
|---------------------------------------------------------------------------
| Scheduled work
|---------------------------------------------------------------------------
|
| 🛑 §8.22.1: the daily signed anchors.
|
| An anchor is what closes the one gap a hash chain cannot. A chain detects
| edits by anyone who cannot recompute it — but an attacker with database
| write access and the audit key can rewrite history, recompute every hash
| from the edit forward, and leave a chain that verifies perfectly. A signed
| anchor fixes each day's head hash, so forging one requires `k_audit` at the
| time of the forgery, and the window for undetectable rewriting closes at one
| day.
|
| Which is why this is scheduled rather than left to an operator to remember:
| a skipped day is a day that can be rewritten. `docup:audit:verify` checks
| anchors, so a missing one is visible, but visible-after-the-fact is not the
| same as prevented.
|
| 01:30 UTC, after midnight has safely passed in every timezone the events
| were recorded with — the command anchors YESTERDAY, and §8.22.13 stores all
| timestamps UTC, so there is no ambiguity about which day is finished.
|
| `withoutOverlapping` because a long run must not have a second copy writing
| the same anchors; `onOneServer` because a multi-node installation would
| otherwise race, and only the first insert would win on the
| (chain_key, anchored_on) unique index while the others errored.
*/
Schedule::command('docup:audit:anchor')
    ->dailyAt('01:30')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| 🛑 §8.22.6: the hard purge is MANDATORY, not operator-optional.
|
| A soft delete that is never purged retains personal data indefinitely while
| the product tells people it was erased. Thirty days is the documented erasure
| latency floor, and the number only means anything if something runs — so it
| is scheduled here rather than offered as a command an operator might
| remember.
|
| 03:00 UTC, after the audit anchors, so a purged row's audit event is already
| anchored for the day it was written.
*/
/*
| 🛑§10.9's partition-management job, and the other half of its alerting.
|
| Daily, because `access_decisions` is partitioned by DAY: a sixty-day horizon
| only stays sixty days long if something tops it up, and the day it runs out is
| the day the delivery plane's hottest table starts refusing inserts. The
| `MAXVALUE` catch-all turns that refusal into a degradation, which is why
| §10.9 pairs the two requirements and why this job is loud when it defers.
|
| 🛑 02:40 UTC, twenty minutes BEFORE `docup:purge`. The purge runs
| §20.3's retention, which drops partitions from the oldest end, and the
| ordering means a night where the extension fails does not also spend that
| night shortening the layout from the other side. Extend, then trim.
|
| 🛑 No `->when(...)` guard. The job is a no-op on an installation whose
| horizon is covered — two information_schema queries and an exact emptiness
| test — and the decision about whether a lock may be taken is read from
| `MaintenanceWindow` inside the command, where one place owns it.
|
| 🛑 It is also §20.3's audit-log retention (D2-03), after the
| horizon in the same run: extend, then trim. Both halves run as §8.22.1's
| maintenance principal, and this scheduler is the only service compose gives
| that account's password to, so this entry is where the audit log is retired
| and nowhere else can do it.
*/
/*
| §8.22.10: a feature flag set in `.env` is audited when its value changes
| (RM-805, B34-3). Hourly, so a change is in the log within the hour; each run
| that finds nothing changed writes nothing.
*/
Schedule::call(static fn (): array => app(Features::class)->recordInstallationValues())
    ->name('docup:features:record')
    ->hourly()
    ->withoutOverlapping(ScheduleLocks::LOCK_HOURLY)
    ->onOneServer();

Schedule::command('docup:partitions:maintain')
    ->dailyAt('02:40')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

Schedule::command('docup:purge')
    ->dailyAt('03:00')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| 🛑 §8.5.3's native per-version cron schedules, ticked every minute.
|
| The minute granularity is the schedules' own: an operator writing a
| quarter-hourly expression means every fifteen minutes, and a scheduler
| that looked once an hour would turn that into once an hour without saying
| so.
|
| The command itself is cheap when nothing is due — one indexed query on
| `(enabled, next_run_at)` — so the cost of the granularity is a query a
| minute, which is what `withoutOverlapping` then bounds if a tick ever
| takes longer than one.
|
| 🛑 §8.22.13's DST semantics live in `App\Automation\CronSchedule`, NOT
| here. Laravel's own `->timezone()` would apply to this tick, which runs
| every minute in every timezone; the schedules' timezones are per row.
*/
Schedule::command('docup:schedules:run')
    ->everyMinute()
    ->withoutOverlapping(ScheduleLocks::LOCK_MINUTE_TICK)
    ->onOneServer();

/*
| 🛑 §8.1.3: production refuses to serve beside MailPit or phpMyAdmin, and this
| is what finds them, because no page may wait for a name server (RM-305).
|
| In the background: on a network with no way out each lookup waits for its
| timeout, and the ticks above must not wait with it.
*/
Schedule::command('docup:development-services')
    ->everyMinute()
    ->withoutOverlapping(ScheduleLocks::LOCK_MINUTE_TICK)
    ->onOneServer()
    ->runInBackground();

/*
| 🛑 §10.3: a build whose worker was killed is settled within a few minutes.
|
| Until it is, its version cannot be built again, because the database allows
| one running build of each component (RM-453).
*/
Schedule::command('docup:builds:settle-lost')
    ->everyMinute()
    ->withoutOverlapping(ScheduleLocks::LOCK_MINUTE_TICK)
    ->onOneServer();

/*
| §8.5.3's `ls-remote` poll, for repositories with no working webhook.
|
| 🛑 Every five minutes rather than at the configured interval, because the
| command picks its own batch by oldest-checked-first: a tick that finds
| nothing eligible costs one indexed query, and a tick that finds 4,000
| repositories still only advertises `batch_size` of them. Putting the
| interval in the cron expression instead would make `DOCUP_POLL_BATCH_SIZE`
| and `DOCUP_POLL_INTERVAL_MINUTES` interact in a way neither documents.
*/
Schedule::command('docup:repositories:poll')
    ->everyFiveMinutes()
    ->withoutOverlapping(ScheduleLocks::LOCK_FIVE_MINUTE_TICK)
    ->onOneServer();

/*
| §20's 30-day retention on incoming webhook deliveries.
|
| 🛑 This is what bounds §8.19.3's weaker replay guarantee, so it is
| scheduled for the same reason §8.22.6's purge is: the number in the
| documentation only means something if something runs. See
| `App\Webhooks\DeliveryLedger` for exactly how weak the bound is.
|
| 03:30 UTC, after the hard purge, so the two do not contend for the same
| tables in a large installation.
*/
Schedule::command('docup:webhooks:prune')
    ->dailyAt('03:30')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| 🛑 §8.19.4's retry sweep, every minute.
|
| A failed delivery re-dispatches itself with the backoff delay, so this tick
| normally finds nothing. It exists for the deliveries whose job was LOST — a
| queue flushed during a deploy, a worker killed mid-release, a Valkey restart
| with no persistence. Without it, such a delivery sits `pending` with a past
| `next_attempt_at` and nothing ever looks at it again, which is a silent
| failure of the mechanism §8.19.4 asks for.
|
| Every minute rather than hourly because the first backoff step is 30
| seconds: a sweeper coarser than the schedule it is backing up would turn a
| lost first retry into an hour's delay on the notification an operator most
| wants promptly, which is a build failure.
|
| Cheap when idle — one indexed query on `(state, next_attempt_at)` — and
| `withoutOverlapping` bounds the cost if a tick ever takes longer than one.
*/
Schedule::command('docup:webhooks:deliver')
    ->everyMinute()
    ->withoutOverlapping(ScheduleLocks::LOCK_MINUTE_TICK)
    ->onOneServer();

/*
| 🛑 §8.10.6's daily re-verification.
|
| "Verified domains MUST be re-verified daily with exponential backoff against
| at least two independent resolvers that must agree."
|
| Scheduled rather than offered, for the reason every other entry in this file
| is: a hostname whose DNS was withdrawn keeps serving until something notices,
| and the only thing that notices is this. With nothing running
| `schedule:work`, §8.22.1's audit anchor would never fire in a deployment, and
| the same hole here is a hostname serving after its owner stopped pointing at
| us.
|
| 🛑 Hourly, so that each domain's `next_check_at` decides when it is checked
| (RM-596). Run once a day, a domain checked a second after the run read its
| list was not due the next morning, most domains were checked every second
| day, and the one-hour retry after an inconclusive check waited a day. The
| `--purge` flag folds §8.10.6's 400-day retention into the same run: it reads
| one table this job has just written and would otherwise be another entry
| doing one DELETE.
*/
Schedule::command('docup:domains:verify --purge')
    ->hourlyAt(5)
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_HOURLY)
    ->onOneServer();

/*
|------------------------------------------------------------------------------
| §8.10.17's TLS handshake prober
|------------------------------------------------------------------------------
| 🛑 "A scheduled outbound TLS handshake prober MUST run against every active
| domain at least every six hours, recording expiry, issuer and error,
| **because the proxy never calls the permission endpoint back on issuance
| failure**. Without it there is no issuance-failure observability at all."
|
| That is not a monitoring nicety. §8.10.11's permission endpoint is one-way:
| the proxy asks whether it may issue, DocUp says yes, and nothing ever comes
| back. A refusal from the CA — rate limited, DNS moved, a CAA record, an
| outage — is recorded in the proxy's log and nowhere else, so every table and
| every screen in DocUp shows a healthy domain while every reader gets a TLS
| error. This job is the only thing that closes the loop.
|
| Every six hours rather than daily, because that is the floor the requirement
| sets. §18.20 predicted the interval would have to shorten as lifetimes fall,
| and the 2026-10-26 re-read says not yet: at the 64-day lifetime arriving
| 2027-02-10, two-thirds-of-life renewal still leaves 21 days of slack, and six
| hours is one per cent of it. config/tls.php carries the reasoning and the
| date the claim was checked.
|
| Offset to :30 so it does not start in the same minute as the daily jobs above.
*/
Schedule::command('docup:tls:probe')
    ->cron('30 */6 * * *')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| §8.10.14 (RM-609): the certificates DocUp obtained over ACME itself, renewed
| at two thirds of their life. The guide promised it and nothing ran it, so an
| air-gapped installation's step-ca certificates expired and the sites went
| down. Daily is enough: two thirds of a 64-day certificate leaves 21 days.
| At :45, after the probe, so a renewal it needs is seen on the next probe.
*/
Schedule::command('docup:tls:renew')
    ->dailyAt('03:45')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| §8.12.19's probe of every sign-in method in service (RM-500). Nothing ran it
| but a button, so a provider that went down, or a SAML certificate that
| expired, never made its binding `degraded`: readers met a not-found page
| instead of the 503 naming it, and no operator was told. Five failures in a
| row degrade an active binding, so an outage shows within half an hour;
| doctor's "Sign-in methods" line reports it.
*/
Schedule::command('docup:auth:probe')
    ->everyFiveMinutes()
    ->withoutOverlapping(ScheduleLocks::LOCK_FIVE_MINUTE_TICK)
    ->onOneServer();

/*
|------------------------------------------------------------------------------
| §12.4's reader sessions and §8.12.11's key states
|------------------------------------------------------------------------------
| Four jobs that no request can do, and the last is the one that matters.
|
| Expired sessions, spent handoff codes and long-expired reader credentials
| authorise nothing — §12.4's absolute ceiling is checked on every use, a
| handoff code dies in thirty seconds, and §8.12.16's expiry is checked on the
| request that presents the credential — so sweeping them is housekeeping:
| `docs_sessions` holds one row per reader per project per domain, and
| §8.12.15's session inventory is a security surface an operator has to be able
| to read.
|
| 🛑 The last is not housekeeping. `App\Readers\Grants\KeyState` has four
| states and three of its transitions are **time-based**, so on an installation
| where nobody runs a command a key sits in `retiring` for ever and §17's fourth
| state — the one that means "no longer trusted" — is unreachable. A state
| machine that cannot reach its final state has three states and a comment.
|
| 🛑 Retirement only. `docup:readers:maintain` deliberately does not promote a
| pending key: §8.12.11's keypair mints read access to every private project and
| is verified against a JWKS the edge caches, so every promotion is a moment
| when a stale cache becomes an outage. That stays `docup:readers:rotate`, which
| an operator runs when they mean it.
|
| Hourly rather than daily, because the window it is clearing is measured in
| minutes (§8.12.11's ≤10-minute grant plus one JWKS cache window) and a daily
| job would hold a stood-down key in the published document for most of a day.
*/
Schedule::command('docup:readers:maintain')
    ->hourly()
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_HOURLY)
    ->onOneServer();

/*
| §8.12.22's **nightly** policy linter.
|
| > "a nightly policy linter that re-validates every active rule and alerts on
| > reachability changes"
|
| 🛑 Nightly because the requirement says nightly, and the requirement says
| nightly because what it catches is not a property of the rule. Write-time
| validation already refuses a malformed requirement, a regex path pattern, an
| unsatisfiable tree (§8.12.7) and a binding named as the wrong leaf kind
| (§8.12.17) — and every one of those checks is still true tomorrow. What
| changes overnight is the world the rule points at: a binding deleted, moved
| out of §8.12.3's scope, dropped out of `active`, or re-typed. The rule is then
| still valid, still matches, still consumes §8.12.6's first-match slot, and can
| no longer be satisfied by anybody.
|
| 🛑 **03:20 UTC rather than on the hour**, for the reason `docup:purge` is
| staggered: the audit chain takes one writer per organisation
| ({@see \App\Audit\Audit}), and a linter that alerted at the same moment the
| anchor ran would contend with it for the lock on every installation that has
| both — on the one night something had changed, which is the night the alert
| matters.
|
| 🛑 It runs even on an installation where nobody has written a policy: the
| command's own first query is "every project with a reader policy", which is
| empty and cheap. A schedule conditional on there being work is a schedule that
| silently stops running once somebody deletes their last policy and starts a
| new one.
*/
Schedule::command('docup:policy:lint')
    ->dailyAt('03:20')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| §8.16's indexing pass.
|
| Hourly, for every project. A publish asks for a pass over its own project as
| well (`IndexPublishedProject`), so this is what finds everything else: a
| version pointer that moved, a changed policy, a new extractor, and a pass that
| was lost or failed.
|
| 🛑 What makes a late pass safe rather than merely tolerable is §8.12.21: "a
| project's search MUST be **disabled** while its search generation lags its
| policy generation". So an index that has not caught up with a policy change is
| an outage of search, never a disclosure. A content change without a policy
| change is answered from the previous generation until the pass, for the pages
| that are still published (`SearchUrls`): no reader sees a page they may not
| read, they see yesterday's wording of it.
|
| `withoutOverlapping` because a pass writes a generation and swaps it, and two
| passes over one project would interleave their generations. `onOneServer`
| because a multi-node installation would otherwise run the whole corpus twice.
*/
Schedule::command('docup:search-index')
    ->hourly()
    ->withoutOverlapping(ScheduleLocks::LOCK_HOURLY)
    ->onOneServer();

/*
| §8.16.11's retention sweep.
|
| 🛑 Daily, at 03:40 UTC — after the audit anchors, the purge and the policy
| linter, and staggered off the hour for the same reason they are: the audit
| chain takes one writer per organisation and a sweep contending for it buys
| nothing.
|
| 🛑 The sweep, nightly. §10.9 says `OPTIMIZE TABLE` "rebuilds and therefore
| locks, so it belongs in the maintenance window", and marks the scheduled
| rebuild 🛑. An application cannot choose that window, so the operator
| nominates one with `DOCUP_MAINTENANCE_WINDOW`, and the rebuild is scheduled
| below, inside it. Unset means no window and no rebuild: the command reports
| the reclaimable space every night, so an operator sees it growing toward
| §8.16.11's measured 28% plateau.
*/
Schedule::command('docup:search-retention')
    ->dailyAt('03:40')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| 🛑§10.9's scheduled `OPTIMIZE TABLE`, in the window the operator named.
|
| ADR 0004 makes `search_documents` unpartitionable, so §8.16.11's batched
| deletes plateau at roughly +28% free space rather than reclaiming it. Only a
| rebuild gives the space back, and a rebuild locks.
|
| 🛑 Weekly, on the declared window's own day and time, and guarded by
| `MaintenanceWindow::open()` — which is false on every installation that has
| not nominated one. So this entry exists unconditionally and does nothing
| unconditionally until an operator asks for it, rather than the schedule
| itself being conditional: an entry that is absent cannot be inspected with
| `schedule:list`, and "why does my index never shrink" is a question an
| operator should be able to answer by reading the schedule.
|
| The guard is re-read at due time rather than at boot, because maintenance mode
| counts as a window too and that is a runtime fact.
*/
Schedule::command('docup:search-retention --optimize')
    ->weeklyOn(
        app(MaintenanceWindow::class)->dayOfWeek(),
        app(MaintenanceWindow::class)->startsAt(),
    )
    ->timezone('UTC')
    ->when(static fn (): bool => app(MaintenanceWindow::class)->open())
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| 🛑 The partition repair in the declared window too (RM-804, B31-6). The
| nightly 02:40 run asked only maintenance mode, so a repair waiting for
| DOCUP_MAINTENANCE_WINDOW was deferred, and logged as an error, every night.
| The command now asks MaintenanceWindow itself; this entry runs it when the
| window opens, under the same guard as the search reclaim.
*/
Schedule::command('docup:partitions:maintain')
    ->weeklyOn(
        app(MaintenanceWindow::class)->dayOfWeek(),
        app(MaintenanceWindow::class)->startsAt(),
    )
    ->timezone('UTC')
    ->when(static fn (): bool => app(MaintenanceWindow::class)->open())
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| §8.17.3's salt destruction and §8.17.4's rollup purge, in one job.
|
| 🛑 Daily at 03:50 UTC — after the audit anchors (01:30), the purge (03:00),
| the policy linter (03:20), the webhook prune (03:30) and the search sweep
| (03:40), and staggered off the hour for the reason they all are.
|
| 🛑 `->timezone('UTC')` is load-bearing here in a way it is not for the others.
| §8.17.4 makes the analytics day boundary UTC, and the rotation destroys
| "every salt before today". A scheduler running in `Europe/London` would fire
| this at 02:50 UTC through the summer — still the same UTC day, so harmless —
| but a scheduler in a timezone ahead of UTC would fire it while it was still
| yesterday in UTC, and "destroy every salt before today" would then destroy
| the salt the current UTC day is still hashing with. Every visitor counted so
| far that day would be counted again under a fresh salt.
|
| So the timezone is declared, and `AnalyticsRetention` reads `now('UTC')`
| rather than `now()` as well. Two guards, because the failure is a figure that
| looks plausible.
*/
Schedule::command('docup:analytics-retention')
    ->dailyAt('03:50')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| 🛑 §8.20.4's "artifacts deleted 7 days later".
|
| 04:00 UTC, after `docup:purge` and the retention sweeps (03:20 to 03:50),
| because this one discards bytes they may still have rows referring to —
| and the order that matters is the opposite of the obvious one: a preview
| whose version row was hard-purged first would leave its artifacts behind
| with nothing pointing at them, which is the one state §8.8.9's collector
| cannot distinguish from a build in flight. The telemetry jobs above run
| later, at 04:40 and 04:50; they touch no artifact (RM-808, B24-10).
|
| Daily, not `->hourly()`: a seven-day
| deadline does not need a sixty-minute resolution, and an hourly sweep would
| write a line every hour that an operator then stops reading — which is the
| opposite of what the line is for.
*/
Schedule::command('docup:previews:purge')
    ->dailyAt('04:00')
    ->timezone('UTC')
    ->withoutOverlapping(ScheduleLocks::LOCK_DAILY)
    ->onOneServer();

/*
| §8.18.4's digests.
|
| 🛑 Hourly rather than daily, and that is not an hourly email. The worker asks
| "what is owed now" — an item held under the `daily` cadence becomes due 24
| hours after it was queued, not at midnight — so an hourly tick is what makes
| somebody's digest arrive about a day after their first held event rather than
| whenever the clock next passes a fixed hour. An installation whose worker was
| down overnight owes the digest the moment it comes back, which a `dailyAt()`
| schedule would postpone by up to a day.
|
| Both cadences on the same tick, because the weekly one is the same query with
| a different interval and a second schedule entry would be a second thing to
| remember when a cadence is added to `DigestCadence`.
|
| Cheap when idle: one indexed query on `(digest, sent_at, id)`.
*/
Schedule::command('docup:notifications:digest --cadence=daily')
    ->hourly()
    ->withoutOverlapping(ScheduleLocks::LOCK_HOURLY)
    ->onOneServer();

Schedule::command('docup:notifications:digest --cadence=weekly')
    ->hourly()
    ->withoutOverlapping(ScheduleLocks::LOCK_HOURLY)
    ->onOneServer();
