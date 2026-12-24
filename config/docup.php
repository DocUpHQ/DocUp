<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Features\Features;
use App\Operations\ReleaseLine;

return [

    /*
    |---------------------------------------------------------------------------
    | Origins (SPEC 8.1.4, 8.1.5)
    |---------------------------------------------------------------------------
    | 🛑 The dashboard and published documentation MUST occupy distinct
    | registrable domains, and the application refuses to boot when they do not.
    | Built documentation is attacker-controlled HTML and JavaScript; on a shared
    | registrable domain it can toss cookies at the dashboard, Clear-Site-Data
    | spans tenants, and Laravel's TrustHosts default trusts subdomains of
    | APP_URL.
    |
    | The sole exception is DOCUP_UNSAFE_SINGLE_ORIGIN (SPEC 8.1.5), which forces
    | every project public and disables private sharing and tenant CSS.
    */
    /*
     * The installation's security.txt (RFC 9116). Empty keeps the shipped
     * contact, DocUp's own, and the shipped expiry, which is a year from the
     * release. An installation that answers for its own security sets both,
     * and renews the expiry before it passes (RM-783, B42-7).
     */
    'security_txt' => [
        'contact' => env('DOCUP_SECURITY_CONTACT'),
        'expires' => env('DOCUP_SECURITY_TXT_EXPIRES'),
    ],

    'origins' => [
        'app' => env('DOCUP_APP_HOST'),
        'docs' => env('DOCUP_DOCS_APEX'),
        'preview' => env('DOCUP_PREVIEW_APEX'),
        'assets' => env('DOCUP_ASSET_HOST'),
    ],

    /*
    |---------------------------------------------------------------------------
    | Read the Docs import (SPEC 8.21.1)
    |---------------------------------------------------------------------------
    | 🛑 The token is read HERE and `docup:import:rtd` has no `--token`
    | option, deliberately. A command-line argument is visible in `ps`, in the
    | shell's history file and in the audit trail of whatever invoked it — and a
    | migration is typed by a person under time pressure, often on a shared
    | box, which is precisely the situation where that matters.
    |
    | Null is a supported mode rather than an oversight: a public project's
    | API v3 resources are readable without a credential, at five requests a
    | minute rather than sixty.
    */
    'rtd' => [
        'token' => env('DOCUP_RTD_TOKEN'),
    ],

    /*
    |---------------------------------------------------------------------------
    | Unsafe modes (SPEC 8.22.11, 20.4)
    |---------------------------------------------------------------------------
    | 🛑 One registry. Every installation-level escape hatch lives here, and an
    | architecture test asserts that no DOCUP_UNSAFE_*, DOCUP_DANGEROUSLY_*,
    | DOCUP_ACKNOWLEDGE_* or DOCUP_ALLOW_* variable exists outside it.
    |
    | Invariant: no security control sits behind a flag that defaults open.
    */
    'unsafe' => [
        'single_origin' => env('DOCUP_UNSAFE_SINGLE_ORIGIN', false),
        'acknowledge_unsandboxed' => env('DOCUP_ACKNOWLEDGE_UNSANDBOXED', false),
        'allow_unlisted_auth_types' => env('DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES', false),
        'allow_raw_html_branding' => env('DOCUP_ALLOW_RAW_HTML_BRANDING', false),
        'allow_unverified_build_images' => env('DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES', false),
    ],

    /*
    |---------------------------------------------------------------------------
    | Multi-factor authentication (SPEC 8.13.4)
    |---------------------------------------------------------------------------
    | 🛑 "MFA MUST be enforceable per installation and per organisation,
    | required above `project_writer`, via TOTP."
    |
    | This is the **installation** half. The organisation half is a column, and
    | `App\Auth\MfaEnforcement` says why the two scopes have two mechanisms: an
    | installation posture belongs to whoever has a shell and a `.env`, and a
    | tenant's belongs to an `org_admin` who has neither.
    |
    | 🛑 This switch **dominates**: an organisation cannot opt out of a
    | requirement the installation imposes. The reverse ordering would make the
    | tenant switch a vulnerability with a checkbox.
    |
    | Default **off**, which is §8.13.4's own word — "enforceable", not
    | "enforced". Turning it on by default would lock every existing
    | administrator out on upgrade, including the one who would have to turn it
    | off. Surfacing the recommendation is `doctor`'s job (§15).
    |
    | 🛑 There is no passkey switch here. §8.13.4 says "with passkeys where the
    | library proves production-ready (§18)" and §18 carries **no passkey row**
    | — not an unverified one, none. `config/fortify.php` says the same beside
    | the commented-out `Features::passkeys()`. Adding the assumption is a §1.1
    | amendment, not a verdict to invent here.
    */
    'mfa' => [
        /*
         * 🛑 Read strictly (RM-686): env() types only `true` and `false`, so
         * `1`, `yes` or `on` arrived as a string that `=== true` refused, and
         * nobody was asked for a second factor. `setting` keeps what was
         * written, so docup:doctor can fail on a value it cannot read rather
         * than let a requirement be silently off.
         */
        'required' => Features::affirmative(env('DOCUP_MFA_REQUIRED'), false),
        'setting' => env('DOCUP_MFA_REQUIRED'),
    ],

    /*
    |---------------------------------------------------------------------------
    | Quality gates (SPEC 9.4)
    |---------------------------------------------------------------------------
    | Three tiers, and the ceilings under them. These thresholds are committed
    | configuration, and the `thresholds` job in .github/workflows/gate.yml
    | fails a pull request in which a floor DECREASES or a ceiling INCREASES
    | relative to its base - so a phase under time pressure cannot quietly
    | lower the bar instead of fixing the code. That job is the one control on
    | them: CODEOWNERS names who should read a change here, but with one
    | maintainer code-owner review cannot be required (SPEC 9.4, as
    | amended).
    |
    | 🛑 The job parses this block as literals (.github/scripts/gate-scope.php)
    | and refuses a key stated twice. Each number stays a plain integer alone
    | on its line and is named nowhere else in this file, not even in a
    | comment, so the job and a reader cannot take different numbers for it
    | (GateCeilingsTest). Until CI-14 this comment named a
    | `docup:gate --check-thresholds` command that never existed.
    */
    'gates' => [
        /*
         * The baseline gates are configured where their tools read them:
         * `phpstan.neon`, `phpstan-strict.neon` and `tests/Arch/PresetsTest.php`.
         * The `thresholds` job reads them there (`.github/scripts/gate-scope.php`).
         * No copy lives here (Q-03): nothing would read it, and it would drift
         * from what the tools apply.
         */
        'security_critical' => [
            'mutation_min_score' => 75,
            'requires_threat_model_delta' => true,
            'requires_abuse_corpus_case' => true,

            /*
             * 🛑 The floor under the permanent abuse corpus (SPEC 9.4).
             *
             * A committed number rather than a count read at runtime, so that
             * the `thresholds` CI job — which fails when any committed gate
             * number DECREASES — covers the corpus like every other gate. The
             * corpus is append-only evidence: a case deleted to make a phase
             * pass is precisely what that rule exists to catch. Raise this
             * only in the commit that adds the cases.
             *
             * 🛑 EQUAL to the corpus, not merely below it: 31 cases under the
             * count, the floor let cases that only a data provider reads be
             * removed from the end of a family with the suite and the
             * thresholds job green (RM-780, B71-1). CorpusCoverageTest holds
             * the two equal, so adding a case means raising this with it.
             */
            'corpus_min_cases' => 577,

            /*
             * The floor under how many test files defend corpus cases
             * (Q-03). The list is computed by the `corpus` job, and
             * an empty list would run the whole suite and pass. Until Phase
             * 45 this number was written in the workflow, where the decrease
             * check could not see it.
             */
            // 114 files defend cases as of RM-780; at 20, 94 could stop
            // matching unnoticed (B71-1).
            'corpus_min_drivers' => 110,

            /*
             * 🛑 SPEC 9.4's mutation gate, and what it covers (Q-02).
             *
             * `mutation_groups` are measured on every run, whatever a pull
             * request touches. Each group is one CI job, and its tests are the
             * ones that exercise its classes. The core deciders are here
             * because a surviving mutant in any of them is a disclosure rather
             * than a wrong answer: who may read (`EffectiveAccess`), what a
             * path means (`Resolver`), whether a reader's grant is genuine
             * (`GrantVerifier`), whether an IdP's assertion is genuine (the SAML
             * validator and signature verifier), and what an artifact may
             * contain (`ArtifactIngestor`).
             *
             * `mutation_namespaces` are SPEC 9.4's security-critical areas.
             * Any other class a change touches in them is measured too, by
             * `.github/scripts/mutation-scope.php`.
             *
             * 🛑 `mutation_max_uncovered` is how many mutants may go unrun
             * because no test reaches their line. It is 0. The job once passed
             * `--covered-only`, which drops those mutants from the score, so a
             * line no test reached could never lower it. A mutant on a
             * constant, an enum case or a property default is not counted
             * here, because no coverage driver records those lines; the score
             * still counts it as not killed
             * (`.github/scripts/mutation-uncovered.php`).
             *
             * The `thresholds` job fails when a group loses a class or a test,
             * a namespace goes, or the uncovered allowance rises.
             */
            'mutation_max_uncovered' => 0,
            'mutation_namespaces' => [
                'App\Access',
                'App\Artifacts',
                'App\Auth',
                'App\Builds',
                'App\Composition',
                'App\Domains',
                'App\Egress',
                'App\Http\Controllers\Edge',
                'App\Http\Controllers\Readers',
                'App\Http\Controllers\Serving',
                'App\Readers',
                'App\Search',
                'App\Serving',
                'App\Session',
                'App\Tls',
            ],
            'mutation_groups' => [
                // Pure decision logic over untrusted input.
                'pure deciders' => [
                    'classes' => [
                        'App\Auth\CidrRange',
                        'App\Branding\ContrastGate',
                        'App\Artifacts\ChromeInjector',
                        'App\Search\QueryParser',
                        'App\Search\SearchRanking',
                        'App\Search\SearchGenerations',
                    ],
                    'tests' => [
                        'tests/Unit/Auth/CidrRangeTest.php',
                        'tests/Feature/InvitationAndTokenTest.php',
                        'tests/Feature/Providers/ProviderCorpusTest.php',
                        'tests/Unit/Branding',
                        'tests/Unit/Artifacts/ChromeInjectorTest.php',
                        'tests/Feature/Addons/AddonsCorpusTest.php',
                        'tests/Unit/Search',
                        'tests/Feature/Search/SearchCorpusTest.php',
                        'tests/Feature/Search/ExitCriteriaTest.php',
                        'tests/Feature/Search/SearchGenerationsTest.php',
                    ],
                ],
                'access' => [
                    'classes' => ['App\Access\EffectiveAccess'],
                    'tests' => ['tests/Unit/Access', 'tests/Feature/Access'],
                ],
                'resolver' => [
                    'classes' => ['App\Serving\Resolver'],
                    'tests' => [
                        'tests/Feature/Serving/ResolverTest.php',
                        'tests/Feature/Serving/CanonicalPathTest.php',
                        'tests/Feature/Serving/ComponentCeilingServingTest.php',
                        'tests/Feature/Versions/VersionRoutingTest.php',
                        'tests/Feature/Collections/CollectionServingTest.php',
                    ],
                ],
                'grants' => [
                    'classes' => ['App\Readers\Grants\GrantVerifier'],
                    'tests' => ['tests/Feature/Readers/GrantTest.php'],
                ],
                'saml' => [
                    'classes' => [
                        'App\Auth\Providers\Saml\ResponseValidator',
                        'App\Auth\Providers\Saml\SignatureVerifier',
                    ],
                    'tests' => ['tests/Feature/Saml'],
                ],
                'ingestor' => [
                    'classes' => ['App\Artifacts\ArtifactIngestor'],
                    /*
                     * OpenApiIngestTest because the ingestor writes the API
                     * reference's bundle and pages (§8.23.2), and only that
                     * file ingests an `openapi/` tree. Without it the job
                     * found 22 mutants on lines no test it ran reached (RM-414).
                     */
                    'tests' => ['tests/Feature/Artifacts', 'tests/Feature/OpenApi/OpenApiIngestTest.php'],
                ],
            ],
        ],
        'release' => [
            'requires_asvs_matrix' => true,
            'requires_sbom' => true,
            'requires_signed_provenance' => true,
        ],

        /*
         * 🛑 Ceilings on the ways round the floors (SPEC 9.4;
         * CI-14). A PHPStan level means less with errors ignored under it,
         * the taint run less with findings suppressed, and a green suite less
         * with tests that skip. Each number here must EQUAL what the tree
         * holds, and GateCeilingsTest says how each is counted and lists every
         * site. Lower one in the commit that removes an ignore, a suppression
         * or a skip. Raising one is lowering a gate: the `thresholds` job
         * fails it, and the argument for it is a SPEC 9.4 amendment.
         *
         * Skips are counted as places in the source, not as tests a run
         * skipped, because a run's count depends on which services the
         * machine has and would flake.
         *
         * The taint baseline is the fourth way round (CI-05): each occurrence
         * in psalm-baseline.xml is a flow the taint run accepts without
         * reporting it, so the file is held like the suppressions. A new flow
         * is fixed, not baselined, and one triaged as acceptable lands with a
         * SPEC 9.4 amendment, like any other raised ceiling.
         */
        'ceilings' => [
            'phpstan_ignores' => 5,
            'psalm_suppressions' => 74,
            'psalm_taint_baseline' => 29,
            'test_skips' => 20,
        ],
    ],

    /*
    |---------------------------------------------------------------------------
    | Edge driver (SPEC 11.3, ADR 0001)
    |---------------------------------------------------------------------------
    | Both drivers exist from day one behind one ArtifactHandoff interface and
    | both run in the CI matrix. caddy-intercept is the default because it
    | preserves the application's response headers through the handoff natively;
    | nginx-accel replaces the whole header set and needs the re-emission list in
    | its own configuration (SPEC 8.9.8).
    */
    /*
     * SPEC 9.3.2 (RM-526): how long a CDN may keep a public document, in
     * seconds; 60 to 86400. Uncast, so a value that is not a number leaves the
     * default of 60, the browser's. Raise it only with a purge by `Cache-Tag`
     * in place: DocUp purges nothing itself.
     */
    'cache' => [
        'cdn_max_age' => env('DOCUP_CDN_MAX_AGE'),
    ],

    'edge' => [
        'driver' => env('DOCUP_EDGE_DRIVER', 'caddy-intercept'),
        'internal_prefix' => '/_internal',

        /*
        |-----------------------------------------------------------------------
        | 🛑 SPEC 8.9.4 and SPEC 17's Phase 26b criterion: the trusted hop count
        |-----------------------------------------------------------------------
        | Which addresses in front of the application are DocUp's own, so that
        | `$request->ip()` is the READER's address rather than the edge's.
        |
        | 🛑 What leaving it unset costs. With no trusted proxy, `$request->ip()`
        | returns `REMOTE_ADDR` — the edge container — so SPEC 8.12.17's
        | `ip_allowlist` gate compares the EDGE's address against the operator's
        | allowlist. Either it matches nothing, or an operator debugging "my
        | allowlist never works" reads the address out of their logs, allowlists
        | it, and makes the gate satisfied for every reader on the internet.
        | SPEC 8.12.7 keeps a requirement from resting on a gate alone, so the
        | blast radius is a narrowing that does not narrow rather than public
        | access — silently, which is worse.
        |
        | Empty means trust nothing, which is SAFE: `X-Forwarded-For` is ignored
        | entirely and `ip()` is the direct peer. An installation with no `ip_allowlist` binding needs
        | nothing here.
        |
        | 🛑 Explicit addresses and CIDRs only, comma-separated (§8.9.5, RM-107).
        | `*`, `private` and a `/0` are refused at boot. In the shipped Caddy
        | topology the application IS the edge and its ports are published, so
        | `*` trusted the client itself and let any client choose its own
        | address. Name the proxy's own address or CIDR.
        */
        'trusted_proxies' => env('DOCUP_TRUSTED_PROXIES', ''),

        /*
        |-----------------------------------------------------------------------
        | 🛑 SPEC 8.12.13's enforcement ladder
        |-----------------------------------------------------------------------
        | Two topologies from one grant, and the default is the one with
        | nothing at the edge to misconfigure:
        |
        |   `a` — every request authorised in PHP, bytes handed off by internal
        |         redirect. The shipped compose file.
        |   `c` — edge-local token verification.
        |
        | 🛑 Tier C carries a MANDATORY condition and `docup:doctor` refuses it
        | without one: "the edge MUST consume a revocation epoch feed at
        | ≤5-second intervals and refuse any grant below the current epoch …
        | Without that feed, a project flipped public→private keeps serving to
        | anonymous readers for the grant lifetime — the largest exposure window
        | any design in this area produces."
        |
        | `epoch_feed_seconds` is the operator asserting how often their edge
        | polls SPEC 20.2's feed. Unset means "not configured", which is what
        | `doctor` refuses Tier C for — a default would be the application
        | asserting something only the edge knows.
        */
        'enforcement_tier' => env('DOCUP_ENFORCEMENT_TIER', 'a'),
        'epoch_feed_seconds' => env('DOCUP_EDGE_EPOCH_FEED_SECONDS'),
    ],

    /*
    |---------------------------------------------------------------------------
    | Reader authentication (SPEC 8.12.4, SPEC 8.12.17)
    |---------------------------------------------------------------------------
    | 🛑 Everything here is OFF unless an operator turns it on, and that is the
    | specification's own instruction rather than a cautious default: SPEC
    | 8.12.17 marks `header_trust` "installation only, off by default", and it is
    | the only one of eleven drivers so marked.
    |
    | `mtls` and `header_trust` authenticate a reader from a fact the TLS
    | terminator established and forwarded in a header. DocUp never terminates
    | TLS (SPEC 11.3), so there is no way for it to check that fact itself - and
    | an installation that has not said WHICH hop may assert must not believe
    | any of them. Hence the hard prerequisite below.
    |
    | 🛑 None of these headers resolves a project. SPEC 8.9.4: "No request
    | header MUST act as a project, version or tenant selector, in any
    | environment." The project comes from the Host and the path, and
    | `EdgeAssertion` refuses to read a header whose name is any spelling of the
    | host. These name a READER.
    */
    'auth' => [
        /*
        | SPEC 8.12.4's installation-level restriction on which driver types a
        | project administrator may configure. EMPTY means "every registered
        | type", which is the only safe default for an allowlist of features:
        | an empty-means-nothing default would leave a fresh installation unable
        | to configure any authentication at all, and the first thing an
        | operator would reach for is the flag that disables the check.
        |
        | 🛑 `header_trust` is NOT governed by this list, in either direction -
        | see `DriverRegistry::REQUIRES_NAMING`. It must be named explicitly and
        | the permissive default does not reach it.
        */
        'permitted_types' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('DOCUP_PERMITTED_AUTH_TYPES', '')),
        ))),

        /*
        | SPEC 8.12.2: "Third-party drivers MUST be installable without
        | migrations" (RM-133 C-13). A package registers its driver
        | class here - from its service provider, with
        |   config()->push('docup.auth.drivers', VendorDriver::class);
        | - and `DriverRegistry` admits it only if it is sound: an
        | `AuthComponent`, a type that names no first-party driver, and a
        | `binding` or `gate` leaf. `docup:doctor` reports any it refused.
        |
        | 🛑 A third-party type is OFF until DOCUP_PERMITTED_AUTH_TYPES names it,
        | as `header_trust` is: installing a package must not open a new way in.
        */
        'drivers' => [],

        /*
        | SPEC 8.12.17's `header_trust`: an identity the terminator asserts.
        |
        | 🛑 The secret header is not optional and the driver's probe fails
        | without it. A terminator that sets the subject header only for an
        | AUTHENTICATED reader passes an unauthenticated reader's own header
        | through untouched - which is oauth2-proxy's default - so the subject
        | header alone is forgeable with one curl. The shared secret is what
        | distinguishes the terminator's assertion from a client's copy of it.
        |
        | Set the same value at the terminator and on the binding, e.g.
        |   proxy_set_header X-DocUp-Assertion "<the binding's secret>";
        */
        'asserted_identity' => [
            'subject_header' => env('DOCUP_ASSERTED_SUBJECT_HEADER', ''),
            'secret_header' => env('DOCUP_ASSERTED_SECRET_HEADER', ''),
        ],

        /*
        | SPEC 8.12.17's `mtls`: a client certificate the terminator verified.
        |
        | 🛑 The verdict header is not optional either, and the bypass it closes
        | is worth knowing: nginx's `ssl_verify_client optional` forwards
        | `$ssl_client_escaped_cert` EVEN WHEN VERIFICATION FAILED. A driver
        | reading only the certificate would accept a self-signed one an
        | attacker minted with the right issuer DN, because the issuer DN is a
        | field in a document the attacker wrote. One line at the terminator:
        |   proxy_set_header X-Client-Verify $ssl_client_verify;    # nginx
        |   header_up X-Client-Verify SUCCESS                       # Caddy
        |
        | `format` names how the terminator spells a certificate in a header.
        | nginx's `$ssl_client_escaped_cert` is `escaped_pem`; Caddy's and
        | HAProxy's base64 DER is `der_base64`. Stated rather than sniffed: a
        | sniffer that guesses wrong on one certificate in a thousand produces
        | one reader who cannot read anything and no diagnosis.
        */
        'client_certificate' => [
            'header' => env('DOCUP_CLIENT_CERTIFICATE_HEADER', ''),
            'format' => env('DOCUP_CLIENT_CERTIFICATE_FORMAT', 'escaped_pem'),
            'verdict_header' => env('DOCUP_CLIENT_CERTIFICATE_VERDICT_HEADER', ''),
            'verdict_success' => env('DOCUP_CLIENT_CERTIFICATE_VERDICT_SUCCESS', 'SUCCESS'),
        ],
    ],

    /*
    |---------------------------------------------------------------------------
    | Search (SPEC 8.16.1, ADR 0004)
    |---------------------------------------------------------------------------
    | MySQL FULLTEXT is the shipped default so that a default installation needs
    | no search service. Measured at 200k sections: 10 ms unfiltered, 80 ms with
    | the mandatory scope filter, because the WHERE defeats the early-LIMIT
    | optimisation and cost scales with match-set size rather than result limit.
    */
    'search' => [
        'driver' => env('DOCUP_SEARCH_DRIVER', 'mysql_fulltext'),
        'meilisearch_recommended_above_sections' => 200_000,

        /*
         * 🛑 How many searches the default engine runs at once, across the
         * installation (RM-413, `App\Search\SearchPlaces`). InnoDB holds a
         * search's whole match set in memory: about 0.7 KB for each matching
         * section, so 360 MB for a word in all of 500,000 and 7 MB in all of
         * 10,000. Eight at once is about 2.9 GB at the first size. A search
         * that finds no place free is answered "busy" at once (503 with
         * `Retry-After`). 0 turns the limit off. Meilisearch is not limited
         * here: it is a service with its own.
         *
         * Not cast here: `SearchPlaces` reads a mistake as the default, where
         * `(int)` would make it 0, which turns the limit off.
         */
        'concurrency' => env('DOCUP_SEARCH_CONCURRENCY', 8),

        /*
         * SPEC 8.16.1's optional engine. Absent by default, which is the whole
         * point of the default driver: a fresh installation needs no service.
         *
         * 🛑 The key is read from the environment and NEVER committed. SPEC
         * 8.12.21 forbids a search-engine token reaching a browser at all —
         * "Meilisearch tenant tokens are plain HS256 — readable by the browser
         * and unrevocable before expiry" — and DocUp mints none: SPEC 8.16.6
         * requires search to be proxied server-side, so the only key in the
         * system is this admin key and it stays in the application process.
         *
         * `url` is INSTALLATION configuration, in the same class as `DB_HOST`,
         * which is why it is not subject to SPEC 8.3.9's address policy —
         * `App\Egress\MeilisearchTransport` says so at length and takes a path
         * rather than a URL so that nothing can point it elsewhere.
         */
        'meilisearch' => [
            'url' => env('DOCUP_MEILISEARCH_URL'),
            'key' => env('DOCUP_MEILISEARCH_KEY'),
            'index' => env('DOCUP_MEILISEARCH_INDEX', 'docup_search'),
            'timeout_seconds' => (int) env('DOCUP_MEILISEARCH_TIMEOUT', 5),
        ],
    ],

    /*
    |---------------------------------------------------------------------------
    | Telemetry (SPEC 8.22.12)
    |---------------------------------------------------------------------------
    | 🛑 Off by default, opt-in, aggregate only, and it will never gate a feature.
    */
    /*
    |---------------------------------------------------------------------------
    | Documentation Content-Security-Policy (SPEC 8.14.15, SPEC 8.14.10)
    |---------------------------------------------------------------------------
    | 🛑 PERMISSIVE by default, and SPEC 8.14.15 states the reason rather than
    | leaving it to taste: "A strict CSP breaks Sphinx inline scripts, MathJax
    | and Mermaid; shipping it by default produces a flood of bug reports and
    | operators who disable CSP entirely."
    |
    | The default policy is three directives — `frame-ancestors` (SPEC 8.14.16's
    | per-project token), `base-uri` and `object-src` — and nothing else. Strict
    | mode adds SPEC 8.14.10's `img-src`/`font-src`/`connect-src` set, which
    | exists to kill CSS exfiltration.
    |
    | 🛑 That vector arrives with SPEC 8.14.9's per-project custom CSS, which
    | SPEC 18.22's pre-decided consequence says not to build, and which is not
    | built. So an installation that has not enabled custom CSS — every
    | installation today — gains nothing from strict mode and may lose a
    | generator's inlined font. Off is the honest default.
    |
    | 🛑 CSP `sandbox` is NEVER emitted on documentation, at any setting:
    | SPEC 8.14.15 forbids it because an opaque origin cannot read the `__Host-`
    | cookie SPEC 8.12.10's reader session depends on. There is no flag for it.
    */
    'csp' => [
        // Read strictly (RM-686): `1` was not strict.
        'documentation_strict' => Features::affirmative(env('DOCUP_CSP_DOCUMENTATION_STRICT'), false),
    ],

    /*
    |---------------------------------------------------------------------------
    | Telemetry and the security-advisory check (SPEC 8.22.12)
    |---------------------------------------------------------------------------
    | 🛑 "Telemetry MUST be **off by default and opt-in**, aggregate only
    | (version, PHP and MySQL version, bucketed project and version counts,
    | enabled drivers), never hostnames, domains or email addresses, one
    | documented payload, one endpoint, trivially disabled, with a written
    | promise it will never gate a feature."
    |
    | 🛑 **The written promise, in the repository: telemetry will never gate a
    | feature.** No capability, no limit, no warning and no nag depends on
    | whether an installation sends it. `App\Telemetry\Telemetry` is the only
    | reader of the flag and `TelemetryArchitectureTest` fails CI on a second
    | one, which is what makes this a property rather than a sentence.
    |
    | Both switches are §8.22.10 feature flags, declared in
    | `config/features.php` and read through its registry — so turning either
    | on is audited, and the invariant that no security control defaults open
    | applies to them by construction. The two keys below are where the
    | registry reads the installation value from.
    |
    | 🛑 **No endpoint ships.** There is no default URL, because a default
    | would mean an operator who typed `DOCUP_TELEMETRY=true` started sending
    | to a host they never chose. Enabled with no endpoint is reported by
    | `docup:telemetry` and by `doctor` rather than failing silently.
    |
    | The advisory check is SEPARATE and §8.22.12 says it is worth more than
    | telemetry. Its privacy cost, stated as plainly as the clause asks: it
    | reveals this installation's IP address and its version to whoever serves
    | the feed. It sends no payload at all.
    */
    'telemetry' => [
        'enabled' => env('DOCUP_TELEMETRY', false),
        'advisory_check' => env('DOCUP_ADVISORY_CHECK', false),
        'endpoint' => env('DOCUP_TELEMETRY_ENDPOINT'),
        'advisory_endpoint' => env('DOCUP_ADVISORY_ENDPOINT'),
    ],

    /*
     * Errors in the dashboard's own pages, reported from the browser to
     * Sentry (SPEC 15.1, RM-376). Separate from DOCUP_SENTRY_DSN because it
     * sends from people's browsers rather than from this server, and it
     * opens the dashboard's Content-Security-Policy to the DSN's host. Off
     * unless set; documentation pages never load it. The server-side
     * settings are config/sentry.php's.
     */
    'error_reporting' => [
        'browser_dsn' => env('DOCUP_SENTRY_BROWSER_DSN') ?: null,
    ],

    /*
     * §8.24.17: the installation's default for each kind of AI user agent a
     * project's robots.txt may ask to stay away, used where a project says
     * `inherit`. `allow` or `refuse`; shipped as allow, so an upgrade changes
     * no installation's robots.txt. Anything but `refuse` reads as allow.
     * These are requests a crawler may ignore: only access control stops one.
     */
    /*
     * §8.24's MCP server: AI agents reading the documentation as their reader
     * may. 🛑 Off by default, and off at every level until turned on (§8.24.1):
     * the operator enables it here, an organisation administrator chooses
     * `opt_in` or `opt_out`, and a project may be hidden.
     *
     * `anonymous` lets an agent with no credential read the public pages of
     * exposed projects. Off by default too, and `docup:doctor` reports it while
     * it is on. `origins` is the browser-origin allowlist (§8.24.2): empty, a
     * request carrying an `Origin` header is refused, so no web page can drive
     * the endpoint from a reader's browser.
     */
    'mcp' => [
        'enabled' => (bool) env('DOCUP_MCP_ENABLED', false),
        'anonymous' => (bool) env('DOCUP_MCP_ANONYMOUS', false),
        'origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('DOCUP_MCP_ORIGINS', ''))))),
    ],

    /*
     * §8.24.15's limiters, in requests a minute, each uncast so that a value
     * that is not a number leaves App\Enums\LimiterName's default in force
     * instead of a limit of nought. `docup:limits` shows what is in force and
     * sets an organisation's own.
     */
    'limits' => [
        'mcp_principal' => env('DOCUP_LIMIT_MCP_PRINCIPAL'),
        'mcp_client' => env('DOCUP_LIMIT_MCP_CLIENT'),
        'mcp_anonymous' => env('DOCUP_LIMIT_MCP_ANONYMOUS'),
        'oauth_authorize' => env('DOCUP_LIMIT_OAUTH_AUTHORIZE'),
        'oauth_token' => env('DOCUP_LIMIT_OAUTH_TOKEN'),
        'oauth_token_client' => env('DOCUP_LIMIT_OAUTH_TOKEN_CLIENT'),
        'reader_sign_in' => env('DOCUP_LIMIT_READER_SIGN_IN'),
        // RM-808 (B24-2): API requests whose token is missing or refused, from one address; App\Api\RateLimits::ANONYMOUS_PER_MINUTE when unset.
        'api_refused' => env('DOCUP_LIMIT_API_REFUSED'),
    ],

    'ai_crawlers' => [
        'training' => env('DOCUP_AI_TRAINING_CRAWLERS', 'allow'),
        'search' => env('DOCUP_AI_SEARCH_CRAWLERS', 'allow'),
        'user' => env('DOCUP_AI_USER_AGENTS', 'allow'),
    ],

    /*
     * The release identifier: what the `RELEASE` file at the root of the tree
     * says, or null when the tree is not a release.
     *
     * 🛑 Read from the tree and never from the environment (RM-261). A tagged
     * release carries its number there and the release workflow refuses a tag
     * that does not match, so an operator who checks out a release has the
     * stamp `docup:upgrade` needs without setting anything. Between releases
     * the file says `unreleased`, and `docup:upgrade` refuses the tree while
     * telemetry reports `unknown` rather than a number this code invented.
     */
    'release' => ReleaseLine::stampIn(base_path('RELEASE')),

    /*
    |---------------------------------------------------------------------------
    | Operations (SPEC 10.9, SPEC 15.3)
    |---------------------------------------------------------------------------
    | 🛑 The maintenance window, and why it is the operator's to nominate.
    |
    | §10.9 requires two pieces of table maintenance that take a lock: a
    | scheduled `OPTIMIZE TABLE` on `search_documents`, and the partition repair
    | that reorganises a catch-all holding rows. Both are needed, and both stall
    | writes while they run — so earlier phases built the work and declined to
    | schedule it, on the grounds that an application picking its own window
    | would pick it wrong on most installations.
    |
    | This key is the answer to that, and it is deliberately UNSET by default.
    | Unset means no window, no scheduled reclaim, and the same reporting those
    | commands already do; `docup:doctor` says so rather than leaving an
    | operator to discover that `search_documents` has been growing for a year.
    | Set it and the reclaim is scheduled in the window named — which is what
    | §10.9 means by work that "belongs in the maintenance window".
    |
    | Format: a three-letter day and a 24-hour UTC time, `sun 04:00`. Anything
    | this cannot parse is treated as unset, because a window that silently
    | started at midnight on a day nobody chose is worse than none.
    */
    'operations' => [
        'maintenance_window' => env('DOCUP_MAINTENANCE_WINDOW'),
        'maintenance_window_minutes' => env('DOCUP_MAINTENANCE_WINDOW_MINUTES', 120),
    ],

    /*
    |---------------------------------------------------------------------------
    | Observability (SPEC 15.1, SPEC 20.2)
    |---------------------------------------------------------------------------
    | 🛑 The Prometheus endpoint is token-gated, and unconfigured it 404s.
    |
    | The exposition names every organisation with work queued and publishes the
    | installation's 404 rate, build failure classes and certificate issuance
    | record. Most exporters serve that unauthenticated because most exporters
    | sit on a private network; §11.2's profile is one node and one proxy, and
    | "it is on a private network" is an assumption about somebody else's
    | infrastructure rather than something this software can check.
    |
    | 🛑 There is deliberately no default and no generated value. A shipped
    | default would be in every installation and therefore in none of them
    | securely, and a value generated at boot would differ between replicas
    | (§15.5) and change on every container restart, which is a scrape
    | configuration that breaks itself. `docup:doctor` reports the endpoint as
    | unexposed until an operator sets one, and says how.
    |
    | Generate: `openssl rand -base64 32`
    */
    'metrics' => [
        'token' => env('DOCUP_METRICS_TOKEN'),
    ],

    /*
    |---------------------------------------------------------------------------
    | Log format (SPEC 15.1)
    |---------------------------------------------------------------------------
    | SPEC 15.1 asks for "structured JSON logs with a request identifier
    | propagated into build logs", so JSON is the DEFAULT rather than an opt-in.
    | A requirement an operator has to switch on is a requirement most
    | installations will not have, and the whole value of a structured log is
    | that the aggregator can rely on every line being parseable.
    |
    | `text` exists for exactly one case, and it is in the exit criteria: the
    | first fifteen minutes, when somebody who has just run `git clone` is
    | reading `docker compose logs -f app` and a wall of JSON tells
    | them less than a wall of text. It changes the FORMATTER only - the
    | correlation identifier is on the record either way, because SPEC 15.1
    | requires it and a format knob must not be able to turn a requirement off.
    |
    | Any value other than `text` means JSON, deliberately: a typo should leave
    | the installation compliant, not quietly unstructured.
    */

    'logging' => [
        'format' => env('DOCUP_LOG_FORMAT', 'json'),
    ],

    /*
    |---------------------------------------------------------------------------
    | Audit log (SPEC 8.22.1, SPEC 20.3)
    |---------------------------------------------------------------------------
    | 🛑 `k_audit` is held OUTSIDE `APP_KEY`, which §8.22.1 requires and which
    | is worth understanding rather than copying.
    |
    | `APP_KEY` decrypts provider secrets and session payloads, so the
    | application needs it constantly and it is the key most likely to be
    | rotated, escrowed, copied into a second environment, or pasted into a
    | support channel. An audit key must be harder to reach than that: whoever
    | holds it can forge a chain that verifies, which is the one thing the chain
    | exists to prevent. Separating them also means rotating `APP_KEY` — which
    | §15.2 has a documented procedure for — does not invalidate the audit log.
    |
    | Rotation is a real operation and needs its own design (old events must
    | stay verifiable — which means a key version on every event row, in an
    | append-only table), so it is deliberately absent here rather than
    | half-implemented.
    |
    | Audit-key rotation belongs with §17's "`APP_KEY` escrow and the
    | IdP-secret re-entry procedure; `keys:rotate`", and §15.2 asks whether
    | `keys:rotate` re-wraps data keys online. The operator docs say plainly
    | that it is unimplemented.
    */
    'audit' => [
        'key' => env('DOCUP_AUDIT_KEY'),

        // 🛑 The retention figure is NOT here. It lives in
        // `config/retention.php` under `audit_events` — §8.22.8's one
        // retention block — because §20.3 gives it a floor (365 days, PCI
        // DSS 4.0.1 §10.5.1) that has to be applied somewhere, and a value
        // with no reader is a published promise nothing keeps.
        // `audit_events` is also the one class the application cannot purge: §8.22.1 gives the app user
        // INSERT and SELECT only, so the block names the maintenance
        // principal below as its owner and `retention:report` says so.

        /*
         * 🛑 §8.22.1's anchors, stored where the database is not.
         *
         * Phase 35's exit criterion asks for an anchor verified against an
         * "independently stored digest", and the word doing the work is
         * INDEPENDENTLY. An anchor in `audit_anchors` is in the database, so an
         * attacker holding database credentials and `k_audit` rewrites the
         * events, recomputes the chain, recomputes the anchor signature, and
         * `audit:verify` reports everything clean. The append-only triggers
         * refuse the APPLICATION; they do not refuse somebody who can drop a
         * trigger.
         *
         * So every anchor is also appended to this file, at anchor time, with
         * no step an operator can forget. `audit:verify` compares the two
         * stores and reports a disagreement in either direction.
         *
         * 🛑 Its value is the independence of the storage, which is
         * operational rather than cryptographic. On the same disk, writable by
         * the same account that holds the database password, it is one more
         * obstacle rather than two independent ones — and the file is
         * line-chained, so editing it is not a one-line UPDATE. Off-box is
         * better and §8.22.1's external sink is better still.
         * `App\Audit\AnchorDigest` says so in the file's own header and
         * `doctor` says so to the operator, because an operator who believes
         * their anchors are tamper-proof will not ship them anywhere.
         *
         * Unset means no digest. `doctor` reports that as a finding rather than
         * failing: an installation that has not configured one is not broken,
         * it is unprotected against a specific attacker, and the difference
         * belongs in the output.
         */
        'anchor_digest' => env('DOCUP_AUDIT_ANCHOR_DIGEST'),

        // §8.22.1's maintenance principal is `database.connections.maintenance`.
        // Its account name is fixed there, not configured here: see that file.
    ],

];
