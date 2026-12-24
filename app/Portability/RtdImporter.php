<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Artifacts\ArtifactReaper;
use App\Auth\Invitations;
use App\Auth\Role;
use App\Auth\Scope;
use App\Collections\CollectionAlias;
use App\Collections\CollectionRefused;
use App\Collections\Collections;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\Hostname;
use App\Models\Collection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\ProjectRefused;
use App\Projects\Projects;
use App\Redirects\RedirectKind;
use App\Redirects\RedirectRefused;
use App\Redirects\Redirects;
use App\Support\Origins;
use App\Versions\DefaultVersionPointer;
use App\Versions\TranslationGroup;
use App\Versions\VersioningScheme;
use App\Versions\VersionOperations;
use App\Versions\VersionRefused;
use Illuminate\Support\Facades\DB;

/**
 * §8.21.1: Read the Docs, translated into DocUp, in one place.
 *
 * > §17 Phase 34: "A migrating team keeps its URLs, and anyone can leave."
 *
 * 🛑 **This is the only translator, and it writes nothing itself.** Every row
 * it produces goes through the service that owns that row —
 * {@see Projects::create()}, {@see VersionOperations::create()},
 * {@see DefaultVersionPointer::set()}, {@see Redirects::create()},
 * {@see Collections::attach()}, {@see Domains::add()},
 * {@see Invitations::issue()} — so an import is subject to every refusal an
 * operator typing the same thing by hand would meet. An importer with its own
 * inserts is how a migration produces rows the product cannot have produced:
 * a version slug §8.6.6 reserves, a redirect §8.11.2 refuses, a mount
 * §8.12.8 would have called a widening. Those refusals are the point, not an
 * obstacle, which is why each is caught per item and reported rather than
 * worked around.
 *
 * ## 🛑 Why a dry run is a real run that is rolled back
 *
 * Every other `--dry-run` in this codebase branches on the flag and skips the
 * write (`ReaderProvisioning`, where the
 * point is *not* to emit 1,400 audit rows). This one does the opposite: it
 * runs the whole import inside a transaction and rolls it back. A migration's
 * dry run exists to answer "what will refuse?", and a dry run that skips the
 * writes cannot answer that — it would have to reimplement §8.6.6's slug
 * rules, §8.11.2's pattern rules and §8.12.8's exposure lattice in order to
 * predict them, and that second implementation is exactly how a dry run comes
 * to disagree with the run it was supposed to rehearse.
 *
 * The cost is honest and stated: a rolled-back run still consumes the source's
 * rate limit, still mints invitation tokens that are then discarded, and still
 * moves `AUTO_INCREMENT` counters. None of those is observable in the data.
 */
final readonly class RtdImporter
{
    /** Hosts whose documentation URLs are Read the Docs' own, not a custom domain. */
    private const RTD_HOSTS = ['readthedocs.io', 'readthedocs.org', 'readthedocs.com', 'readthedocs-hosted.com'];

    /**
     * §8.2.6 refusals that mean "this alias, not this subproject".
     *
     * 🛑 Read from `CollectionRejection`'s own identifiers rather than
     * matched on the word "alias": `collection.alias_taken` and
     * `collection.already_member` both carry the column name in their message,
     * and a looser match tells an operator to
     * rename an alias that is not the problem. Listing the four cases means a
     * fifth one added later is reported rather than silently worked around.
     *
     * @var list<string>
     */
    private const ALIAS_REFUSALS = [
        'collection.alias_malformed',
        'collection.alias_reserved',
        'collection.alias_collides_with_version',
        'collection.alias_taken',
    ];

    /**
     * 🛑 `VersionOperations` is injected rather than defaulted, because it
     * needs an {@see ArtifactReaper} — §8.6.7's wipe and
     * §8.8.9's collector are two callers of one operation. So this class is
     * resolved from the container, never `new`ed.
     */
    public function __construct(
        private VersionOperations $versions,
        private Projects $projects = new Projects,
        private DefaultVersionPointer $pointer = new DefaultVersionPointer,
        private TranslationGroup $translations = new TranslationGroup,
        private Redirects $redirects = new Redirects,
        private Collections $collections = new Collections,
        private Domains $domains = new Domains,
        private Invitations $invitations = new Invitations,
    ) {}

    /**
     * Import one Read the Docs project, with whatever hangs off it.
     *
     * @param  string  $slug  the Read the Docs project slug
     *
     * @throws PortabilityRefused when the source cannot be read at all
     */
    public function import(
        Organisation $organisation,
        string $slug,
        RtdSource $source,
        ImportOptions $options = new ImportOptions,
    ): ImportReport {
        RtdSlug::assert($slug);

        $report = new ImportReport($source->describe(), $organisation->slug, $options->dryRun);

        // 🛑 RM-673: every read before the transaction opens, so it lasts seconds, not minutes.
        $source = PrefetchedRtdSource::fetch($source, $slug, $options);

        /*
         * 🛑 One transaction for the whole import, dry run or not. A partial
         * import is the worst outcome available: the operator points DNS at
         * an installation holding half a project and cannot tell which half.
         * `DB::transaction` would commit on success, so the rollback is
         * explicit and the dry-run path throws its own sentinel to reach it.
         */
        DB::beginTransaction();

        try {
            $this->walk($organisation, $slug, $source, $options, $report);
        } catch (\Throwable $failure) {
            DB::rollBack();

            throw $failure;
        }

        if ($options->dryRun) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $report;
    }

    /**
     * The superproject, its translations, then everything that hangs off it.
     *
     * Order matters in one place and it is stated here: subprojects are
     * attached **after** the superproject has a canonical mount, because
     * {@see Collections::attach()} derives the member's path prefix from the
     * parent's mount and refuses with `collection.parent_not_mounted` when
     * there is none. {@see Projects::create()} gives the superproject that
     * mount, its default subdomain, as it creates it. A subproject is created
     * without one, so its canonical URL stays under the superproject's host,
     * where Read the Docs served it (§8.21.2).
     */
    private function walk(
        Organisation $organisation,
        string $slug,
        RtdSource $source,
        ImportOptions $options,
        ImportReport $report,
    ): void {
        $parent = $this->importOne($organisation, $source->project($slug), $source, $options, $report);

        if ($parent === null) {
            return;
        }

        if (! $options->includeSubprojects) {
            return;
        }

        $subprojects = $source->subprojects($slug);

        if ($subprojects === []) {
            return;
        }

        $this->importSubprojects($organisation, $parent, $subprojects, $source, $options, $report);
    }

    /**
     * One Read the Docs project becomes one DocUp project.
     *
     * Returns null when the project itself could not be created, which is the
     * only failure that stops the walk — everything below a project is
     * reported and skipped.
     */
    private function importOne(
        Organisation $organisation,
        RtdProject $rtd,
        RtdSource $source,
        ImportOptions $options,
        ImportReport $report,
        bool $isSubproject = false,
    ): ?Project {
        try {
            $project = $this->projects->create(
                organisationId: $organisation->id,
                slug: RtdSlug::assert($options->slugFor($rtd->slug)),
                name: $rtd->name,
                actorId: $options->actorId,
                versioningScheme: $rtd->scheme(),
                defaultSubdomain: ! $isSubproject,
            );
        } catch (ProjectRefused|PortabilityRefused|DomainRefused $refused) {
            $report->finding($rtd->slug, 'not imported: '.$refused->identifier());

            return null;
        }

        $versions = $this->importVersions($project, $rtd, $source, $options, $report);

        if ($options->includeTranslations && $rtd->scheme() === VersioningScheme::LangAndVersion) {
            $this->importTranslations($project, $rtd, $source, $options, $report);
        }

        $this->pointAtDefault($project, $rtd, $versions, $report);
        $this->importRedirects($project, $rtd, $source, $report, $options->actorId);

        /*
         * 🛑 Not for a subproject, and not as a tidy-up. Read the Docs states
         * plainly that "adding a custom domain to a subproject is not
         * allowed", so a subproject's `urls.documentation` carries the
         * *superproject's* host — the only domain evidence the API exposes.
         * Claiming it again would give the operator two pending rows and two
         * verification tokens for one hostname, and verifying either would
         * leave the other as a stray claim on a host they already own.
         */
        if (! $isSubproject) {
            $this->claimDomain($organisation, $rtd, $options, $report);
        }

        $this->inviteMaintainers($organisation, $project, $rtd, $options, $report);

        /*
         * 🛑 §8.2.10, §8.6.3 — who may read it is the operator's decision, and
         * the source having been public does not make it for them. Said out
         * loud, because until they do every old URL is a 404 to a reader.
         */
        $report->finding(
            $rtd->slug,
            'imported private, so no old URL works for a reader yet: make the project public, publish its pages, '
                .'then make each version public',
        );

        $report->project([
            'rtd' => $rtd->slug,
            'project' => $project->slug,
            'versioning_scheme' => $rtd->scheme()->value,
            'language' => $rtd->language,
            'versions' => count($versions),
            'default_version' => $rtd->defaultVersion,
            'repository' => $rtd->repositoryUrl,
        ]);

        return $project;
    }

    /**
     * Read the Docs versions become DocUp versions in the project's language.
     *
     * @return array<string, ProjectVersion> by Read the Docs slug
     */
    private function importVersions(
        Project $project,
        RtdProject $rtd,
        RtdSource $source,
        ImportOptions $options,
        ImportReport $report,
    ): array {
        $created = [];

        foreach ($source->versions($rtd->slug) as $version) {
            if (! $version->isImportable()) {
                /*
                 * 🛑 A `type=external` version is a pull-request build, which
                 * §8.20 models as a preview and
                 * {@see VersionOperations::create()} refuses outright with
                 * `version.kind_not_creatable`. Skipped silently rather than
                 * reported: a project with 300 open pull requests would
                 * otherwise produce 300 findings for a decision the operator
                 * has no part in.
                 */
                continue;
            }

            try {
                $created[$version->slug] = $this->versions->create(
                    project: $project,
                    slug: $version->slug,
                    kind: $version->docupKind(),
                    language: $rtd->language,
                    active: $version->active,
                    listed: ! $version->hidden,
                    actorId: $options->actorId,
                );
            } catch (VersionRefused $refused) {
                $report->finding(
                    $rtd->slug.'@'.$version->slug,
                    'version not imported: '.$refused->identifier().'; its URLs will 404',
                );
            }
        }

        return $created;
    }

    /**
     * §8.6.12: each Read the Docs translation project becomes versions here.
     *
     * 🛑 The translation's versions are created in **this** project under the
     * translation's language code, and then grouped — which is the whole of
     * §8.6.12's rejection of Read the Docs' model. A sibling project per
     * language is what duplicates the domain, the redirects and the
     * maintainers, so none of those is imported from a translation: they
     * belong to the project the translation is of.
     */
    private function importTranslations(
        Project $project,
        RtdProject $rtd,
        RtdSource $source,
        ImportOptions $options,
        ImportReport $report,
    ): void {
        foreach ($source->translations($rtd->slug) as $translation) {
            if ($translation->language === $rtd->language) {
                $report->finding(
                    $translation->slug,
                    'declared a translation of '.$rtd->slug.' but reports the same language ('
                        .$rtd->language.'); skipped, because two versions cannot share a language in one group',
                );

                continue;
            }

            $siblings = [];

            foreach ($source->versions($translation->slug) as $version) {
                if (! $version->isImportable()) {
                    continue;
                }

                try {
                    $siblings[$version->slug] = $this->versions->create(
                        project: $project,
                        slug: $version->slug,
                        kind: $version->docupKind(),
                        language: $translation->language,
                        active: $version->active,
                        listed: ! $version->hidden,
                        actorId: $options->actorId,
                    );
                } catch (VersionRefused $refused) {
                    $report->finding(
                        $translation->slug.'@'.$version->slug,
                        'translated version not imported: '.$refused->identifier(),
                    );
                }
            }

            $this->groupTranslations($project, $rtd->language, $translation, $siblings, $options, $report);
        }
    }

    /**
     * Put each translated version in a group with its same-slug original.
     *
     * A translation whose slug has no counterpart in the original language is
     * left ungrouped rather than guessed at: §8.6.12's group means "the same
     * documentation", and `hreflang` built from a guess tells a search engine
     * that two different pages are alternates of each other.
     *
     * @param  array<string, ProjectVersion>  $siblings
     */
    private function groupTranslations(
        Project $project,
        string $originalLanguage,
        RtdProject $translation,
        array $siblings,
        ImportOptions $options,
        ImportReport $report,
    ): void {
        foreach ($siblings as $slug => $version) {
            $original = ProjectVersion::query()
                ->where('project_id', $project->id)
                ->where('language', $originalLanguage)
                ->where('slug', $slug)
                ->first();

            if (! $original instanceof ProjectVersion) {
                $report->finding(
                    $translation->slug.'@'.$slug,
                    'imported as a '.$translation->language.' version with no counterpart in the '
                        .'original language, so it is not in a translation group and emits no hreflang',
                );

                continue;
            }

            try {
                $this->translations->group([$original, $version], $options->actorId);
            } catch (VersionRefused $refused) {
                $report->finding($translation->slug.'@'.$slug, 'not grouped: '.$refused->identifier());
            }
        }
    }

    /**
     * §8.6.14: point the project at the version Read the Docs defaulted to.
     *
     * 🛑 Read the Docs' `default_version` is a version **slug**, usually
     * `stable` or `latest`, and those are legal version slugs here rather
     * than computed channels — so the pointer is set to the row with that
     * slug when one was imported. {@see VersionOperations::create()} has
     * already reconciled §8.6.4's channels, so this overrides a computed
     * choice with the operator's stated one.
     *
     * @param  array<string, ProjectVersion>  $versions
     */
    private function pointAtDefault(
        Project $project,
        RtdProject $rtd,
        array $versions,
        ImportReport $report,
    ): void {
        if ($rtd->defaultVersion === null) {
            return;
        }

        $target = $versions[$rtd->defaultVersion] ?? null;

        if (! $target instanceof ProjectVersion) {
            $report->finding(
                $rtd->slug,
                'default version "'.$rtd->defaultVersion.'" was not imported, so the project points '
                    .'at the version §8.6.4 computed instead',
            );

            return;
        }

        try {
            $this->pointer->set($project->fresh() ?? $project, $target);
        } catch (VersionRefused $refused) {
            $report->finding($rtd->slug, 'default version not set: '.$refused->identifier());
        }
    }

    /**
     * §8.11.2: each Read the Docs redirect becomes one or two rules, or a finding.
     *
     * 🛑 **Sorted by Read the Docs' position, then appended without one.**
     * §8.11.3 evaluates rules in `position` order and §10 makes
     * `(project_id, position)` unique, while Read the Docs' `position` is a
     * 0-based ordering hint it does not enforce uniqueness on — and one of its
     * redirects can become *two* rules here, since a wildcard-free redirect
     * matches with and without a trailing slash. Passing the source's number
     * through would therefore collide with itself and report
     * `redirect.position_refused` for a number the operator never typed.
     * Sorting first and letting {@see Redirects::create()} append preserves
     * the only thing that was ever meaningful: the relative order.
     */
    private function importRedirects(
        Project $project,
        RtdProject $rtd,
        RtdSource $source,
        ImportReport $report,
        ?string $actorId,
    ): void {
        $ordered = $source->redirects($rtd->slug);

        if ($ordered === null) {
            $report->finding(
                $rtd->slug,
                'redirects not imported: Read the Docs shows them only to a signed-in maintainer of the project. '
                    .'If it has any, set DOCUP_RTD_TOKEN to a maintainer\'s token and import again, or their old URLs will 404',
            );

            return;
        }

        usort($ordered, static fn (RtdRedirect $a, RtdRedirect $b): int => $a->position <=> $b->position);

        foreach ($ordered as $redirect) {
            $mapped = $redirect->toDocup();

            if ($mapped === []) {
                $report->finding(
                    $rtd->slug.' redirect #'.($redirect->pk ?? 0),
                    'not imported: '.$redirect->reasonUnimportable(),
                );

                continue;
            }

            foreach ($mapped as $rule) {
                try {
                    $created = $this->redirects->create(
                        project: $project,
                        kind: $rule->kind,
                        from: $rule->from,
                        to: $rule->to,
                        status: $rule->status,
                        forced: $rule->forced,
                        description: $rule->description,
                        actorId: $actorId,
                    );
                } catch (RedirectRefused $refused) {
                    $report->finding(
                        $rtd->slug.' redirect #'.($redirect->pk ?? 0),
                        $rule->from.' → '.$rule->to.' refused: '.$refused->identifier(),
                    );

                    continue;
                }

                /*
                 * 🛑 Switched off here too, when it was there (RM-674, §8.21.1).
                 * create() always switches a rule on, so a redirect a team had
                 * turned off on Read the Docs sent readers away again after
                 * the move, and the report said nothing.
                 */
                if (! $redirect->enabled) {
                    $this->redirects->setEnabled($created, false, $actorId);
                    $report->finding($rtd->slug.' redirect #'.($redirect->pk ?? 0), 'imported switched off, as it was on Read the Docs');
                }

                if ($rule->note !== null) {
                    $report->finding($rtd->slug.' redirect #'.($redirect->pk ?? 0), $rule->note);
                }
            }
        }
    }

    /**
     * §8.10.4: the custom domain arrives as a claim nobody has proven.
     *
     * 🛑 **An imported domain is never mounted.** §8.10.4 forbids serving any
     * byte for a custom hostname before proof of control, and a migration is
     * precisely when that matters: the host is still pointed at Read the Docs
     * while the operator is testing here, and an installation that mounted it
     * on the strength of an API response would be claiming a hostname on
     * somebody else's evidence. {@see Domains::add()} creates it `pending`
     * with a fresh verification token, which is the whole intent.
     *
     * The domain is also found rather than read: 🛑 Read the Docs API v3 has
     * **no endpoint that lists a project's custom domains** at all, so
     * `urls.documentation`'s host is the only evidence available.
     */
    private function claimDomain(
        Organisation $organisation,
        RtdProject $rtd,
        ImportOptions $options,
        ImportReport $report,
    ): void {
        $hosts = $options->extraDomains;

        $own = $this->customHostOf($rtd);

        if ($own !== null) {
            $hosts[] = $own;
        }

        foreach (array_unique($hosts) as $host) {
            try {
                $domain = $this->domains->add($organisation->id, $host);
            } catch (DomainRefused $refused) {
                $report->finding($host, 'domain not claimed: '.$refused->identifier());

                continue;
            }

            $report->finding(
                $domain->host,
                'claimed as an UNVERIFIED domain and is serving nothing; publish the verification '
                    .'record and verify it before moving DNS',
            );
        }
    }

    /** The host in `urls.documentation`, when it is not one of Read the Docs' own. */
    private function customHostOf(RtdProject $rtd): ?string
    {
        if ($rtd->documentationUrl === null) {
            return null;
        }

        $host = Origins::normalise($rtd->documentationUrl);

        if ($host === '' || ! Hostname::isUsable($host)) {
            return null;
        }

        foreach (self::RTD_HOSTS as $theirs) {
            if ($host === $theirs || str_ends_with($host, '.'.$theirs)) {
                return null;
            }
        }

        return $host;
    }

    /**
     * §8.21.1's maintainers, for the ones the operator gave an address.
     *
     * 🛑 **Read the Docs API v3 carries no email address anywhere**, for any
     * user, on any endpoint — `users` is a list of usernames. So "maintainers
     * → invitations" cannot be satisfied from the source alone, and the gap
     * is reported per username rather than papered over: an invitation sent
     * to a guessed address is an access grant sent to a stranger.
     */
    private function inviteMaintainers(
        Organisation $organisation,
        Project $project,
        RtdProject $rtd,
        ImportOptions $options,
        ImportReport $report,
    ): void {
        foreach ($rtd->maintainers as $username) {
            $email = $options->emailFor($username);

            if ($email === null || $options->invitedBy === null) {
                // The remedy is the option's own syntax, `username:address`
                // (ImportRtdCommand::pairs()). An `=` here sent operators to a
                // value the command ignores with a warning (RM-273).
                $report->finding(
                    $rtd->slug,
                    'maintainer "'.$username.'" was not invited: Read the Docs publishes no email '
                        .'address, so pass --maintainer='.$username.':someone@example.com',
                );

                continue;
            }

            [$invitation, $code] = $this->invitations->issue(
                organisation: $organisation,
                email: $email,
                role: Role::ProjectMaintainer,
                invitedBy: $options->invitedBy,
                scope: Scope::Project,
                scopeId: $project->id,
            );

            // RM-61: the plaintext code is returned once and never stored, so
            // the report is the only place the link can go.
            $report->invitation(
                $rtd->slug,
                $username,
                $email,
                route('invitations.show', ['code' => $code]),
                $invitation->expires_at?->toJSON(),
            );
        }
    }

    /**
     * §8.2.5: Read the Docs subprojects become one collection of members.
     *
     * 🛑 The alias is preserved verbatim and the convention is `projects`,
     * because together they reproduce Read the Docs' `/projects/<alias>/` URL
     * exactly — which is the phase's whole point. §8.2.6's other convention
     * would serve the member at `/<alias>/`, a URL no reader has.
     *
     * @param  list<RtdSubproject>  $subprojects
     */
    private function importSubprojects(
        Organisation $organisation,
        Project $parent,
        array $subprojects,
        RtdSource $source,
        ImportOptions $options,
        ImportReport $report,
    ): void {
        try {
            $collection = $this->collections->create(
                organisationId: $organisation->id,
                slug: $this->collectionSlugFor($parent),
                name: $parent->name,
                parent: $parent,
                prefixConvention: 'projects',
                actorId: $options->actorId,
            );
        } catch (CollectionRefused $refused) {
            $report->finding($parent->slug, 'subprojects not imported: '.$refused->identifier());

            return;
        }

        foreach ($subprojects as $index => $subproject) {
            $child = $this->importOne(
                $organisation,
                $subproject->child,
                $source,
                $options,
                $report,
                isSubproject: true,
            );

            if ($child === null) {
                continue;
            }

            try {
                $this->collections->attach(
                    collection: $collection,
                    project: $child,
                    alias: $subproject->alias,
                    position: $index,
                    actorId: $options->actorId,
                );
            } catch (CollectionRefused $refused) {
                $this->attachElsewhereAndRedirect(
                    $collection,
                    $parent,
                    $child,
                    $subproject->alias,
                    $index,
                    $refused,
                    $options,
                    $report,
                );

                continue;
            }

            $report->collection($collection->slug, $subproject->alias, $child->slug);
        }
    }

    /**
     * §8.21.2's generated redirect, for an alias §8.2.6 will not mount.
     *
     * > §8.21.2: "The importer MUST preserve URL compatibility, generating
     * > redirects for `/projects/<alias>/` subproject paths **where they are
     * > not expressible as a domain-mount prefix**."
     *
     * 🛑 That clause is about a small, real set: an alias Read the Docs
     * allowed and §8.2.6 refuses — `page`, `projects` and the two reserved
     * first segments, a name that collides with one of the parent's own
     * version slugs, or one already taken by another member. The subproject
     * exists either way; what is at stake is whether the inbound links to it
     * still land.
     *
     * So the member is mounted at a **derived** alias and a prefix rule is
     * generated from the original path to the new one. Both paths are under
     * the parent's own mount, so the rule is root-relative and same-origin —
     * §8.11.2 refuses an absolute target to a host nobody has proven, and a
     * subproject on another host is exactly such a target.
     *
     * A refusal that is not about the alias (a cross-tenant project, a parent
     * that is also the member, an unmounted parent) is reported and not
     * worked around: those are not "not expressible as a prefix", they are
     * wrong, and a redirect would point at a URL that still does not serve.
     */
    private function attachElsewhereAndRedirect(
        Collection $collection,
        Project $parent,
        Project $child,
        string $alias,
        int $index,
        CollectionRefused $refused,
        ImportOptions $options,
        ImportReport $report,
    ): void {
        $subject = $parent->slug.'/projects/'.$alias;

        if (! in_array($refused->identifier(), self::ALIAS_REFUSALS, true)) {
            $report->finding(
                $subject,
                'not attached: '.$refused->identifier().'; the subproject exists but its URL does not',
            );

            return;
        }

        $fallback = $this->fallbackAliasFor($alias);

        try {
            $this->collections->attach(
                collection: $collection,
                project: $child,
                alias: $fallback,
                position: $index,
                actorId: $options->actorId,
            );
        } catch (CollectionRefused $second) {
            $report->finding(
                $subject,
                'not attached at "'.$alias.'" ('.$refused->identifier().') nor at "'.$fallback
                    .'" ('.$second->identifier().'); this URL will not resolve',
            );

            return;
        }

        $convention = $collection->prefixSegments();
        $segment = $convention === [] ? '' : '/'.implode('/', $convention);

        try {
            $this->redirects->create(
                project: $parent,
                kind: RedirectKind::Prefix,
                from: $segment.'/'.$alias.'/:splat',
                to: $segment.'/'.$fallback.'/:splat',
                status: 301,
                description: '§8.21.2: "'.$alias.'" is not usable as a mount prefix here ('
                    .$refused->identifier().'), so the Read the Docs URL is kept by redirect',
                actorId: $options->actorId,
            );
        } catch (RedirectRefused $rejected) {
            $report->finding(
                $subject,
                'mounted at "'.$fallback.'" but the redirect from the original path was refused: '
                    .$rejected->identifier().'; inbound links to the old URL will 404',
            );

            $report->collection($collection->slug, $fallback, $child->slug);

            return;
        }

        $report->collection($collection->slug, $fallback, $child->slug);
        $report->finding(
            $subject,
            'mounted at "'.$fallback.'" because §8.2.6 refuses "'.$alias.'" ('
                .$refused->identifier().'); a 301 from the original path was generated, so the '
                .'Read the Docs URL still resolves',
        );
    }

    /**
     * A derived alias §8.2.6 will accept.
     *
     * `-docs` rather than a number, because the alias appears in the URL a
     * reader sees and `/projects/page-docs/` reads as a decision where
     * `/projects/page-2/` reads as a mistake. Truncated so the suffix cannot
     * push it past §8.2.6's 64 characters, which would turn one refusal into
     * a different one.
     */
    private function fallbackAliasFor(string $alias): string
    {
        return mb_substr($alias, 0, 58).'-docs';
    }

    /**
     * A collection slug that cannot be refused for the parent's own name.
     *
     * The collection's slug is operator-facing and appears in **no** URL —
     * §8.2.6 builds a member's path from the parent's mount, the convention
     * segment and the alias — so it can be adjusted freely. It is still
     * validated under the stricter `alias` reading by
     * {@see Collections::create()}, which refuses a language-code-shaped name;
     * a project legitimately called `fr` would otherwise lose every
     * subproject to a check about a string no reader ever sees.
     */
    private function collectionSlugFor(Project $parent): string
    {
        if (CollectionAlias::isUsable($parent->slug, 'alias')) {
            return $parent->slug;
        }

        return mb_substr($parent->slug, 0, 52).'-subprojects';
    }
}
