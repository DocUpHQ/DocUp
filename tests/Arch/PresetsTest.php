<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);
use Illuminate\Console\Command;
use Pest\Arch\Repositories\ObjectsRepository;
use Tests\Support\SharedSyntaxTrees;

/*
| SPEC 9.4 baseline gate: the four named architecture presets.
|
| These catch a different class of problem from tests/Arch/ArchitectureTest.php.
| The presets catch sloppiness - a debug call left in, a global, a weak
| comparison. The bespoke suite catches DocUp's own invariants, which no preset
| could know about. Both are required; neither substitutes for the other.
*/

/*
| 🛑 Release what the presets parsed once this file's tests have run.
|
| The presets read every file under app/ and database/, and pest-plugin-arch
| keeps each file's whole syntax tree in a process-wide singleton for as long as
| the process lives. `php artisan test` runs the whole suite in one process, so
| without this every later test runs on top of trees that no later test reads.
|
| Measured once: 590 MB is in use when this file's tests end,
| and dropping the singleton takes it back to 71 MB, so the trees are about
| 520 MB. Before this release existed, the full suite died at phpunit.xml's
| 768M in the file after this one. phpunit.xml records the limit, when it was raised and why,
| and why the Arch suite runs first.
|
| The property is the plugin's own, so an upgrade can rename it. If one does,
| ReflectionProperty throws, and this file and SuiteOrderTest fail by name;
| the memory does not quietly come back.
*/
$release = static function (): void {
    (new ReflectionProperty(ObjectsRepository::class, 'instance'))->setValue(null, null);
    SharedSyntaxTrees::release();

    // The trees hold a few dozen reference cycles; collect them now rather
    // than whenever the collector's adaptive threshold next comes round.
    gc_collect_cycles();

    // 🛑 And hand the freed chunks back. PHP's allocator keeps freed memory
    // cached for reuse, and `memory_get_peak_usage(true)` counts that cache.
    // Without this, the Search exit criterion that runs much later measured
    // the presets' 650 MB high-water mark as its own indexer's peak (583 MiB
    // against a 256 MiB budget), and the suite died two tests after it.
    gc_mem_caches();
};

// One copy of each file's tree, where the Laravel preset held two. Loaded as
// the gate loads it, this file peaked at 869 MiB before and 517 MiB after.
beforeEach(function (): void {
    SharedSyntaxTrees::install();
});

afterAll($release);

/*
| 🛑 And after any test that leaves more than this in use (RM-362).
|
| The plugin caches by the namespace a rule names, so `App`, `App\Http` and
| `App\Http\Controllers` each keep their own copy of the same trees until
| the file ends. The source grew until that total alone was 800 MB, and a shard
| that had loaded its test files died at phpunit.xml's limit, which that file
| says to answer by holding less and not by raising it.
|
| A rule over what was released parses it again, so the budget is above the
| 360 MB that the whole of App takes once, and the file is no slower. The
| Laravel preset asks for App in two ways, and SharedSyntaxTrees gives it one
| copy for both.
*/
const PRESET_TREES_BUDGET_BYTES = 512 * 1024 * 1024;

afterEach(function () use ($release): void {
    if (memory_get_usage() > PRESET_TREES_BUDGET_BYTES) {
        $release();
    }
});

arch()->preset()->php();

arch()->preset()->security();

arch()->preset()->laravel()
    // 🛑 This list's reach is wider than its comments. Pest applies a preset's
    // ignoring() to EVERY rule in the preset, not only to the rule a comment
    // names. The rules this list would otherwise switch off are restated after
    // the strict preset, and nothing is exempted from them there.
    //
    // The preset expects enums under App\Enums. DocUp's enums for the §12.2
    // capability matrix live in App\Auth instead, deliberately: §9.4 raises
    // PHPStan to level 9 for app/Auth specifically, because a type error in
    // authorisation code is a security bug rather than a crash. Moving Role,
    // Capability and Scope to App\Enums to satisfy a file-location convention
    // would move the authorisation model OUT of the namespace the higher bar
    // applies to, and scatter it across two namespaces for no reader benefit.
    //
    // Cohesion by concern beats cohesion by technical type here, and the
    // specification scopes level 9 by namespace, so the namespace is load-bearing.
    ->ignoring([
        'App\Auth',
        // Same reasoning for App\Audit: ActorType is part of the audit
        // concern, and §8.22's chain code is the only thing that means anything
        // by it. Collecting both namespaces' enums under App\Enums would group
        // them by the fact that they are enums, which is the least interesting
        // thing about them.
        //
        // Both exemptions also cover the preset's rule that exceptions live
        // under App\Exceptions. Said out loud because an exemption whose real
        // scope is wider than its comment is the thing the tenancy arch test
        // refuses to allow for models: TenancyContextMissing, AuditKeyMissing
        // and ChainLockUnavailable are each meaningless outside the concern
        // that throws them, and a shared exception namespace would put them
        // next to unrelated ones with nothing in common but their base class.
        'App\Audit',
        // And App\Artifacts, for the same reason twice over. §9.4 raises
        // PHPStan to level 9 for app/Artifacts specifically, so moving
        // EntryType and RejectionCode to App\Enums would move them OUT of the
        // namespace the higher bar covers — and RejectionCode's values are
        // §8.1.11 public contract, which is exactly the kind of thing the
        // stricter analysis is there for.
        //
        // IngestRejected and ArtifactWriteRefused stay in
        // App\Artifacts\Exceptions for the reason above: each is meaningless
        // outside the concern that throws it. IngestRejected carries a
        // RejectionCode, so a shared App\Exceptions would import the artifact
        // namespace into a namespace everything else depends on.
        'App\Artifacts',
        // And App\Serving, third time for the same reason. §9.4 names
        // app/Serving as a level-9 namespace because "a type error in request
        // resolution is a security bug rather than a crash" — so HostKind and
        // RejectionReason belong inside it, not collected under App\Enums by
        // the fact that they are enums. RejectionReason's values also reach
        // `X-DocUp-Resolver` and operator alerting, which is exactly the kind
        // of contract the stricter analysis exists for.
        'App\Serving',
        // And App\Support, for §10.8's Epoch. The registry is deliberately
        // cross-cutting — one epoch per concern, exactly one registry — so it
        // cannot live inside any one of the concerns it coordinates, and
        // App\Enums would file it by the fact that it is an enum.
        'App\Support',
        // The same reason, for three namespaces.
        // phpstan-strict.neon raises app/Egress, app/Source and
        // app/Credentials to level 9, on §9.4's own argument: a type error in
        // an SSRF deny list or a credential envelope is a security bug rather
        // than a crash. Collecting AddressClass, EgressRejection, Provider,
        // IdentifierShape, SourceRejection and CredentialKind under App\Enums
        // would move them OUT of the namespaces the higher bar covers, and
        // would file them by the least interesting thing about them.
        //
        // EgressRefused and SourceRefused stay beside the policies that throw
        // them for the reason the App\Audit note gives: each is meaningless
        // outside its concern, and EgressRefused carries an EgressRejection,
        // so a shared App\Exceptions would import the egress namespace into a
        // namespace everything else depends on.
        'App\Egress',
        'App\Source',
        'App\Credentials',
        // The same argument again. Stage, FailureClass and
        // EnvironmentScope are the build pipeline's vocabulary and mean
        // nothing outside it; BuildFailure carries a FailureClass, so a
        // shared App\Exceptions would import the build namespace into a
        // namespace everything else depends on. SPEC 8.5.15's failure classes
        // are also public contract — operators alert on the identifiers — so
        // they belong beside the code that produces them.
        'App\Builds',
        // The same argument. phpstan-strict.neon
        // raises app/Config to level 9 on §9.4's grounds — a type error in
        // configuration parsing is a security bug rather than a crash, which
        // is why `app/Config/README.md` says so. Moving
        // ConfigRejection to App\Enums would move it OUT of the namespace the
        // higher bar covers, and its values are §8.1.11 public contract:
        // `config.unknown_key` reaches an operator's alert rule, so it
        // belongs beside the parser that produces it.
        //
        // ConfigRefused stays beside it for the reason the App\Egress note
        // gives: it carries a ConfigRejection, so a shared App\Exceptions
        // would import the configuration namespace into a namespace
        // everything else depends on.
        'App\Config',
        // The same argument.
        // phpstan-strict.neon raises app/Search to level 9 on §9.4's grounds:
        // `AuthorisedScope` is the only thing between a reader and every
        // section in the installation, so a type error there is a disclosure
        // rather than a crash. Moving SearchDriver, SearchRejection,
        // SearchState, ScopeKind, EngineCapability and ExtractedFrom to
        // App\Enums would move them OUT of the namespace the higher bar
        // covers, and SearchRejection's values are §8.1.11 public contract —
        // `search.engine_unreachable` reaches an operator's alert rule.
        //
        // SearchRefused stays beside them for the reason the App\Egress note
        // gives: it carries a SearchRejection, so a shared App\Exceptions
        // would import the search namespace into a namespace everything else
        // depends on.
        'App\Search',
        // Here the argument is the SECOND one in this list rather
        // than the first. §9.4 does not raise app/Analytics to level 9 — it
        // names the serving, authentication, artifact and configuration
        // namespaces, and analytics is none of them — so the level-9 reason
        // given above does not apply here and is not claimed.
        //
        // What applies is the §8.1.11 public-contract reason: an
        // `AnalyticsRefusal` value is emitted in the `X-DocUp-Analytics`
        // response header, so `installation_disabled` and `reader_objected`
        // reach an operator's alert rule exactly as `RejectionReason` reaches
        // `X-DocUp-Resolver`. Those identifiers belong beside the gate that
        // produces them, and App\Enums would file them by the least
        // interesting thing about them.
        'App\Analytics',
        // The same argument once more. `RefKind`, `VersionComparator`
        // and `VersionRejection` are the version model's vocabulary and mean
        // nothing outside §8.6 — `RefKind::versionKind()` exists precisely to
        // keep "a git ref's kind" and "a version's kind" as two ideas, which
        // a shared App\Enums would file as one. `VersionRefused` carries a
        // `VersionRejection`, so a shared App\Exceptions would import the
        // version namespace into a namespace everything else depends on.
        //
        // The rejection identifiers are also §8.1.11 public contract:
        // `version.slug_reserved` reaches an operator's tooling, which is
        // the kind of thing that belongs beside the code producing it.
        'App\Versions',
        // The same argument.
        // `PreviewEffect` is §8.20's vocabulary and means nothing outside it:
        // its three cases exist because an opened preview posts a comment, a
        // re-pointed one edits the comment it already posted and a closed one
        // says the documentation is gone — three different things to say to a
        // provider, which a shared App\Enums would file as "a preview state".
        // `PreviewRefused`'s §8.19.1 identifier is §8.20's reason vocabulary,
        // so a shared App\Exceptions would import the preview namespace into
        // a namespace everything else depends on.
        'App\Previews',
        // The same argument.
        // `AutomationTrigger` and `AutomationAction` are §8.6.8's vocabulary
        // and mean nothing outside it — `AutomationAction::isValidFor()`
        // exists precisely to express §8.6.15's pairing of `delete_version`
        // with ref disappearance, which is a fact about these two enums
        // together and would read as nothing in a shared App\Enums.
        'App\Automation',
        // And App\Webhooks. `WebhookRejection`'s values are §8.1.11 public
        // contract — `webhook.signature_invalid` reaches an operator's alert
        // rule — and `SignatureScheme` carries the verification for all four
        // of §11.1's schemes as methods on the enum, which is the "one
        // adapter each" the requirement asks for. Moving either to App\Enums
        // would separate the identifiers from the code that produces them
        // and the schemes from the thing that distinguishes them.
        'App\Webhooks',
        // The same argument.
        // `NotificationEvent` is §8.18.1's event catalogue, and the catalogue
        // is deliberately ONE list reaching all four of §8.18.3's channels —
        // email, signed outgoing webhook, chat integration and the `log`
        // driver. `deliverableToWebhook()` expresses which events may leave
        // the installation over a webhook at all, which is a fact about the
        // event and the channel together and would read as nothing in a
        // shared App\Enums; `isProjectScoped()` is what a project-scoped
        // destination is filtered by. Its identifiers are also §8.1.11
        // public contract: `build.failed` appears in a signed delivery body,
        // in an endpoint's `events` list and in an operator's alert rule, so
        // they belong beside the code that produces them.
        'App\Notifications',
        // The same argument.
        // `CompositionRejection`'s values are §8.1.11 public contract —
        // `composition.min_access_ceiling_exceeded` reaches an operator's
        // tooling — and `CompositionRefused` carries one, so a shared
        // App\Exceptions would import the composition namespace into a
        // namespace everything else depends on. phpstan-strict.neon also
        // raises app/Composition to level 9, on §8.7.7's own words about a
        // declassification primitive, so moving either would take it OUT of
        // the namespace the higher bar covers.
        'App\Composition',
        // The same argument.
        // `CollectionRejection`'s values are §8.1.11 public contract —
        // `collection.alias_collides_with_version` reaches the Read the Docs
        // importer's report and an operator's tooling — and
        // `CollectionRefused` carries one, so a shared App\Exceptions would
        // import the collections namespace into a namespace everything else
        // depends on. phpstan-strict.neon also raises app/Collections to
        // level 9, on §8.12.8's "MUST NEVER widen access, without
        // exception", so moving either would take it OUT of the namespace
        // the higher bar covers.
        'App\Collections',
        // The same argument.
        // `DomainRejection`'s values are §8.1.11 public contract —
        // `domain.host_claimed` and `domain.tombstoned` reach an operator's
        // tooling and the API's error bodies — and `DomainRefused` carries
        // one, so a shared App\Exceptions would import the domains namespace
        // into a namespace everything else depends on. `VerificationMethod`
        // and `Outcome` are §8.10.4's and §8.10.6's vocabulary and mean
        // nothing outside them: `Outcome::Unresolvable` exists precisely to
        // keep "the record is gone" and "no resolver answered" as two ideas,
        // which a shared App\Enums would file as one. phpstan-strict.neon
        // also raises app/Domains to level 9.
        'App\Domains',
        // The same argument.
        // `CertificateRejection`'s values are §8.1.11 public contract —
        // `certificate.budget_exhausted` and
        // `certificate.permission_endpoint_deadlock` reach an operator's
        // tooling and the attempts table's `reason` column — and
        // `CertificateRefused` carries one, so a shared App\Exceptions would
        // import the TLS namespace into a namespace everything else depends
        // on. `CertificateSourceKind` and `PermissionVerdict` are §8.10.14's
        // and §8.10.11's vocabulary and mean nothing outside them:
        // `PermissionVerdict::Unresolvable` exists precisely to keep "the
        // hostname points elsewhere" and "no resolver answered" as two
        // ideas, which a shared App\Enums would file as one.
        // phpstan-strict.neon also raises app/Tls to level 9.
        'App\Tls',
        // The same argument. `RedirectRejection`'s values are §8.1.11 public
        // contract — `redirect.target_not_proven` and
        // `redirect.cycle_detected` reach an operator's form, the API's
        // error bodies and the operator guide's own table of refusals — and
        // `RedirectRefused` carries one, so a shared App\Exceptions would
        // import the redirects namespace into a namespace everything else
        // depends on. `RedirectKind` is §8.11.2's vocabulary and means
        // nothing outside it: `RedirectKind::VersionAgnostic` exists
        // precisely to keep "a page moved" and "a page moved in every
        // version" as two ideas, which a shared App\Enums would file as
        // one. phpstan-strict.neon also raises app/Redirects to level 9.
        'App\Redirects',
        /*
         * The same argument.
         * `PortabilityRejection`'s values are §8.1.11 public contract —
         * `portability.bundle_unsupported` is what `docup:import` answers a
         * bundle it cannot read — and `PortabilityRefused` carries one, so a
         * shared App\Exceptions would import the portability namespace into
         * a namespace everything else depends on. The value objects
         * (`RtdProject`, `RtdVersion`, `RtdRedirect`, `MappedRedirect`) are
         * Read the Docs' vocabulary and mean nothing outside this namespace:
         * `RtdRedirect::$pk` is their primary key's name, not ours, and a
         * shared App\Enums would file somebody else's API shape beside our
         * own domain.
         */
        'App\Portability',
        /*
         * Here the argument is stronger than for any namespace above.
         * §12.3 requires `EffectiveAccess` to be the
         * **sole** call site for a reader access decision, enforced by an
         * architecture test — and that test is written on the namespace
         * (`app/Access` is the allowlisted path). Moving `AccessLeaf`,
         * `AccessSurface`, `AccessReason` and `RequirementRejection` to
         * App\Enums and `PolicyRefused` to App\Exceptions would scatter the
         * authorisation model across three namespaces and leave the sole-call
         * -site test asserting something narrower than §12.3 says.
         *
         * 🛑 `AccessLeaf` in particular cannot leave: §8.12.7's satisfiability
         * invariant "is defined over that classification", and §8.12.17 gives
         * it in **one** table precisely so there is one answer to "does this
         * leaf bear an identity". A second classification is how `ip_allowlist`
         * ends up counting as authentication in one of the two places.
         *
         * `RequirementRejection`'s values are §8.1.11 public contract —
         * `requirement.satisfiable_without_identity` and
         * `policy.exposure_widens` reach an operator's form and the API's error
         * bodies — and `PolicyRefused` carries one, so a shared App\Exceptions
         * would import the access namespace into a namespace everything else
         * depends on. phpstan-strict.neon also raises app/Access to level 9.
         */
        'App\Access',
        /*
         * For the same reason as App\Access, and one of its own.
         *
         * `KeyState` is an enum and `HandoffRefused` an exception, so the
         * preset would file them under App\Enums and App\Exceptions. Both
         * belong where they are:
         *
         * 🛑 `KeyState`'s four cases **are** §17's "four-state key rotation",
         * and the reason each exists is a property of the grant's lifetime —
         * {@see \App\Readers\Grants\GrantKeys::RETIRING_SECONDS} is derived
         * from {@see \App\Readers\Grants\GrantMinter::MAX_TTL_SECONDS}, which
         * is §8.12.11's `exp ≤ 10 minutes`. An App\Enums copy would be four
         * strings with the argument left behind in another directory, and the
         * argument is the only thing that stops somebody collapsing `pending`.
         *
         * `HandoffRejection`'s cases are the audit vocabulary for §8.12.10 and
         * `HandoffRefused` carries one, so a shared App\Exceptions would
         * import the reader namespace into a namespace everything else depends
         * on — exactly the coupling the App\Access entry above refuses.
         *
         * phpstan-strict.neon also raises app/Readers to level 9.
         */
        'App\Readers',
        /*
         * For the same reason as App\Access and App\Readers.
         *
         * `TokenRejection` is an enum and `TokenRefused` an exception, so the
         * preset would file them under App\Enums and App\Exceptions. Both
         * belong where they are, and here the coupling argument is at its
         * strongest:
         *
         * 🛑 `TokenRejection`'s cases are the §9.4 abuse corpus's vocabulary
         * for this phase — `BrandingCorpusTest` asserts every case's `expect`
         * against them, so a rename breaks the build rather than orphaning a
         * case that still reads as plausible. A shared App\Enums copy would be
         * thirty strings with the argument left behind in another directory.
         *
         * `TokenRefused` carries one, so a shared App\Exceptions would import
         * the branding namespace into a namespace everything else depends on
         * — exactly the coupling the App\Access entry above refuses. The
         * value objects in App\Branding\Values throw it, and they are the
         * leaves of the dependency graph.
         */
        'App\Branding',
        /*
         * The same argument. `BannerKind` is §8.15.6's three notification banners, and
         * it carries the thing §8.15.6 actually asks for: each case's **stated
         * trigger condition**, in the docblock beside the case, with
         * `enabledFor()` putting the per-project toggle on the kind rather than
         * at a call site that could forget it. `NotificationBannerTest` asserts
         * both directions of all three against these cases.
         *
         * Collecting it under App\Enums would file it by the fact that it is an
         * enum — the least interesting thing about it — and would separate the
         * stated conditions from the only code that evaluates them, which is
         * the whole of what §8.15.6 asked to be written down.
         */
        'App\Addons',
        /*
         * The same argument, for two namespaces. §8.19.1 puts the error bodies of
         * `ProjectRejection` and `OrganisationRejection` into the public REST
         * contract — `project.slug_taken` and `project.still_mounted` are what
         * a provisioning script branches on — so they are §8.1.11 public
         * contract exactly as the fifteen above are, and `ProjectRefused` and
         * `OrganisationRefused` each carry one.
         *
         * 🛑 These two namespaces exist at all because **nothing created a
         * project or an organisation before this phase**: the dashboard listed
         * and showed them, the API published to them, and every row in the
         * product came from a factory. So `Projects::setVisibility()` moved out
         * of its controller rather than being copied — it is four things in one
         * transaction (the column, the audit row, `authz_epoch` and
         * `routing_epoch`) and §8.19.1's parity rule guarantees a second
         * caller.
         */
        'App\Projects',
        'App\Organisations',
        /*
         * `RetentionClass` and `RetentionUnit` are enums, so the
         * preset would file them under App\Enums.
         *
         * 🛑 §8.22.8 asks for **one** retention table, and the enum IS the
         * table's key set: `RetentionClass::cases()` is what
         * `RetentionRegistryTest` iterates to prove every §20.3 class has an
         * entry, an owner and bounds. Moving it to a shared App\Enums would
         * put the one list of retention classes in a namespace that holds
         * everybody's enums, where the next class added gets appended by
         * whoever is editing enums rather than by whoever is editing
         * retention — and the whole clause exists because "scattered, mutually
         * inconsistent retention numbers are how a compliance claim quietly
         * becomes false".
         *
         * `RetentionUnit` cannot leave either: it only means anything beside
         * `RetentionClass::unit()`, which is what stops `days()` being asked
         * for a figure measured in copies.
         */
        'App\Retention',
        /*
         * `DataSubject` and `ErasureAction` are enums, so the preset
         * would file them under App\Enums.
         *
         * 🛑 Both only mean anything beside the register they annotate.
         * `DataSubject`'s three cases ARE §8.22.9's erasure boundary — a
         * dashboard account, a reader identity whose analytics hashes make
         * erasure impossible by design, and an installation-level value held
         * by a third party — and `ErasureAction`'s four are what erasure does
         * to a column, including the two that leave personal data in place
         * with a stated reason. A shared App\Enums would file the erasure
         * boundary as "an enum about data", beside everybody else's, where the
         * next case gets appended by whoever is editing enums rather than by
         * whoever is answering a subject-access request.
         *
         * phpstan-strict.neon also raises app/DataProtection to level 9:
         * erasure is irreversible and has no recovery window.
         */
        'App\DataProtection',
        /*
         * `Sli` and `MetricType` are enums, so the preset would file
         * them under App\Enums.
         *
         * 🛑 `Sli` IS §15.1's named SLI list — nine cases that are the
         * requirement's own sentence, each carrying the metric name, the type,
         * the help text and the §9.2 budget boundary that makes the histogram
         * answerable. `ArchitectureTest::test_every_sli_has_something_that_records_it`
         * reads it to prove every case has a producer, and the operator guide's
         * table is the same nine. A shared App\Enums would file the SLI list as
         * "an enum about metrics", where a tenth case gets appended by whoever
         * is editing enums rather than by whoever is amending §15.1.
         *
         * `MetricType` is the three Prometheus types the exposition emits, and
         * the one interesting thing about it is which type is ABSENT: summaries
         * carry pre-computed quantiles that cannot be aggregated across
         * instances, which is the property §15.5's multi-replica future needs.
         * That reasoning is only legible beside `Exposition`.
         */
        'App\Metrics',

        /*
         * 🛑 `UnsafeMode` IS §20.4's registry, not an enum about flags.
         *
         * §8.22.11 requires one registry where each escape hatch declares five
         * things, and the enum's cases are that registry: the architecture
         * test that fails CI on a sixth hatch reads `UnsafeMode::cases()`, and
         * so do the dashboard banners, the `doctor` findings and the audit
         * reconciliation. In a shared App\Enums it would sit beside everybody
         * else's enums, where the next case gets appended by whoever is
         * editing enums rather than by whoever is removing a security control
         * — which is the arrangement that produced five flags with three
         * different meanings for the same `.env` value.
         */
        'App\Unsafe',

        /*
         * 🛑 `Feature` is §8.22.10's key set and `FeatureScope` is its
         * resolution order.
         *
         * Neither means anything away from the registry: `Feature::cases()`
         * is what `FeatureRegistryTest` walks to prove no security flag
         * defaults open, and `FeatureScope::storable()` is the statement that
         * installation scope lives in the environment rather than in a row.
         * A shared App\Enums would file §8.22.10's invariant as "an enum about
         * features".
         */
        'App\Features',

        /*
         * `TelemetryOutcome` only means anything beside the sender: its
         * `Disabled` case is §8.22.12's DEFAULT expressed as an outcome rather
         * than an error, which is the distinction that keeps a weekly
         * scheduled task from reporting a privacy default as a failure.
         */
        'App\Telemetry',

        /*
         * `BackupItem` and `BackupKind` ARE §15.2's backup set: the clause
         * calls the set non-obvious and interdependent, and the interdependence
         * is what the two enums encode — which member is a file, which is
         * ciphertext inside the dump, which the operator holds, and the order
         * they are restored in. Filed in a shared App\Enums they would read as
         * "enums about backups" rather than as the set a restore is checked
         * against, and the ordering clause would be a number beside a case in a
         * file nobody reads during a restore.
         */
        'App\Operations',
    ]);

arch()->preset()->strict()
    // Each exemption names its reason, so a later reader can remove it
    // deliberately rather than wonder what it was protecting.
    ->ignoring([
        /*
         * 🛑 The session manager overrides Illuminate's PROTECTED
         * `buildSession()` and `buildEncryptedSession()`, because that is the
         * only seam that decides which store class every driver gets. A
         * public override would widen the framework's API for no caller.
         * App\Session\BinarySafeJson says why the stores must be DocUp's.
         */
        'App\Session\SessionManager',
        /*
         * 🛑 The strict preset forbids `sleep`/`usleep`, and these
         * two genuinely wait.
         *
         * The runner is a separate process holding the container-runtime
         * socket with NO database access (SPEC 8.5.13, and its environment
         * carries no credentials), so the
         * worker and the runner exchange work through a spool directory. A
         * directory has no readiness signal, so waiting on one is a poll, and
         * a poll without a sleep is a busy loop that burns a core.
         *
         * The exemption is two named classes, not the namespace: everything
         * else in App\Builds is still held to the rule. It can be removed
         * when the exchange gains something to block on — inotify, or the
         * a unix socket.
         */
        'App\Builds\BuildPipeline',
        'App\Console\Commands\RunnerCommand',
        /*
         * 🛑 The same rule and a different wait: the warden has to be
         * observed to have installed its nftables ruleset before a build
         * container joins its namespace (ADR 0011 records why assuming it
         * is not good enough — the first warden enforced nothing and looked
         * healthy). A container's start-up has no readiness signal either,
         * so the observation is a poll with a deadline.
         *
         * Note the direction: this sleep exists so that a security control
         * is verified rather than assumed. Removing it would mean trusting
         * the control, which is the thing the phase found wrong.
         */
        'App\Builds\Runner\Warden',
        /*
         * 🛑 The same rule and a third genuine wait. RFC 8555 gives a
         * client no way to be told that an authorization has been
         * validated: the protocol's own model is "POST-as-GET the
         * authorization again until its status changes", which is a poll,
         * and a poll without a sleep is a hot loop against somebody else's
         * certificate authority — the one place where burning a core also
         * burns a rate budget.
         *
         * The client's poll is bounded (fifteen attempts, two seconds
         * apart) and the sleep is injectable, so every test drives it
         * without waiting. One named class, not the namespace: nothing else
         * in App\Tls may sleep.
         */
        'App\Tls\Acme\AcmeClient',
        /*
         * 🛑 The same rule and a fourth genuine wait. Meilisearch
         * indexes **asynchronously**: a document write returns a `taskUid`
         * and the document is not searchable until that task succeeds, and
         * the API offers no way to be told — its own model is "GET the task
         * again until its status changes", which is a poll.
         *
         * An indexer that did not wait would report a generation live while
         * the engine had not finished reading it, which is §8.16.7's "no
         * window in which both generations answer" turned into a window in
         * which NEITHER does. So the sleep exists to make a 🛑 requirement
         * true, which is the same direction as the warden's above.
         *
         * Bounded (30 seconds, 50 ms apart) and on the INDEXING path only:
         * a reader's search never waits on a task. One named class, not the
         * namespace — nothing else in App\Search may sleep.
         */
        'App\Search\Engines\MeilisearchEngine',
        /*
         * 🛑 The same rule and a fifth genuine wait. Read the Docs
         * API v3 rate-limits at sixty requests a minute authenticated and
         * FIVE anonymous, and publishes no header to pace against — so the
         * only way not to be refused is to space the requests out. A
         * migration that discovered the limit by being refused would leave
         * the tenant half-built, which §8.21.1's whole point is to avoid.
         *
         * Bounded by the page cap (forty pages) rather than by a deadline,
         * and the sleeper is injectable so the suite drives the pacing
         * without waiting twelve seconds per request. One named class —
         * `RtdArchiveSource`, which is the source every test uses, never
         * waits at all.
         */
        'App\Portability\RtdApiSource',
        // The framework base controller is abstract and exists to be extended,
        // so the preset's final-class rule cannot apply to it.
        'App\Http\Controllers\Controller',
        // Eloquent declares its extension points protected - casts(), booted(),
        // newUniqueId(). Widening them to public to satisfy the preset would
        // misreport the framework's API, so this namespace is exempt and the
        // rules that DO still apply to models are restated below.
        'App\Models',
        // §17 asks for a local driver and an S3 driver "behind the same
        // interface", and the two genuinely differ in how write-once is
        // enforced - a POSIX chmod against a bucket-level Object Lock. The
        // shared key construction has to live somewhere, and duplicating it is
        // how the two drivers come to disagree about where a build's bytes are.
        // So this one class is abstract and exists to be extended; its two
        // subclasses are final and are checked below.
        'App\Artifacts\FilesystemArtifactStore',
        // And its two subclasses, for one method each. enforceImmutability() is
        // the hook that base class declares abstract, and the two drivers do
        // genuinely different things in it - a POSIX chmod against a
        // bucket-level Object Lock. Widening it to public to satisfy the
        // preset's no-protected-methods rule would advertise as API the one
        // thing no caller should reach for: write-once is enforced by put(),
        // and calling the hook directly would skip the check it follows.
        'App\Artifacts\LocalArtifactStore',
        'App\Artifacts\S3ArtifactStore',
    ]);

/*
| 🛑 The rules the two lists above must not switch off (RM-88).
|
| The laravel list was written for where enums and exceptions live. Because
| Pest applies it to every rule of the preset, it also stopped checking 36
| namespaces for `dd()`, `env()` and `exit`, and for code reaching into
| App\Http. Three domain classes did reach into App\Http, and nothing said so.
| Each rule below is one the preset holds everywhere else, restated with
| nothing exempted. Four of the preset's rules are not restated, because the
| list exists for them:
|
|   - enums live in App\Enums, and nothing else is an enum;
|   - exceptions live in App\Exceptions, and nothing else is Throwable;
|   - App\Features holds Pennant feature classes with a resolve() method.
|     DocUp's App\Features is §8.22.10's flag registry: two enums and the
|     class that reads them;
|   - everything in App\Notifications extends Notification. DocUp's holds the
|     whole notification concern: audiences, events, suppressions and
|     unsubscribe links beside the notifications themselves.
|
| The strict list exempts single classes, each for one named reason. The rules
| none of those reasons touches come last, restated for every class in App.
*/
arch('no debug output, env() or exit in application code')
    ->expect(['dd', 'ddd', 'dump', 'env', 'exit', 'ray'])
    ->not->toBeUsed();

arch('App\Http is used only by the HTTP layer and the providers')
    ->expect('App\Http')
    ->toOnlyBeUsedIn(['App\Http', 'App\Providers']);

arch('nothing outside App\Models extends Model')
    ->expect('App')
    ->not->toExtend('Illuminate\Database\Eloquent\Model')
    ->ignoring('App\Models');

arch('nothing outside App\Http\Requests extends FormRequest')
    ->expect('App')
    ->not->toExtend('Illuminate\Foundation\Http\FormRequest')
    ->ignoring('App\Http\Requests');

arch('nothing outside App\Console\Commands extends Command')
    ->expect('App')
    ->not->toExtend(Command::class)
    ->ignoring('App\Console\Commands');

arch('nothing outside App\Mail extends Mailable')
    ->expect('App')
    ->not->toExtend('Illuminate\Mail\Mailable')
    ->ignoring('App\Mail');

arch('nothing outside App\Notifications extends Notification')
    ->expect('App')
    ->not->toExtend('Illuminate\Notifications\Notification')
    ->ignoring('App\Notifications');

arch('nothing outside App\Providers extends ServiceProvider')
    ->expect('App')
    ->not->toExtend('Illuminate\Support\ServiceProvider')
    ->ignoring('App\Providers');

arch('nothing outside App\Providers is named like a service provider')
    ->expect('App')
    ->not->toHaveSuffix('ServiceProvider')
    ->ignoring('App\Providers');

arch('nothing outside App\Http\Controllers is named like a controller')
    ->expect('App')
    ->not->toHaveSuffix('Controller')
    ->ignoring('App\Http\Controllers');

arch('no application code calls into a service provider')
    ->expect('App\Providers')
    ->not->toBeUsed();

arch('every file in App declares strict types')
    ->expect('App')
    ->toUseStrictTypes();

arch('nothing in App compares loosely')
    ->expect('App')
    ->toUseStrictEquality();

arch('nothing sleeps but the five waits the strict list names')
    ->expect(['sleep', 'usleep'])
    ->not->toBeUsed()
    ->ignoring([
        'App\Builds\BuildPipeline',
        'App\Console\Commands\RunnerCommand',
        'App\Builds\Runner\Warden',
        'App\Tls\Acme\AcmeClient',
        'App\Search\Engines\MeilisearchEngine',
        'App\Portability\RtdApiSource',
    ]);

arch('a class exempt from strict because it waits is held to the rest of strict')
    ->expect([
        'App\Builds\BuildPipeline',
        'App\Console\Commands\RunnerCommand',
        'App\Builds\Runner\Warden',
        'App\Tls\Acme\AcmeClient',
        'App\Search\Engines\MeilisearchEngine',
        'App\Portability\RtdApiSource',
    ])
    ->toBeFinal()
    ->not->toHaveProtectedMethods();

arch('a class exempt from strict for a protected framework seam is still final')
    ->expect([
        'App\Session\SessionManager',
        'App\Artifacts\LocalArtifactStore',
        'App\Artifacts\S3ArtifactStore',
    ])
    ->toBeFinal();

// 🛑 Restating these is the whole point of the exemption above: dropping a
// namespace from a preset must not quietly stop checking the rules that still
// hold there. Without this, 'App\Models' would be unchecked rather than
// partially checked, and nothing would say so.
arch()
    ->expect('App\Models')
    ->toUseStrictTypes()
    ->toBeFinal();

/*
| 🛑 App\Api holds the REST API's own contract — §8.19.1's response shapes today
| and its OpenAPI document next — and it exists because the Pest `laravel` preset
| holds everything under App\Http\Controllers to the resource verbs. Stated here
| rather than left uncovered: a new top-level namespace that no preset names is a
| namespace with no rules, and nothing would say so.
*/
arch()
    ->expect('App\Api')
    ->toUseStrictTypes()
    ->toBeFinal();

/*
| DocUp's own structural expectations. SPEC 4.3/7 requires one ArtifactIngestor,
| one Resolver, one EffectiveAccess and one HardenedEgressClient, each the sole
| call site, which ArchitectureTest holds. What this rule adds is that the
| support layer they depend on stays final and side-effect free.
*/

arch()
    ->expect('App\Support')
    ->toUseStrictTypes();

arch()
    ->expect('App\Support')
    ->toBeFinal()
    ->ignoring([
        // PHP enums are implicitly final and the keyword is a syntax error on
        // one, so the rule is inapplicable rather than relaxed. §10.8's
        // registry lives in App\Support because it is cross-cutting: every
        // epoch belongs to a different concern, which is the whole reason the
        // specification insists there be only one of it.
        'App\Support\Epoch',

        /*
         * 🛑 An interface, where `final` is also a syntax error — the same
         * inapplicability as the enum above, not a relaxation. §8.19.1's
         * refusal contract needs a *type* the exception renderer can match on,
         * because twenty-odd services each published a stable `identifier()`
         * from an unrelated `\RuntimeException` subclass and a list of `catch`
         * branches is a list somebody forgets to extend. It is in App\Support
         * for the reason `Epoch` is: every refusing service belongs to a
         * different concern and the contract belongs to none of them.
         */
        'App\Support\Refusal',
    ]);

/*
| 🛑 Restating what the two exemptions above still leave in force for
| App\Artifacts. Dropping a namespace from a preset must not quietly stop
| checking the rules that do hold there, and nothing else would say so.
|
| FilesystemArtifactStore is excluded from the final-class rule and from nothing
| else: it is abstract because §17 asks for two drivers behind one interface, and
| that is the only concession it gets.
*/
arch()
    ->expect('App\Artifacts')
    ->toUseStrictTypes();

/*
| 🛑 And the same restatement for App\Serving. §8.9.1 requires the resolver to
| have "no framework dependencies", which is a stronger claim than any preset
| checks, so these are the parts a preset can still hold it to.
*/
arch()
    ->expect('App\Serving')
    ->toUseStrictTypes();

arch()
    ->expect('App\Serving')
    ->toBeFinal()
    ->ignoring([
        // PHP enums are implicitly final and the keyword is a syntax error on
        // one, so the rule is inapplicable rather than relaxed. Listed by name
        // rather than by namespace so that adding an enum here is a deliberate
        // act: the suite fails loudly until the new name is added, which is
        // cheaper than a blanket exemption that would also excuse a class.
        // An interface; the final rule does not apply.
        'App\Serving\ArtifactHandoff',
        'App\Serving\FileKind',
        'App\Serving\HostKind',
        // §8.4.5's three offline formats, and the enum IS the
        // allowlist: the format arrives as a URL segment from an
        // unauthenticated reader and decides both a storage path and a
        // filename extension, so `tryFrom` returning null is the refusal.
        'App\Serving\OfflineFormat',
        'App\Serving\RejectionReason',
        'App\Serving\RouteKind',
    ]);

arch()
    ->expect('App\Artifacts')
    ->toBeFinal()
    ->ignoring([
        'App\Artifacts\ArtifactStore',            // an interface
        'App\Artifacts\ArchiveReader',            // an interface
        'App\Artifacts\FilesystemArtifactStore',  // abstract by design, see above
        // PHP enums are implicitly final and the keyword is a syntax error on
        // one, so the rule is not relaxed here - it is inapplicable.
        'App\Artifacts\EntryType',
        'App\Artifacts\InjectionOutcome',
        'App\Artifacts\RejectionCode',
    ]);

arch()
    ->expect('App\Console\Commands')
    ->toBeFinal()
    ->toExtend(Command::class);

arch()
    ->expect('App\Concerns')
    ->toBeTraits();

/*
|--------------------------------------------------------------------------
| §8.23.2: OpenAPI ingest makes no network request
|--------------------------------------------------------------------------
|
| 🛑 "A `$ref` MUST resolve to a JSON pointer in the same document or to a
| relative path inside `openapi/` ... and ingest MUST make no network
| request." RefResolver refuses every scheme, which is the first defence;
| this is the second. Nothing in the namespace may so much as name a way to
| reach the network or open a path, so a future change that "helpfully"
| follows a remote $ref fails here before it can run. The one file read the
| namespace makes is AdvisoryValidator's, of the schemas DocUp vendors.
*/
arch('§8.23.2: nothing in App\Artifacts\OpenApi can reach the network')
    ->expect('App\Artifacts\OpenApi')
    ->not->toUse([
        'App\Egress',
        'Illuminate\Support\Facades\Http',
        'Illuminate\Http\Client',
        'GuzzleHttp',
        'Symfony\Component\HttpClient',
        'curl_init',
        'curl_exec',
        'fsockopen',
        'pfsockopen',
        'stream_socket_client',
        'fopen',
        'get_headers',
        'stream_context_create',
    ]);

arch('§8.23.2: App\Artifacts\OpenApi reads no file but the schemas it vendors')
    ->expect('App\Artifacts\OpenApi')
    ->not->toUse(['file_get_contents', 'file', 'readfile'])
    ->ignoring('App\Artifacts\OpenApi\AdvisoryValidator');
