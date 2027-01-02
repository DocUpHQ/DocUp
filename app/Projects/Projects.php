<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Branding\ResolvedFrameAncestors;
use App\Collections\CollectionAlias;
use App\Domains\DefaultSubdomain;
use App\Domains\DomainRefused;
use App\Domains\SharedOrigin;
use App\Models\DomainMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Invalidation;
use App\Unsafe\UnsafeMode;
use App\Versions\ChannelResolver;
use App\Versions\DefaultVersionPointer;
use App\Versions\VersionComparator;
use App\Versions\VersioningScheme;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creating, renaming, re-scoping and deleting projects (§8.2).
 *
 * 🛑 **The one writer of a project.** The invariants a project write has
 * to honour — the slug grammar, the per-organisation uniqueness,
 * §8.12.13's epoch bump on a visibility change — live here rather than in
 * a web controller, so the dashboard and §8.19.1's API meet the same ones.
 *
 * 🛑 {@see self::setVisibility()} was **moved** here out of
 * `ProjectVisibilityController` rather than copied, and that is the whole point
 * of §8.19.1's parity rule. §8.2.10 calls `visibility` the operator's single
 * kill switch and §8.12.13 makes a change to it an access-stopping event
 * needing two epoch bumps in the same transaction. A second implementation
 * behind the API would have been two places to remember the second bump — and
 * the symptom of forgetting it is a project flipped to `members` that goes on
 * serving publicly for the routing snapshot's TTL, which looks exactly like it
 * working.
 */
final class Projects
{
    /**
     * @param  DefaultSubdomain  $subdomains  the one writer of a default
     *                                        subdomain, called by
     *                                        {@see self::create()}
     */
    public function __construct(
        private readonly DefaultSubdomain $subdomains = new DefaultSubdomain,
    ) {}

    /**
     * Create a project.
     *
     * 🛑 `$versioningScheme` is settable **here and nowhere else**, and that
     * is deliberate rather than an omission. §8.6.9's scheme decides how many
     * segments of §7.3's grammar a request consumes, so changing it on a live
     * project changes every URL the project has — which is a redirect
     * decision, not an edit, exactly as {@see self::update()} says of the
     * slug. A project being created has no URLs to keep.
     *
     * The column's writer. `RoutingSnapshotLoader` selects it and five files
     * branch on it, and without a writer every project takes the migration's
     * default. Read the Docs has the same three schemes, so an imported
     * single-version project whose documentation serves at `/install.html`
     * needs the column set, or every one of its URLs would 404 behind a
     * `/en/latest/` prefix it never had.
     *
     * 🛑 The project's default subdomain is written here, in the same
     * transaction (§8.10.2/2, RM-253). The routing snapshot matches a host
     * against `domains` rows, so a project created with no row has no URL at
     * all. Every creation path reaches this method: API v3, both importers,
     * and any dashboard form added later.
     *
     * @param  bool  $defaultSubdomain  false only where the caller gives the
     *                                  project its first mount itself, in the
     *                                  same operation. A Read the Docs
     *                                  subproject is the case: its canonical
     *                                  URL is under its superproject's host
     *                                  (§8.21.2), and a default subdomain
     *                                  created first would take the canonical
     *                                  mode from it.
     * @param  string|null  $id  raw 16 bytes: an id the import preserves (§8.21.3); null mints one
     * @param  string|null  $urlPrefix  §7.3's `[project.url_prefix]`, carried by an import (RM-678);
     *                                  lower-case path segments only
     *
     * @throws ProjectRefused
     * @throws DomainRefused when the default subdomain is refused, such as a
     *                       host another organisation released inside
     *                       §8.10.9's 90 days. Nothing is created then.
     */
    public function create(
        string $organisationId,
        string $slug,
        string $name,
        ?string $description = null,
        AccessLevel $visibility = AccessLevel::Members,
        ?string $actorId = null,
        VersioningScheme $versioningScheme = VersioningScheme::LangAndVersion,
        bool $defaultSubdomain = true,
        ?string $id = null,
        ?string $urlPrefix = null,
    ): Project {
        $this->assertSlugUsable($slug);

        // 🛑 A routing input (§7.3): segments only, so no prefix can carry a
        // dot-segment, a query or an encoded slash into the resolver's path.
        if ($urlPrefix !== null && (strlen($urlPrefix) > 100 || preg_match(self::URL_PREFIX, $urlPrefix) !== 1)) {
            throw ProjectRefused::of(ProjectRejection::SettingRefused, 'url_prefix');
        }
        $this->assertProjectSlotAvailable($organisationId);

        // §8.2.8 (RM-517): a slug a deleted project held stays its own, purge or no purge.
        if (SlugReservations::isReserved($organisationId, $slug)) {
            throw ProjectRefused::of(ProjectRejection::SlugTaken, $slug);
        }

        /*
         * 🛑 §8.1.5's "mechanically force every project public" (A-01),
         * at creation. Forced rather than refused, unlike
         * {@see self::setVisibility()}: the default here is `members`, so a
         * refusal would refuse every project created without a visibility, and
         * the audit row below records the level the project was created with.
         */
        if (UnsafeMode::SingleOrigin->isOn()) {
            $visibility = AccessLevel::Public;
        }

        return DB::transaction(function () use ($organisationId, $slug, $name, $description, $visibility, $actorId, $versioningScheme, $defaultSubdomain, $id, $urlPrefix): Project {
            $project = new Project;

            /*
             * RM-675 (§8.21.3): `--preserve-ids` passes the bundle's id here,
             * so the row is born with it. Changing the key afterwards failed:
             * the default subdomain below already points at the new row, and
             * MySQL refuses to change a parent key that has children.
             */
            if ($id !== null) {
                $project->forceFill(['id' => $id]);
            }

            try {
                $project->forceFill([
                    'organisation_id' => $organisationId,
                    'slug' => $slug,
                    'name' => $name,
                    'description' => $description,
                    'visibility' => $visibility->value,
                    'versioning_scheme' => $versioningScheme->value,
                    'url_prefix' => $urlPrefix,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                /*
                 * 🛑 From the index, not from a prior SELECT. Two provisioning
                 * scripts creating `docs` in one organisation at the same
                 * moment both pass a look-before-you-leap check, and the loser
                 * then gets a 500 for a condition the database stated cleanly.
                 */
                throw ProjectRefused::of(ProjectRejection::SlugTaken, $slug);
            }

            Audit::record(
                action: 'project.created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                /*
                 * 🛑 The visibility is recorded because it is the §8.2.10
                 * decision, and a project created `public` is a different event
                 * from one created `members` however identical the rest looks.
                 */
                payload: ['slug' => $slug, 'visibility' => $visibility->value],
            );

            /*
             * 🛑 §8.10.2/2: "from the moment a project exists". Inside the
             * transaction, so a refused host leaves no project behind with no
             * URL. {@see DefaultSubdomain::ensureFor()} declines without
             * throwing when no documentation apex is configured, or when
             * another organisation already holds the host; the project is
             * then created without one, and is served wherever its
             * organisation mounts it.
             */
            if ($defaultSubdomain) {
                $this->subdomains->ensureFor($project, $actorId);
            }

            /*
             * 🛑 §8.14.16: the `frame-ancestors` its organisation's and the
             * installation's themes give it, from its first response. The
             * value is written only when a theme is published, so a project
             * made after an organisation narrowed it to one origin served the
             * default `'self'` until something was published again (RM-660).
             */
            app(ResolvedFrameAncestors::class)->write($project);

            return $project;
        });
    }

    /**
     * The fields {@see self::update()} may change. Not `slug`, not
     * `visibility`: see there.
     */
    public const array UPDATABLE = [
        'name',
        'description',
        'chrome_mode',
        'notify_old_version',
        'notify_development_version',
        'notify_pull_request',
        'addons_search_takeover',
        'addons_search_selector',
        'version_comparator',
        'pin_channels_to_top',
        'version_order',
        'merge_policy',
        // 🛑 §8.5.10: off by default; turning it on is a project administrator's choice (RM-416).
        'fork_builds_enabled',
        // 🛑 §8.5.22: off by default, for the same reason (RM-845).
        'anonymous_build_logs',
    ];

    /**
     * 🛑 The settings whose audit event records the value, not only the name
     * (RM-416, RM-845). Each opens something to people outside the project:
     * a stranger's commands on the build host (§8.5.10), or the build logs
     * to anybody (§8.5.22). An incident review must read which way one was
     * turned, and a boolean is no free text.
     */
    private const array AUDITED_WITH_VALUE = ['fork_builds_enabled', 'anonymous_build_logs'];

    /** One or more lower-case path segments, with no leading or trailing slash. */
    public const string URL_PREFIX = '#^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:/[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$#';

    /** §8.15.7's three modes. */
    public const array CHROME_MODES = ['injected', 'api_only', 'off'];

    /**
     * §8.7.12's two composition modes, `mount` the default (§10.4's
     * `merge_policy`). RM-367: nothing could set the column, so no project
     * could use `single_pass` however much it needed Antora.
     */
    public const array MERGE_POLICIES = ['mount', 'single_pass'];

    /**
     * 🛑 §8.15.12's takeover selector, by a conservative grammar: a list of
     * compound selectors of type, `#id`, `.class` and `[attr]` or
     * `[attr=value]` parts, joined by descendant, `>`, `+` or `~`. No
     * pseudo-class, no escape, no backslash, nothing a `querySelector` would
     * read as anything but a plain match. The runtime hands this string to
     * `querySelectorAll` on a reader's page, so what an operator can type
     * here is exactly what the page can be made to match, and a grammar this
     * narrow keeps that to elements.
     */
    public const string SELECTOR_GRAMMAR = '/\A'.self::SELECTOR_COMPOUND
        .'(?:(?:\s*[>+~,]\s*|\s+)'.self::SELECTOR_COMPOUND.')*\z/';

    /**
     * One compound selector, never empty: the lookahead is what keeps a bare
     * combinator from matching. A nowdoc, so the pattern reads as written.
     */
    private const string SELECTOR_COMPOUND = <<<'RE'
(?=[A-Za-z*#.\[])(?:[A-Za-z][A-Za-z0-9-]*|\*)?(?:[#.][A-Za-z_-][A-Za-z0-9_-]*|\[[A-Za-z_-][A-Za-z0-9_-]*(?:=(?:'[^'"\\<>\[\]]*'|"[^'"\\<>\[\]]*"|[A-Za-z0-9_-]+))?\])*
RE;

    /**
     * 🛑 The new value of each of {@see self::AUDITED_WITH_VALUE} that moved.
     *
     * @param  list<string>  $applied  the fields this update changed
     * @return array<string, bool>
     */
    private static function valuesOf(Project $project, array $applied): array
    {
        $values = [];

        foreach (self::AUDITED_WITH_VALUE as $field) {
            if (in_array($field, $applied, true)) {
                $values[$field] = (bool) $project->getAttribute($field);
            }
        }

        return $values;
    }

    /**
     * One setting, checked and in the form it is stored.
     *
     * @throws ProjectRefused
     */
    private static function settingValue(Project $project, string $field, mixed $value): mixed
    {
        $refuse = static fn (string $detail): ProjectRefused => ProjectRefused::of(ProjectRejection::SettingRefused, $field.': '.$detail);

        return match ($field) {
            'name' => is_string($value) ? $value : throw $refuse('a string'),
            'description' => $value === null || is_string($value) ? $value : throw $refuse('a string or null'),
            'chrome_mode' => is_string($value) && in_array($value, self::CHROME_MODES, true)
                ? $value
                : throw $refuse('one of '.implode(', ', self::CHROME_MODES)),
            'notify_old_version', 'notify_development_version', 'notify_pull_request',
            'addons_search_takeover', 'pin_channels_to_top', 'fork_builds_enabled',
            'anonymous_build_logs' => is_bool($value) ? $value : throw $refuse('a boolean'),
            'addons_search_selector' => self::selector($value, $refuse),
            'version_comparator' => is_string($value) && VersionComparator::tryFrom($value) !== null
                ? $value
                : throw $refuse('one of '.implode(', ', array_map(
                    static fn (VersionComparator $comparator): string => $comparator->value,
                    VersionComparator::cases(),
                ))),
            'version_order' => self::versionOrder($project, $value) ?? throw $refuse('a list of this project\'s version slugs'),
            'merge_policy' => is_string($value) && in_array($value, self::MERGE_POLICIES, true)
                ? $value
                : throw $refuse('one of '.implode(', ', self::MERGE_POLICIES)),
            default => throw $refuse('not a setting'),
        };
    }

    /**
     * The selector, trimmed; null for none (the documented default applies).
     *
     * @param  \Closure(string): ProjectRefused  $refuse
     *
     * @throws ProjectRefused outside the grammar
     */
    private static function selector(mixed $value, \Closure $refuse): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || strlen($value) > 200) {
            throw $refuse('a selector of at most 200 characters');
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match(self::SELECTOR_GRAMMAR, $trimmed) !== 1) {
            throw $refuse('a selector of type, #id, .class and [attr] parts only');
        }

        return $trimmed;
    }

    /**
     * The order as stored JSON, or null when it names anything that is not a
     * slug of this project. 🛑 A slug the project does not have is refused
     * rather than kept: an order naming another project's version, or a
     * typo, would otherwise sit in the list and silently mean nothing.
     */
    private static function versionOrder(Project $project, mixed $value): ?string
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 500) {
            return null;
        }

        foreach ($value as $slug) {
            if (! is_string($slug)) {
                return null;
            }
        }

        /** @var list<string> $value */
        $slugs = array_values(array_unique($value));

        $known = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->whereIn('slug', $slugs === [] ? [''] : $slugs)
            ->distinct()
            ->pluck('slug')
            ->all();

        if (count($known) !== count($slugs)) {
            return null;
        }

        return json_encode($slugs, JSON_THROW_ON_ERROR);
    }

    /**
     * Change a project's descriptive fields.
     *
     * 🛑 Deliberately cannot change `visibility` or `slug`. Visibility is
     * §8.2.10's kill switch and goes through {@see self::setVisibility()},
     * which bumps two epochs; the slug is in URLs that §8.11 promises to keep
     * resolving, so renaming one is a redirect decision rather than an edit
     * (§8.21.2 holds the Read-the-Docs compatibility case for it).
     *
     * §8.15's per-project reader-chrome settings (RM-55 D1-03) and §8.6.5's
     * ordering (RM-111 A-12) are written here and nowhere else: `chrome_mode`,
     * the three banner toggles, the search takeover and its selector, the
     * comparator, the pin toggle and the explicit order.
     * Each is checked HERE rather than in an endpoint, so the API and the
     * dashboard meet the same refusal.
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws ProjectRefused `project.setting_refused` for a value outside its vocabulary
     */
    public function update(Project $project, array $changes, ?string $actorId = null): Project
    {
        $applied = [];

        foreach (self::UPDATABLE as $field) {
            if (! array_key_exists($field, $changes)) {
                continue;
            }

            $value = self::settingValue($project, $field, $changes[$field]);

            if ($project->getAttribute($field) === $value) {
                continue;
            }

            $project->setAttribute($field, $value);
            $applied[] = $field;
        }

        if ($applied === []) {
            return $project;
        }

        return DB::transaction(function () use ($project, $applied, $actorId): Project {
            $project->save();

            Audit::record(
                action: 'project.updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                /*
                 * The field NAMES, not the values. §8.22.7 classifies a
                 * project description as operator-authored free text and an
                 * audit payload can never be edited (§8.22.5) — so recording
                 * which fields moved answers an incident review's question
                 * without making the audit log a copy of the content.
                 */
                payload: ['fields' => $applied] + self::valuesOf($project, $applied),
            );

            /*
             * 🛑 §8.6.4: `stable` is derived by the same order the flyout
             * shows, and stored, because the serving path reads the stored
             * pointer (§8.9.7, §8.11.5). An order or comparator change that
             * did not re-derive it would leave `stable` and the flyout
             * disagreeing until the next sync — the exact split §8.6.4
             * exists to forbid. The default pointer follows, as it does on
             * every pointer change, and routing is bumped because both are
             * read on the serving path.
             */
            if (array_intersect($applied, ['version_comparator', 'version_order']) !== []) {
                /** @var list<ProjectVersion> $versions */
                $versions = array_values(ProjectVersion::query()->where('project_id', $project->id)->get()->all());

                $channels = (new ChannelResolver)->reconcile($project, $versions);
                (new DefaultVersionPointer)->reconcile($project, $versions, $channels, $actorId);

                Invalidation::bumpRouting(
                    projectId: (string) $project->id,
                    cause: 'version order change',
                    organisationId: (string) $project->organisation_id,
                    actorId: $actorId,
                );
            }

            return $project;
        });
    }

    /**
     * §8.2.10's kill switch (§8.12.13, §8.13.5).
     *
     * 🛑 Both epochs, inside the same transaction (§10.8).
     *
     * §10.8 lists "visibility change" among the four things that bump
     * `authz_epoch`, and §8.12.13 calls a change to this column "an
     * access-stopping event requiring an epoch bump". And `routing_epoch` too,
     * which is the half that is easy to miss: `projects.visibility` is carried
     * in the **routing snapshot**, cached on the routing epoch (§8.9.10).
     * Bumping only the authorisation epoch would re-key the policy cache and
     * leave `EffectiveAccess` deciding against the visibility the snapshot
     * still held — a project flipped to `members` that went on serving publicly
     * for the snapshot's TTL, which is precisely the stale-read-in-the-unsafe-
     * direction §8.12.14 refuses.
     *
     * Returns the project unchanged, and writes nothing, when the level is
     * already the one asked for: an epoch bump invalidates every cached
     * decision for the project, so a no-op write would be a cache flush any
     * caller could trigger in a loop.
     *
     * @throws ProjectRefused under `DOCUP_UNSAFE_SINGLE_ORIGIN`, for any level
     *                        but public (§8.1.5)
     * @throws DomainRefused §8.10.20, when the change would split a shared hostname (RM-229)
     */
    public function setVisibility(Project $project, AccessLevel $level, ?string $actorId = null): Project
    {
        /*
         * 🛑 §8.1.5 (A-01): while `DOCUP_UNSAFE_SINGLE_ORIGIN` is set
         * no project may be made anything but public. The dashboard and the API
         * both write through here, so this is the one place to refuse it.
         */
        if ($level !== AccessLevel::Public && UnsafeMode::SingleOrigin->isOn()) {
            throw ProjectRefused::of(
                ProjectRejection::PublicOnly,
                'DOCUP_UNSAFE_SINGLE_ORIGIN forces every project public (§8.1.5)',
            );
        }

        $was = $project->visibility;

        if ($was === $level) {
            return $project;
        }

        return DB::transaction(function () use ($project, $was, $level, $actorId): Project {
            $project->visibility = $level;

            /*
             * 🛑 §8.6.3's latch (RM-448): "A newly discovered version MUST
             * inherit `private` whenever the project has **ever** had a
             * non-public access rule". `members` is the default, so opening a
             * project is the ordinary way to have a public one, and without this
             * the next branch anybody pushed was published to everyone. Set as
             * the level is left, because until then the level itself is what a
             * new version inherits. Nothing clears it.
             */
            if ($was !== AccessLevel::Public) {
                $project->has_ever_been_guarded = true;
            }

            $project->save();

            // §8.22.4: the mutation and its audit row in one transaction.
            Audit::record(
                action: 'project.visibility.changed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                payload: ['from' => $was->value, 'to' => $level->value],
            );

            Invalidation::bumpAuthz(
                projectId: (string) $project->id,
                cause: 'visibility',
                organisationId: (string) $project->organisation_id,
                actorId: $actorId,
            );

            Invalidation::bumpRouting(
                projectId: (string) $project->id,
                cause: 'visibility',
                organisationId: (string) $project->organisation_id,
                actorId: $actorId,
            );

            // 🛑 §8.10.20: last, so a refusal rolls back everything above.
            SharedOrigin::recheck((string) $project->id);

            return $project;
        });
    }

    /**
     * Soft-delete a project (§8.2, §8.22.8).
     *
     * 🛑 Refused while a domain mount still points at it. §8.9.3's resolver
     * reads the mount and then the project; a project deleted out from under a
     * live mount leaves the resolver holding a mount with nothing behind it,
     * which is a 500 on a reader's URL rather than the 404 the operator
     * intended. Unmounting first is one call and makes the intent explicit.
     *
     * @throws ProjectRefused
     */
    public function delete(Project $project, ?string $actorId = null): void
    {
        $mounts = DomainMount::query()->where('project_id', $project->id)->count();

        if ($mounts > 0) {
            throw ProjectRefused::of(ProjectRejection::StillMounted, $project->slug);
        }

        DB::transaction(function () use ($project, $actorId): void {
            // §8.2.8 (RM-517): the API's deletion reserves the slug as the command's does.
            SlugReservations::reserve($project);
            $project->delete();

            Audit::record(
                action: 'project.deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                payload: ['slug' => $project->slug],
            );

            /*
             * 🛑 Both epochs again, for the reason setVisibility() bumps them:
             * a deleted project must stop being served on the next request, and
             * it is carried in both the routing snapshot and every cached
             * access decision. A soft delete that only hid the row from the
             * dashboard would leave readers served from cache.
             */
            Invalidation::bumpAuthz(
                projectId: (string) $project->id,
                cause: 'project_deleted',
                organisationId: (string) $project->organisation_id,
                actorId: $actorId,
            );

            Invalidation::bumpRouting(
                projectId: (string) $project->id,
                cause: 'project_deleted',
                organisationId: (string) $project->organisation_id,
                actorId: $actorId,
            );
        });
    }

    /**
     * 🛑 The slug grammar, borrowed rather than restated.
     *
     * {@see CollectionAlias::assertUsable()} says in its own docblock that it
     * is pure "which is what lets the dashboard, the API and the Read the Docs
     * importer all ask the same question before they have a row" — a project
     * slug stands in the same path position as a collection alias (§8.2.6's
     * `projects/<alias>/` and §7.3's project prefix), so a second pattern here
     * would be a second answer to one question.
     *
     * The `projects` convention is passed because it is the stricter reading:
     * it additionally reserves the literal `projects` segment, and a project
     * whose slug is `projects` would collide with §8.2.6's convention the day
     * somebody puts it in a collection.
     *
     * @throws ProjectRefused
     */
    private function assertSlugUsable(string $slug): void
    {
        if (! CollectionAlias::isUsable($slug, 'projects')) {
            throw ProjectRefused::of(ProjectRejection::SlugUnusable, $slug);
        }
    }

    /**
     * §8.8.10's projects-per-organisation quota (RM-45, B-22).
     *
     * Live projects only: a soft-deleted project holds its tombstone (§8.22),
     * not a slot, so deleting one frees a slot as an operator would expect.
     * Counted before the insert, as the artifact quotas are. Two creations
     * racing at the limit can both pass, and the quota is a tenant bound,
     * not a security boundary, so one project over is the accepted cost of
     * not locking the organisation row on every create.
     *
     * @param  string  $organisationId  raw 16 bytes
     *
     * @throws ProjectRefused
     */
    private function assertProjectSlotAvailable(string $organisationId): void
    {
        $configured = config('artifacts.quotas.projects_per_organisation');

        if (! is_numeric($configured)) {
            return;
        }

        $limit = (int) $configured;

        // The tenant scope is anonymous, so every scope goes and the
        // soft-delete filter comes back by name.
        $used = Project::query()
            ->withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->whereNull('deleted_at')
            ->count();

        if ($used >= $limit) {
            throw ProjectRefused::of(
                ProjectRejection::QuotaExceeded,
                sprintf('projects per organisation: %d of %d used', $used, $limit),
            );
        }
    }
}
