# The ASVS 5.0.0 self-assessment

<!-- GENERATED FILE. Do not edit. Run `php artisan docup:asvs --publish`.
     The source is `resources/assurance/asvs-matrix.yaml`; this page is
     generated from it so the two cannot disagree, and a test asserts it. -->

DocUp's own assessment of its security against the OWASP Application Security
Verification Standard (ASVS), requirement by requirement. Use it to decide
whether DocUp's controls meet your needs.

**DocUp does not claim ASVS Level 2.** Nobody independent has reviewed this
assessment, and no independent penetration test has been done.

The checklist is **OWASP ASVS 5.0.0 Level 2**, with Level 3 on file handling,
authorisation, sandboxing and security logging. In 5.0.0, a requirement's level
is the *lowest* level at which it applies, so Level 2 means every Level 1 and
Level 2 requirement: 269 of the standard's 345 in all, once the Level 3 areas
are added.

Every one of them has an entry below, and each entry has one of four results:

| Result | What it means |
|---|---|
| **Tested** | Named tests prove it. CI runs them, and renaming a test fails the matrix check, so an entry cannot quietly become fiction. |
| **Compensating** | **Not met as written.** The entry states the control DocUp has instead, what it does *not* cover, and the date it was accepted. |
| **Not met** | DocUp does not do this. The entry says what is missing, what limits the effect, and the date that was accepted. |
| **Not applicable** | The requirement concerns something DocUp does not have, and the entry says why. |

## Before you rely on a compensating control

Each control here was written during DocUp's development, and accepted by the
sign-off on its own commit. **That is a maintainer's attestation, not an
independent review.** DocUp makes your own compliance possible; it does not
confer it.

So read each control, and decide whether *you* accept it. An entry's value is its
reasoning, written out in full for that purpose, not the fact that someone
accepted it.

Requirement text is not reproduced here: read it in the [published
standard](https://github.com/OWASP/ASVS). Each entry states its claim in DocUp's
own words instead, so you can check it.

## Coverage

| Chapter | Requirements | Tested | Compensating | Not met | Not applicable |
|---|---|---|---|---|---|
| V1 Encoding and Sanitization | 27 | 21 | 0 | 0 | 6 |
| V2 Validation and Business Logic | 11 | 11 | 0 | 0 | 0 |
| V3 Web Frontend Security | 19 | 17 | 1 | 0 | 1 |
| V4 API and Web Service | 10 | 6 | 2 | 0 | 2 |
| V5 File Handling | 13 | 12 | 1 | 0 | 0 |
| V6 Authentication | 35 | 27 | 1 | 5 | 2 |
| V7 Session Management | 18 | 16 | 0 | 2 | 0 |
| V8 Authorization | 13 | 10 | 1 | 0 | 2 |
| V9 Self-contained Tokens | 7 | 7 | 0 | 0 | 0 |
| V10 OAuth and OIDC | 29 | 25 | 0 | 0 | 4 |
| V11 Cryptography | 14 | 13 | 0 | 0 | 1 |
| V12 Secure Communication | 9 | 8 | 1 | 0 | 0 |
| V13 Configuration | 14 | 11 | 3 | 0 | 0 |
| V14 Data Protection | 9 | 8 | 1 | 0 | 0 |
| V15 Secure Coding and Architecture | 17 | 17 | 0 | 0 | 0 |
| V16 Security Logging and Error Handling | 17 | 15 | 2 | 0 | 0 |
| V17 WebRTC | 7 | 0 | 0 | 0 | 7 |
| **Total** | **269** | **224** | **13** | **7** | **25** |

## V1 Encoding and Sanitization

### V1.1.1

**Tested** · Level 2

🛑 Decoded once, before any decision, and never again afterwards. The canonical-path corpus is the proof: double-encoded traversal, overlong UTF-8, a NUL byte and a backslash are each refused with the identifier the corpus commits to, and the refusal happens before any cache lookup - an ordering that is the whole defence.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Serving/CanonicalPathTest.php::test_a_hostile_path_is_refused_with_the_status_the_corpus_commits_to`
- `tests/Feature/Serving/CanonicalPathTest.php::test_one_document_has_exactly_one_accepted_spelling`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_a_hostile_archive_is_refused_with_the_committed_identifier`

</details>

### V1.1.2

**Tested** · Level 2

Encoding happens at the interpreter, not before it: Blade escapes by default in the dashboard, the branding compiler is the only thing that emits a custom property and it emits through a grammar, and the generated AI surfaces escape a hostile title at the point of writing.

<details><summary>Evidence (3)</summary>

- `tests/Arch/BrandingArchitectureTest.php::test_only_the_compiler_emits_a_custom_property`
- `tests/Arch/BrandingArchitectureTest.php::test_only_the_grammar_parses_a_branding_value`
- `tests/Feature/Seo/GeneratedArtifactsTest.php::test_llms_txt_escapes_a_hostile_title`

</details>

### V1.2.1

**Tested** · Level 1

🛑 The one place project-controlled data becomes markup or CSS is the branding registry, and it is a closed grammar: forty-five tokens, none of which admits raw markup or script, and none of whose value types can name a scheme or a host. A header a tenant sets cannot carry a serving decision or a newline.

<details><summary>Evidence (4)</summary>

- `tests/Arch/BrandingArchitectureTest.php::test_no_token_type_admits_raw_markup_or_script`
- `tests/Arch/BrandingArchitectureTest.php::test_no_value_type_names_a_scheme_or_a_host`
- `tests/Feature/Api/HeaderPolicyApiTest.php::test_a_value_carrying_a_newline_is_refused`
- `tests/Feature/Api/HeaderPolicyApiTest.php::test_a_header_that_carries_a_serving_decision_is_refused`

</details>

### V1.2.2

**Tested** · Level 1

🛑 A redirect target is validated against proven hosts, not encoded and hoped for: an absolute target to an unproven host is refused outright. A navigation link may be external but never a scheme handler, which is where `javascript:` and `data:` would arrive.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Redirects/RedirectRuleTest.php::test_an_absolute_target_to_an_unproven_host_is_refused`
- `tests/Feature/Redirects/RedirectRuleTest.php::test_an_absolute_target_to_a_proven_host_is_accepted`
- `tests/Unit/Composition/NavigationTest.php::test_a_layout_link_may_be_external_but_never_a_scheme_handler`

</details>

### V1.2.3

**Tested** · Level 1

Every JSON response is built by a declared presenter and validated against a body the kernel produced, so a field cannot be interpolated into JSON by hand. The search path is the one place a user's string is echoed, and a hostile query never becomes a filter or an exclusion.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Api/OpenApiTest.php::test_every_declared_response_is_validated_against_a_body_the_kernel_produced`
- `tests/Feature/Search/EngineContractTest.php::test_an_operator_like_query_degrades_to_terms`
- `tests/Feature/Seo/GeneratedArtifactsTest.php::test_llms_txt_escapes_a_hostile_title`

</details>

### V1.2.4

**Tested** · Level 1

🛑 Values reach the database as bindings: through Eloquent, through the query builder, or as the bindings of a raw statement, which takes its identifiers from code and never from input. The architecture tests enforce the seams rather than trusting them: a UUIDv7 BINARY(16) key is resolved through canonical binding rather than string concatenation, tenancy is a scope no query may escape, and no permitted exception selects a secret column. The taint scan on each release pull request follows input into every query.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Auth/InjectionInputTest.php::test_sql_in_a_sign_in_matches_nobody`
- `tests/Feature/UuidKeyTest.php::test_find_and_where_in_resolve_canonical_strings`
- `tests/Arch/TenancyTest.php::test_organisation_scoped_models_apply_the_global_scope`
- `tests/Arch/ArchitectureTest.php::test_no_permitted_exception_selects_a_secret_column`
- `tests/Feature/Api/ResourceApiTest.php::test_another_tenants_resource_and_a_malformed_reference_are_both_404`

</details>

### V1.2.5

**Tested** · Level 1

🛑 The strongest row in this chapter. A project's build commands are not escaped into a shell on the host - they are handed to a container with no credential, no database reachability and an egress allowlist, and in the default mode no project-scoped input enters a build container at all. An architecture test is the gate, so the property cannot be lost by a well-meaning refactor.

<details><summary>Evidence (4)</summary>

- `tests/Arch/ArchitectureTest.php::test_no_project_scoped_variable_reaches_a_build_container`
- `tests/Feature/Builds/RunSpecificationTest.php::test_control_characters_are_refused`
- `tests/Feature/Builds/SandboxIsolationTest.php::test_a_build_cannot_reach_a_sibling_on_the_sandbox_network`
- `tests/Feature/Builds/CredentialIsolationTest.php::test_the_build_sandbox_cannot_see_the_fetch_credential`

</details>

### V1.2.6

**Tested** · Level 2

🛑 LDAP filters are built from a template with escaped placeholders, and the refusals are the interesting part: a hostile username cannot restructure the filter, a wildcard beside the placeholder is refused, a filter that selects nobody in particular is refused, and a DN component is escaped by its own rules rather than the filter's - they are different grammars and conflating them is the usual bug.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Ldap/LdapBoundaryTest.php::test_a_hostile_username_cannot_restructure_the_filter`
- `tests/Feature/Ldap/LdapBoundaryTest.php::test_a_wildcard_beside_the_placeholder_is_refused`
- `tests/Feature/Ldap/LdapBoundaryTest.php::test_a_dn_component_is_escaped_by_its_own_rules`
- `tests/Feature/Ldap/LdapBoundaryTest.php::test_a_filter_that_selects_nobody_in_particular_is_refused`
- `tests/Feature/Ldap/LdapBoundaryTest.php::test_an_ordinary_username_is_not_mangled`

</details>

### V1.2.7

**Tested** · Level 2

🛑 The SAML path is the only XPath in the product, and lookups do not descend - the verifier addresses elements by position rather than by a query an attacker could influence, which is also what makes signature wrapping refusable.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Saml/SafeXmlTest.php::test_lookups_do_not_descend`
- `tests/Feature/Saml/SignatureVerifierTest.php::test_a_wrapped_signature_is_refused`
- `tests/Feature/Saml/SignatureVerifierTest.php::test_a_signature_referencing_another_element_is_refused`

</details>

### V1.2.8

**Not applicable** · Level 2

DocUp runs no LaTeX processor.

**Why it does not apply.** DocUp does not generate PDFs, and no build preset includes a TeX distribution. The build-image allowlist is the enforcement: an image outside it is refused, so a LaTeX toolchain cannot be introduced by configuration. Were one added as a preset, V15.1.4's "risky components" row would be where it is named.

### V1.2.9

**Tested** · Level 2

A search term never becomes a regular expression: it is matched as literal text, and a glob by a linear walk. A redirect rule of kind `regex` is the one place a user's own pattern is compiled, by design (RM-713): RegexGuard refuses one prone to catastrophic backtracking, one too long and one that does not compile, before it is saved; it runs within a match budget; a chain of rules inside the hop cap is followed server-side; and the kind can be switched off for the whole installation with `DOCUP_REDIRECT_REGEX`.

<details><summary>Evidence (6)</summary>

- `tests/Unit/Redirects/RegexGuardTest.php::test_catastrophic_backtracking_is_refused_by_the_linter`
- `tests/Unit/Redirects/RegexGuardTest.php::test_an_overlong_pattern_is_refused`
- `tests/Unit/Redirects/RegexGuardTest.php::test_an_uncompilable_pattern_is_refused`
- `tests/Feature/Redirects/RedirectRuleTest.php::test_a_chain_inside_the_cap_is_followed_server_side`
- `tests/Feature/Redirects/RedirectRuleTest.php::test_a_three_rule_cycle_is_rejected`
- `tests/Feature/Search/EngineContractTest.php::test_an_operator_like_query_degrades_to_terms`

</details>

### V1.3.1

**Not applicable** · Level 1

There is no WYSIWYG editor and no rich-text input anywhere.

**Why it does not apply.** Documentation arrives already built, as an archive of bytes DocUp never interprets. The dashboard's inputs are names, slugs, hostnames and policy rules - each validated against its own grammar rather than sanitized - and DocUp has no in-browser editor. There is therefore no untrusted HTML for a sanitizer to clean: V5's archive refusals and V1.2.1's branding grammar are the controls that stand in its place, and both are stricter than sanitization.

### V1.3.2

**Tested** · Level 1

🛑 No `eval`, no `create_function`, no variable function call on user-controlled input, and no dynamic class instantiation outside the declared driver registries - which is itself asserted, because "we do not do that" is not a control until something fails when somebody does.

<details><summary>Evidence (2)</summary>

- `tests/Arch/PresetsTest.php`
- `tests/Arch/ArchitectureTest.php::test_every_registered_driver_is_classified_exactly_once`

</details>

### V1.3.3

**Tested** · Level 2

Dangerous contexts take validated input, not sanitized input - a cap, a grammar and an allowlist each. A header value over the cap is refused with the cap, a path segment over 255 bytes is refused, and a configuration key outside the schema is refused rather than ignored.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Api/HeaderPolicyApiTest.php::test_a_value_over_the_cap_is_refused_with_the_cap`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_it_refuses_a_file_over_the_per_file_cap`
- `tests/Feature/Config/ConfigContractTest.php::test_a_project_scoped_key_is_rejected_by_the_schema`

</details>

### V1.3.4

**Tested** · Level 2

🛑 An SVG inside a documentation tree is served as bytes with `X-Content-Type-Options: nosniff` and a frame-ancestors policy, never parsed; an SVG uploaded as a branding asset goes through the asset pipeline, which refuses a decompression bomb from its header and serves from a separate origin precisely so a scriptable asset cannot reach the dashboard's origin.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Branding/AssetPipelineTest.php::test_a_decompression_bomb_is_refused_from_its_header`
- `tests/Feature/Branding/AssetHostDoctorTest.php::test_sharing_the_dashboard_domain_is_a_failure`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_each_driver_sets_every_preserved_header_exactly_once`

</details>

### V1.3.5

**Tested** · Level 2

🛑 DocUp renders no Markdown, no CSS and no stylesheet of a project's - the build toolchain does that, inside the sandbox, and what arrives is already output. The one expression language on the serving side is the branding grammar, and only the grammar parses a branding value.

<details><summary>Evidence (3)</summary>

- `tests/Arch/ArchitectureTest.php::test_nothing_on_the_serving_path_reads_a_file`
- `tests/Arch/BrandingArchitectureTest.php::test_only_the_grammar_parses_a_branding_value`
- `tests/Feature/Addons/InjectionSafetyTest.php::test_non_html_is_never_touched`

</details>

### V1.3.6

**Tested** · Level 2

🛑 SSRF is the threat this product is most exposed to - it fetches repositories at a user's direction - and it has one hardened client as its sole call site. Scheme, host, port and resolved address are all checked; the address is pinned so DNS cannot change between check and connect; redirects are not followed; every denied class has its own rejection; and a build reaching the cloud metadata endpoint is refused at nftables as well.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Egress/HardenedEgressClientTest.php::test_it_connects_to_the_pinned_address_and_sends_the_original_host`
- `tests/Feature/Egress/HardenedEgressClientTest.php::test_it_refuses_a_disallowed_scheme_and_reports_a_credential_first`
- `tests/Unit/Egress/IpAddressClassifierTest.php::test_every_denied_class_has_a_distinct_rejection`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_a_build_reaching_the_cloud_metadata_endpoint_is_refused`
- `tests/Feature/Source/GitSafetyTest.php::test_it_disables_git_redirect_following`

</details>

### V1.3.7

**Tested** · Level 2

No template is built from untrusted input. Dashboard views are compile-time Blade files; the chrome injected into a built document is an injection into a parsed document rather than a template render, and a non-UTF-8 document is refused and left unchanged rather than coerced.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Addons/InjectionSafetyTest.php::test_a_non_utf8_document_is_refused_and_unchanged`
- `tests/Feature/Addons/InjectionSafetyTest.php::test_an_uninjectable_artifact_warns_per_project_and_falls_back`
- `tests/Feature/Addons/AddonsCorpusTest.php::test_every_injection_case_behaves`

</details>

### V1.3.8

**Not applicable** · Level 2

There is no JNDI; this is a PHP application.

**Why it does not apply.** JNDI is a Java API with no PHP equivalent, and no component of the stack runs on the JVM. The nearest analogue - a directory lookup built from user input - is LDAP, which V1.2.6 covers with eleven refusals.

### V1.3.9

**Not applicable** · Level 2

There is no memcache.

**Why it does not apply.** Valkey is the only cache, reached through a client library with a binary protocol rather than the text protocol memcache injection exploits. Cache keys are still built from canonical identifiers rather than request text, because a key built from unvalidated input is a tenancy bug even where it is not an injection one: the routing cache is keyed on the host alone, and V14.2.2 keeps private content out of shared caches.

<details><summary>Evidence (1)</summary>

- `tests/Feature/Serving/RoutingSnapshotLoaderTest.php::test_the_cache_key_is_the_hosts_alone`

</details>

### V1.3.10

**Tested** · Level 2

No format string takes user input as its format. Every log call passes the message as context rather than interpolating it, which is what makes the redactor able to run last and reach every field.

<details><summary>Evidence (3)</summary>

- `tests/Arch/ArchitectureTest.php::test_every_log_channel_is_structured_with_the_redactor_last`
- `tests/Feature/Builds/BuildLogTest.php::test_a_registered_secret_is_redacted_in_every_encoding`
- `tests/Feature/Docs/LogInventoryPageTest.php::test_the_inventory_states_the_format_and_the_redactor`

</details>

### V1.3.11

**Tested** · Level 2

🛑 Mail is addressed to stored, verified addresses and the subject and body are built from templates, never from a request. A header injection attempt in a display name cannot reach the envelope, and the one-click unsubscribe is a POST that records a stop without needing a token to be trusted.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Auth/InjectionInputTest.php::test_a_line_break_in_a_name_never_becomes_a_mail_header`
- `tests/Feature/Logging/LoggingCorpusTest.php::test_corpus_logging_002_an_inbound_header_cannot_forge_a_record`
- `tests/Feature/Notifications/UnsubscribeTest.php::test_the_one_click_post_records_the_stop_without_a_csrf_token`

</details>

### V1.4.1

**Not applicable** · Level 2

PHP is memory-safe; there is no pointer arithmetic to get wrong.

**Why it does not apply.** Strings and arrays are managed by the runtime, and there is no FFI and no C extension of DocUp's own. The one place application code reads a binary structure from untrusted bytes is the tar reader, which takes each header's fields with `unpack()` and checks every size against the bytes present and the caps before using it, WHILE reading rather than after (RM-713). So the failure an overflow would cause in another language is a refusal here (V5.2.3).

### V1.4.2

**Tested** · Level 2

🛑 Every figure read from configuration or a header is read numerically and clamped to declared bounds, and a figure outside the bounds is clamped AND reported - because silently accepting a nonsense retention period is how a retention policy stops being one.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Retention/RetentionRegistryTest.php::test_a_figure_outside_the_bounds_is_clamped_and_reported`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_the_attempt_counter_is_read_numerically`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_it_refuses_a_tree_over_the_total_size_cap`

</details>

### V1.4.3

**Not applicable** · Level 2

PHP frees its own memory; there are no dangling pointers.

**Why it does not apply.** See V1.4.1. The resource-release question that does apply here is file handles and temporary trees, and it is answered as a behaviour rather than a language property: a failed build's objects are discarded at the terminal state and the garbage collector accounts for every one, which `FailedArtifactDiscardTest` and `GarbageCollectorTest` assert.

### V1.5.1

**Tested** · Level 1

🛑 Untrusted XML is parsed in two places, each restrictive by construction (RM-713). SAML's SafeXml builds no parser for a document with a DOCTYPE, refuses an entity reference while ordinary escapes pass, and refuses too many elements, an oversized response and a comment inside a value - the last being the one that breaks signature verification in other implementations. SvgSanitiser, for an uploaded SVG logo, refuses a DOCTYPE (RM-307), parses with LIBXML_NONET and copies only allowlisted elements and attributes into a fresh document. The third parser, AsvsEvidence, reads the JUnit report of the operator's own test run. An architecture test holds XML parsing to those three files.

<details><summary>Evidence (8)</summary>

- `tests/Feature/Saml/SafeXmlTest.php::test_no_parser_is_constructed_for_a_doctype`
- `tests/Feature/Saml/SafeXmlTest.php::test_an_entity_reference_is_refused_but_escapes_are_not`
- `tests/Feature/Saml/SafeXmlTest.php::test_a_comment_inside_a_value_is_refused`
- `tests/Feature/Saml/SafeXmlTest.php::test_a_document_with_too_many_elements_is_refused`
- `tests/Feature/Saml/SafeXmlTest.php::test_an_oversized_response_is_refused`
- `tests/Feature/Branding/ExitCriteriaTest.php::test_an_svg_with_script_is_sanitised_and_served_from_the_asset_host`
- `tests/Feature/Branding/BrandingCorpusTest.php::test_every_case_produces_its_expected_outcome`
- `tests/Arch/ArchitectureTest.php::test_xml_is_parsed_in_three_files_and_no_more`

</details>

### V1.5.2

**Tested** · Level 2

🛑 Nothing deserialises untrusted data. Queue payloads are internal and carry identifiers rather than objects, a fragment cache never serialises a sealed variable's ciphertext, and the one YAML parser in the product refuses an alias bomb BEFORE expansion and refuses a second document outright.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Config/ConfigContractTest.php::test_a_yaml_alias_bomb_is_refused_before_expansion`
- `tests/Feature/Config/ConfigContractTest.php::test_a_second_document_is_refused`
- `tests/Feature/Builds/FragmentCacheTest.php::test_a_sealed_variable_never_serialises_its_ciphertext`
- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_broadcast_payload_is_a_cursor_and_nothing_else`

</details>

## V2 Validation and Business Logic

### V2.1.1

**Tested** · Level 1

The one structured input a project supplies is `.docup.yaml`, and its rules are a published reference guide plus a schema that refuses anything outside it - including a misspelling, which is reported as a typo rather than as an unsupported feature.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Config/ConfigContractTest.php::test_a_misspelled_conda_key_is_a_typo_rather_than_an_unsupported_feature`
- `tests/Feature/Config/ConfigContractTest.php::test_a_project_scoped_key_is_rejected_by_the_schema`
- `tests/Feature/Docs/DogfoodManualTest.php::test_every_page_in_the_plan_exists`

</details>

### V2.1.2

**Tested** · Level 2

The combinations that have to be consistent are documented where they are refused: a reader-policy rule and the binding it points at, a mount scoped to a preview version, a component ceiling and the version it composes. Each is a write-time refusal naming its own identifier rather than a runtime surprise.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Api/ResourceApiTest.php::test_a_mount_scoped_to_a_preview_version_is_refused_with_422`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_gate_only_rule_is_refused_at_write_time`
- `tests/Feature/Api/ResourceApiTest.php::test_a_service_refusal_becomes_a_422_naming_its_identifier`

</details>

### V2.1.3

**Tested** · Level 2

The limits are published figures, not implementation details: the rule cap, the ingest caps, the rate budgets per credential and per anonymous caller, and the version and storage quotas. The API discovery document publishes its own limits, which is the per-user half this requirement asks for.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Api/RateLimitTest.php::test_the_discovery_document_publishes_the_limits_and_the_credential`
- `tests/Feature/Docs/UploadLimitsPageTest.php::test_every_documented_cap_matches_the_configured_one`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_the_rule_cap_is_enforced`
- `tests/Feature/Artifacts/PublishPointerTest.php::test_a_version_quota_refuses_a_new_version`

</details>

### V2.2.1

**Tested** · Level 1

🛑 Positive validation, and the corpus is how it is proven: every hostile input carries the identifier it must be refused with, and a CI gate that fails when a case has no test driving it. An allowlist is only a control if something has tried to get past it.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Assurance/CorpusCoverageTest.php::test_every_corpus_case_is_claimed_by_a_test`
- `tests/Feature/Config/ConfigCorpusTest.php::test_a_hostile_configuration_is_refused_with_the_committed_identifier`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_a_hostile_archive_is_refused_with_the_committed_identifier`
- `tests/Feature/Builds/RunSpecificationTest.php::test_the_allowlisted_keys_are_accepted`

</details>

### V2.2.2

**Tested** · Level 1

🛑 Nothing client-side decides anything. The reader chrome on documentation pages draws its menus, search and banners from a payload the server has already cut to what this reader may read; the documentation's bytes never traverse PHP and nothing rewrites them on the serving path, the chrome tags having been added once, at publish; and whether a reader may read a page is a server-side function with a single call site (RM-713).

<details><summary>Evidence (3)</summary>

- `tests/Arch/ArchitectureTest.php::test_only_the_access_namespace_decides_reader_access`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_private_version_200s_for_a_member_through_the_gate`
- `tests/Feature/Serving/CanonicalPathTest.php::test_a_hostile_path_is_refused_with_the_status_the_corpus_commits_to`

</details>

### V2.2.3

**Tested** · Level 2

Related items are checked against each other rather than only individually: a widening policy override is refused while a narrowing one is accepted, a credentialled rule cannot also be publicly cacheable, and a composed version with no build does not publish.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_widening_override_is_refused_and_a_narrowing_one_is_accepted`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_credentialled_rule_cannot_be_publicly_cacheable`
- `tests/Feature/Composition/SinglePassPlanTest.php::test_a_composed_version_with_no_build_does_not_publish`

</details>

### V2.3.1

**Tested** · Level 1

🛑 The sequences that matter are the ones where skipping a step is the attack. A key rotation publishes, then promotes, then retires, and a grant signed by a retired key is refused while one signed by a retiring key still verifies; a provider binding reaches `active` only through `verifying`, and a passing probe on a degraded binding does not shortcut to healthy.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Readers/GrantTest.php::test_rotation_publishes_then_promotes_then_retires`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_signed_by_a_retired_key_is_refused`
- `tests/Feature/Providers/ProviderCorpusTest.php::test_a_passing_probe_on_a_degraded_binding_reaches_verifying_not_active`
- `tests/Feature/Readers/GrantTest.php::test_a_stalled_rotation_refuses_to_mint`

</details>

### V2.3.2

**Tested** · Level 2

The documented limits are the enforced limits. The build governor is the clearest case: twenty-six consecutive user failures disable webhook triggering, and 🛑 fifty infrastructure failures disable nothing - because punishing a project for the installation's own outage is a limit that creates an outage.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Builds/BuildGovernorTest.php::test_the_twenty_sixth_consecutive_user_failure_disables_webhook_triggering`
- `tests/Feature/Builds/BuildGovernorTest.php::test_fifty_infrastructure_failures_disable_nothing`
- `tests/Feature/Builds/BuildGovernorTest.php::test_an_infrastructure_failure_does_not_launder_the_counter`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_the_rule_cap_is_enforced`

</details>

### V2.3.3

**Tested** · Level 2

🛑 The publish is the transaction that matters, and it is a pointer swap: a version is published or it is not, and a rollback restores the previous build's bytes exactly. A rolled-back transaction leaves no audit row either, which is the half that would otherwise make the log disagree with the data.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Artifacts/PublishPointerTest.php::test_rollback_restores_the_previous_builds_bytes_exactly`
- `tests/Feature/AuditChainTest.php::test_a_rolled_back_transaction_leaves_no_audit_row`
- `tests/Feature/Artifacts/PublishPointerTest.php::test_rollback_outside_a_request_refuses_an_unpublished_version`

</details>

### V2.3.4

**Tested** · Level 2

The limited-quantity resources here are a single-use share link, a single-use reader grant and the canonical mount a project may hold exactly one of. Each is enforced by a database constraint or an atomic counter rather than by a read-then-write.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Providers/ProviderCorpusTest.php::test_a_single_use_link_counts_atomically`
- `tests/Feature/Api/ResourceApiTest.php::test_detaching_the_canonical_mount_promotes_the_next_one`
- `tests/Feature/Api/NotificationSubscriptionApiTest.php::test_posting_the_same_preference_twice_leaves_one_row`

</details>

### V2.4.1

**Tested** · Level 2

🛑 Anti-automation is a named registry rather than a middleware somebody remembered: every limiter is declared with its budget, the API limits anonymous and credentialled callers separately so a token is not starved by the internet, a reader credential flood is throttled before any Argon2 verification, and five hundred bogus TLS handshakes cost nothing.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Api/RateLimitTest.php::test_a_credentialed_caller_is_limited_per_token_and_not_as_anonymous`
- `tests/Feature/Api/RateLimitTest.php::test_an_anonymous_caller_is_refused_with_an_identifier_and_a_retry_after`
- `tests/Feature/Providers/ProviderCorpusTest.php::test_a_flood_is_throttled_before_any_argon2_verification`
- `tests/Feature/Tls/IssuancePermissionTest.php::test_five_hundred_bogus_handshakes_cost_nothing`

</details>

## V3 Web Frontend Security

### V3.2.1

**Tested** · Level 1

🛑 Context confusion is answered by SEPARATE ORIGINS rather than by a header, which is the control this requirement's own examples are standing in for. The dashboard, the documentation and the branding assets are three origins and the installation refuses to boot on colliding ones: sibling subdomains of one domain are refused, so are identical hosts, and `docup:doctor` fails when the asset host shares the dashboard domain. Documentation bytes also go out with `X-Content-Type-Options: nosniff` set exactly once by each driver.

<details><summary>Evidence (4)</summary>

- `tests/Feature/OriginSeparationTest.php::test_identical_hosts_are_refused`
- `tests/Feature/OriginSeparationTest.php::test_sibling_subdomains_of_one_domain_are_refused`
- `tests/Feature/Branding/AssetHostDoctorTest.php::test_sharing_the_dashboard_domain_is_a_failure`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_each_driver_sets_every_preserved_header_exactly_once`

</details>

### V3.2.2

**Tested** · Level 1

The dashboard is Vue with text interpolation, and the places that set HTML are named (RM-713): the two-factor enrolment's QR code, an SVG the server renders from the secret, and the reader chrome's announcement, which DocUp renders on the server to five inline elements with escaped text and the chrome filters to the same five again after parsing. On the serving side nothing reads or rewrites a file - the bytes a project built are the bytes a reader gets.

<details><summary>Evidence (4)</summary>

- `tests/Arch/ArchitectureTest.php::test_nothing_on_the_serving_path_reads_a_file`
- `tests/Arch/BrandingArchitectureTest.php::test_no_token_type_admits_raw_markup_or_script`
- `tests/Feature/Addons/InjectionSafetyTest.php::test_non_html_is_never_touched`
- `tests/Unit/Branding/ChromeAndEmailTest.php::test_escaped_markup_stays_text`

</details>

### V3.3.1

**Tested** · Level 1

Every reader cookie satisfies the host-prefix rules, which is asserted against the whole cookie table rather than one cookie - so a tenth cookie added without `Secure` and a prefix fails the test that was written for the first nine.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Readers/ReaderSessionTest.php::test_every_reader_cookie_satisfies_the_host_prefix_rules`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_every_cookie_the_factory_makes_obeys_the_table`

</details>

### V3.3.2

**Tested** · Level 2

SameSite is per-cookie and chosen for its purpose, which the cookie table states and the test reads back. 🛑 The state cookie is the interesting one: it crosses a redirect from an identity provider, so it cannot be `Strict`, and it is therefore built so it cannot smuggle an origin.

<details><summary>Evidence (3)</summary>

- `tests/Unit/Readers/HandoffSafetyTest.php::test_every_cookie_the_factory_makes_obeys_the_table`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_the_state_cookie_cannot_smuggle_an_origin`
- `tests/Feature/Readers/ReaderSessionTest.php::test_a_tossed_session_handle_is_refused_on_a_sibling_origin`

</details>

### V3.3.3

**Tested** · Level 2

The `__Host-` prefix on every reader cookie, the handoff grant included: the custom domain sets the grant itself on the way back from the dashboard, so it needs no Domain attribute. A grant is also single-use, expires inside ten minutes, and is refused on any other domain.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Readers/ReaderSessionTest.php::test_every_reader_cookie_satisfies_the_host_prefix_rules`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_the_grant_cookie_expires_within_ten_minutes`
- `tests/Feature/Readers/ReaderSessionTest.php::test_a_grant_minted_for_one_domain_is_refused_on_another`
- `tests/Feature/Readers/ReaderSessionTest.php::test_a_handoff_code_cannot_be_redeemed_twice`

</details>

### V3.3.4

**Tested** · Level 2

🛑 Session material is `HttpOnly` and is transferred only in `Set-Cookie` - never in a body, never in a URL. (Other credentials do travel in URLs, each limited: V14.2.1 names them.) The one cookie a script can read is the dashboard's `XSRF-TOKEN`, by design: a script has to copy it into a request header, and it authenticates nobody. An architecture test asserts no security token is placed in a URL at all, and no reader cookie is framework-encrypted, which keeps the one code path that mints them the only one that can.

<details><summary>Evidence (4)</summary>

- `tests/Unit/Readers/HandoffSafetyTest.php::test_every_cookie_the_factory_makes_obeys_the_table`
- `tests/Arch/CryptographyArchitectureTest.php::test_no_security_token_is_placed_in_a_url`
- `tests/Arch/ArchitectureTest.php::test_no_reader_cookie_is_framework_encrypted`
- `tests/Feature/Auth/DashboardCookieTest.php::test_only_the_csrf_cookie_is_readable_by_script`

</details>

### V3.4.1

**Compensating control** · Level 1

🛑 HSTS is NOT on by default, and that is deliberate. This row is a divergence from the requirement as written, recorded as one.

**The control instead.** HSTS defaults to **off**, and the reason is this product's shape. A custom domain is a hostname the operator's customer controls and may also be serving their own application from. Sending `Strict-Transport-Security` on DocUp's initiative commits that hostname to HTTPS-only for a year across paths DocUp has never seen and does not serve - so a documentation portal would be able to take a third party's site offline by being installed. `includeSubDomains` makes it worse, which is why it is a validation error on a shared apex or over another claimed hostname. 🛑 An operator is told when the policy is off: `docup:doctor` names every serving custom domain with no HSTS policy, states that the exposure is the FIRST visit over plaintext, and gives the remedy - a warning rather than a failure, because it is reporting the shipped default and a check that goes red on the default is one operators learn to scroll past. What remains uncovered, stated plainly: a first visit to a custom domain whose operator has not set a max-age is downgradeable. Every later request is upgraded by the 308 redirect, and the operator can set a per-domain max-age of a year or more with `includeSubDomains` where they own the whole hostname. A buyer who needs V3.4.1 as written should set a policy on every domain and read this check.

*Accepted 2026-12-09 in 15ce4d8.*

<details><summary>Evidence (5)</summary>

- `tests/Feature/Operations/HstsReportingTest.php::test_a_serving_domain_without_a_policy_is_named`
- `tests/Feature/Operations/HstsReportingTest.php::test_the_warning_states_the_exposure_and_the_remedy`
- `tests/Feature/Domains/CustomDomainTest.php::test_hsts_is_off_by_default_and_permitted_where_it_is_safe`
- `tests/Feature/Domains/CustomDomainTest.php::test_include_subdomains_is_refused_over_another_tenants_host`
- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_the_plaintext_listener_redirects_to_https`

</details>

### V3.4.2

**Tested** · Level 1

🛑 There is no `Access-Control-Allow-Origin: *` on anything that carries content. The one deliberately public, cross-origin surface is the reader JWKS, which is public by design and short-cached; a tenant may not set a CORS header that carries a serving decision, and only a document's own origin may assert analytics consent.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Readers/ReaderEndpointTest.php::test_the_jwks_is_public_and_short_cached`
- `tests/Feature/Domains/HeaderAllowlistTest.php::test_no_allowlisted_header_overrides_a_serving_decision`
- `tests/Feature/Analytics/ConsentScopeTest.php::test_only_the_documents_own_origin_may_assert_consent`

</details>

### V3.4.3

**Tested** · Level 2

A global policy is emitted on documentation responses and the `frame-ancestors` half of it is a parsed grammar rather than a string a tenant supplies: a wildcard frame ancestor is refused and the directive stops at project scope. 🛑 An operator may add a Content-Security-Policy per domain, and it is added to DocUp's as a second policy, which a browser also enforces: it can tighten the global policy and never loosen it (RM-816). One that would sandbox the page is refused when it is set, because an opaque origin signs every private reader out.

<details><summary>Evidence (6)</summary>

- `tests/Feature/Domains/HeaderAllowlistTest.php::test_content_security_policy_is_deliberately_combinable`
- `tests/Feature/Serving/DomainHeadersTest.php::test_an_operators_policy_is_added_to_docups_own`
- `tests/Feature/Serving/DomainHeadersTest.php::test_a_sandboxing_policy_is_refused_when_it_is_set`
- `tests/Unit/Branding/TokenGrammarTest.php::test_a_wildcard_frame_ancestor_is_refused`
- `tests/Unit/Branding/TokenGrammarTest.php::test_frame_ancestors_stops_at_project_scope`
- `tests/Feature/Domains/HeaderAllowlistTest.php::test_no_allowlisted_header_overrides_a_serving_decision`

</details>

### V3.4.4

**Tested** · Level 2

`X-Content-Type-Options: nosniff` is in the preserved header set, set exactly once by each edge driver, re-emitted unconditionally, and the two drivers are asserted to agree byte for byte - which matters more than the header itself, because a header present on one profile and absent on the other is the shape the edge-parity test exists to catch.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_each_driver_sets_every_preserved_header_exactly_once`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_every_re_emitted_header_is_unconditional`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_every_preserved_header_is_classified_for_nginx`

</details>

### V3.4.5

**Tested** · Level 2

A referrer policy is emitted (RM-717): every dashboard page sends `strict-origin-when-cross-origin`, so another site learns the origin and never a path naming an organisation, a project or a search, and every response that carries a token sends `no-referrer`. The complementary half is that DocUp trims what it RECEIVES: a 404's recorded referrer is trimmed before it is stored and an unusable one is discarded while the hit is still counted.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Edge/DashboardSecurityHeadersTest.php::test_a_dashboard_page_tells_another_site_its_origin_and_no_more`
- `tests/Feature/Readers/ReaderSessionTest.php::test_the_handoff_refuses_what_it_cannot_resolve`
- `tests/Feature/Analytics/BrokenLinkTest.php::test_a_404_records_the_path_and_the_trimmed_referrer`
- `tests/Feature/Analytics/BrokenLinkTest.php::test_an_unusable_referrer_is_discarded_and_the_hit_is_still_recorded`

</details>

### V3.4.6

**Tested** · Level 2

`frame-ancestors` is a CSP directive here rather than `X-Frame-Options`, which this requirement itself calls obsolete. The grammar refuses a wildcard and the directive cannot be widened past project scope, so a project cannot make itself embeddable by anyone.

<details><summary>Evidence (2)</summary>

- `tests/Unit/Branding/TokenGrammarTest.php::test_a_wildcard_frame_ancestor_is_refused`
- `tests/Unit/Branding/TokenGrammarTest.php::test_frame_ancestors_stops_at_project_scope`

</details>

### V3.5.1

**Tested** · Level 1

Laravel's CSRF token on every state-changing dashboard form, and 🛑 the two deliberate exemptions are each tested as exemptions with their own reason: a SAML ACS is a cross-origin POST from an identity provider and is authenticated by signature instead, and a one-click unsubscribe is RFC 8058's POST, authenticated by a single-use token in the URL it was mailed.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Ldap/LdapSignInTest.php::test_the_post_keeps_csrf_and_the_saml_acs_does_not`
- `tests/Feature/Saml/SamlAcsTest.php::test_the_acs_does_not_require_a_csrf_token`
- `tests/Feature/Saml/SignatureVerifierTest.php::test_a_stripped_signature_is_refused`
- `tests/Feature/Notifications/UnsubscribeTest.php::test_the_one_click_post_records_the_stop_without_a_csrf_token`

</details>

### V3.5.2

**Tested** · Level 1

🛑 Nothing relies on a CORS preflight for protection - the token, the session and the authorisation decision do that - so the failure this requirement describes cannot occur. The API needs a bearer credential which no simple cross-origin request carries, and the reader endpoints refuse a tossed session handle on a sibling origin.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Api/RateLimitTest.php::test_the_document_needs_a_credential_and_no_capability`
- `tests/Feature/Readers/ReaderSessionTest.php::test_a_tossed_session_handle_is_refused_on_a_sibling_origin`
- `tests/Feature/Analytics/ConsentScopeTest.php::test_only_the_documents_own_origin_may_assert_consent`

</details>

### V3.5.3

**Tested** · Level 1

🛑 Sensitive functionality is never a GET, and the serving path answers only GET and HEAD - TRACE and every other method are 405 with an `Allow` header naming the two. A rollback outside a request refuses an unpublished version, which is the one destructive operation that could plausibly have been reachable by navigation.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Serving/HttpMethodTest.php::test_trace_is_refused`
- `tests/Feature/Serving/HttpMethodTest.php::test_only_the_documented_methods_are_answered`
- `tests/Feature/Artifacts/PublishPointerTest.php::test_rollback_outside_a_request_refuses_an_unpublished_version`

</details>

### V3.5.4

**Tested** · Level 2

🛑 Exactly this, and it is a BOOT CONDITION rather than a deployment recommendation: the dashboard and the documentation must be different registrable domains, the installation refuses to start on a collision, and the single-origin flag that permits one is in the unsafe-mode registry, where `docup:doctor` reports it. Multi-label public suffixes are handled, because `docs.example.co.uk` and `app.example.co.uk` are siblings and a naive comparison would call them distinct.

<details><summary>Evidence (5)</summary>

- `tests/Feature/OriginSeparationTest.php::test_distinct_registrable_domains_are_accepted`
- `tests/Feature/OriginSeparationTest.php::test_sibling_subdomains_of_one_domain_are_refused`
- `tests/Feature/OriginSeparationTest.php::test_multi_label_public_suffixes_are_handled`
- `tests/Feature/OriginSeparationTest.php::test_the_unsafe_single_origin_flag_permits_the_collision`
- `tests/Feature/Operations/FirstRunTest.php::test_the_readme_states_the_two_origin_requirement_before_any_command`

</details>

### V3.5.5

**Not applicable** · Level 2

Nothing in DocUp listens on `postMessage`.

**Why it does not apply.** The dashboard has no cross-frame messaging and the serving path has no JavaScript of DocUp's at all. The cross-origin exchange that does exist - the reader handoff between the dashboard origin and a custom domain - is a server-side redirect with a single-use grant rather than a frame conversation, which is why V3.3.3's exception is a cookie question and not a messaging one.

### V3.7.1

**Tested** · Level 2

Vue 3.5 and Tailwind 4 with no plugin technology of any kind - no Flash, no applet, no ActiveX, and nothing that needs one. The client-side dependency set is pinned, inventoried in the SBOM and audited at the release gate.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Governance/GovernanceArtefactsTest.php::test_the_release_workflow_attests_and_verifies_its_own_provenance`
- `tests/Feature/Assurance/ClientSideTechnologyTest.php::test_no_page_or_script_uses_plugin_technology`
- `tests/Feature/Operations/FirstRunTest.php::test_doctor_reports_on_the_compiled_dashboard_assets`

</details>

### V3.7.2

**Tested** · Level 2

🛑 An automatic redirect to another host is allowlisted by PROOF, not by a list somebody maintains: the target host must be a verified domain of the same organisation, an absolute target to an unproven host is refused, and a target whose authority lies is refused. The reader handoff's return URL comes from the domain row rather than from the request.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Redirects/RedirectRuleTest.php::test_an_absolute_target_to_an_unproven_host_is_refused`
- `tests/Feature/Redirects/RedirectRuleTest.php::test_a_target_whose_authority_lies_is_refused`
- `tests/Feature/Readers/ReaderSessionTest.php::test_the_return_url_comes_from_the_domain_row`

</details>

## V4 API and Web Service

### V4.1.1

**Tested** · Level 1

The API document is served with its own media type, the handoff's header set is byte-identical between the two edge drivers, and every declared API response is validated against a body the kernel actually produced - so a declared content type that the application does not emit fails CI.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Api/OpenApiTest.php::test_the_document_is_served_with_its_own_media_type`
- `tests/Feature/Api/OpenApiTest.php::test_every_declared_response_is_validated_against_a_body_the_kernel_produced`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_every_preserved_header_is_classified_for_nginx`

</details>

### V4.1.2

**Tested** · Level 2

🛑 Exactly what this requirement asks for, and the reason the exemptions exist. The HTTPS redirect covers browser-facing paths on a configured hostname; the ACME challenge, the health check and the edge's own loopback calls are exempt, so a client sending unencrypted requests to those is not silently upgraded.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_the_plaintext_listener_redirects_to_https`
- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_the_redirect_is_not_configurable`
- `tests/Feature/Tls/EdgeEndpointsTest.php::test_the_internal_endpoints_are_unreachable_from_anywhere_else`

</details>

### V4.1.3

**Tested** · Level 2

🛑 There is no trusted project-resolution request header in any environment - an architecture test enforces that, because a header that selects a project is a one-line tenant bypass. A forwarded header is honoured only from a configured trusted hop, a spoofed one from an untrusted hop is ignored, and the application and the proxy agree on the allowlist byte for byte.

<details><summary>Evidence (4)</summary>

- `tests/Arch/ArchitectureTest.php::test_no_code_trusts_the_forwarded_host_header`
- `tests/Feature/Edge/TrustedProxyTest.php::test_a_spoofed_header_from_an_untrusted_hop_is_ignored`
- `tests/Feature/Edge/TrustedProxyTest.php::test_a_forwarded_host_never_selects_the_project`
- `tests/Feature/Domains/HeaderAllowlistTest.php::test_the_application_and_the_proxy_agree_byte_for_byte`

</details>

### V4.2.1

**Compensating control** · Level 2

Message framing is the edge's job and DocUp does not implement an HTTP parser.

**The control instead.** Caddy terminates every connection and is the only component that reads a request off the wire: it rejects a request carrying both `Transfer-Encoding` and `Content-Length`, and on HTTP/2 enforces DATA frame consistency. DocUp adds no second parser and no second hop that could disagree with the first - which is the condition request smuggling needs. 🛑 What IS tested here is the property smuggling is usually used to reach: the application and the proxy agree byte for byte on the header allowlist (`HeaderAllowlistTest`), no request header selects a project (`ArchitectureTest`), and the internal edge endpoints refuse any caller that is not the local hop. A desynchronised second request could therefore not reach a surface that trusts a header. Not tested, and named as such: framing itself. Asserting it would mean shipping a raw-socket test that writes malformed HTTP/1.1 at a real Caddy, which tests Caddy rather than DocUp, and the nginx profile would need its own. The self-assessment's scope names it as untested.

*Accepted 2026-12-09 in 9d269a9.*

### V4.3.1

**Not applicable** · Level 2

There is no GraphQL endpoint and no client-supplied query language.

**Why it does not apply.** The API is REST with fixed resources, and DocUp has no query API. The nearest thing to a client-shaped query is search, which has its own cost controls: an operator-like query degrades to terms rather than being executed, a hostile query never becomes a filter or an exclusion, and the index is refused while its generation lags the policy generation. Those are verified under V2.4.1 and V8.

### V4.3.2

**Not applicable** · Level 2

There is no GraphQL introspection to disable.

**Why it does not apply.** See V4.3.1. The API's own discovery document is deliberately published, needs a credential and no capability, and is asserted to describe exactly the route table - which is the opposite failure mode from introspection and is tested as such by `OpenApiTest`.

### V4.4.1

**Compensating control** · Level 1

There is one WebSocket surface, the build-log stream, and DocUp does not terminate TLS for it (RM-713).

**The control instead.** The core compose file contains no WebSocket service: it is an optional overlay, off by default, and broadcasting defaults to null. When it is turned on it listens on the loopback interface only (`127.0.0.1:8082`), and neither of DocUp's edges proxies it, so a browser can reach it only through a reverse proxy the operator puts in front, which is where TLS is terminated. The overlay says so beside the port. 🛑 What this does NOT cover: an operator who publishes that port on another interface serves build logs in the clear. The earlier claim that the socket is behind DocUp's own edge was wrong.

*Accepted 2026-12-24 in 191362f.*

<details><summary>Evidence (3)</summary>

- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_core_compose_file_contains_no_websocket_service`
- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_broadcasting_defaults_to_null`
- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_optional_overlay_exists_and_declares_the_service`

</details>

### V4.4.2

**Tested** · Level 2

The channel is private and named for the build, and its authorisation callback is registered rather than assumed, so a connection is authorised by identity against the same access decision a page request is: only somebody who may view the project may listen. No origin check is claimed (RM-713).

<details><summary>Evidence (3)</summary>

- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_channel_is_private_and_named_for_the_build`
- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_channel_authorisation_is_registered`
- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_only_somebody_who_may_view_the_project_may_listen`

</details>

### V4.4.3

**Tested** · Level 2

🛑 No dedicated token exists, which is the strongest form of compliance available here: the stream uses the standard session, and the payload that crosses it is a cursor and nothing else. A client learns that there is more to read and must fetch it through the authorised API.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_broadcast_payload_is_a_cursor_and_nothing_else`
- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_channel_authorisation_is_registered`

</details>

### V4.4.4

**Tested** · Level 2

The transition carries no new credential: authorisation for the channel is the authenticated session's, evaluated at subscribe time by the registered callback. See V4.4.3 - there is no second token to obtain.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_channel_authorisation_is_registered`
- `tests/Feature/Builds/BuildLogBroadcastTest.php::test_the_channel_is_private_and_named_for_the_build`

</details>

## V5 File Handling

### V5.1.1

**Tested** · Level 2

The accepted archive formats, the per-file and total caps, the file-count cap and the compression-ratio cap are documented with their numbers, as is what happens when a tree is refused.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/UploadLimitsPageTest.php::test_the_page_states_every_ingest_cap`
- `tests/Feature/Docs/UploadLimitsPageTest.php::test_every_documented_cap_matches_the_configured_one`

</details>

### V5.2.1

**Tested** · Level 1

An archive is refused on its declared and actual size before it is unpacked, and the caps are far below what the process can hold.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_it_refuses_a_tree_over_the_total_size_cap`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_it_refuses_a_file_over_the_per_file_cap`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_the_memory_limit_is_far_below_the_archive_cap`

</details>

### V5.2.2

**Tested** · Level 1

An entry's type is decided by reading it, not by its name: a zip and a tar of one tree are read identically, and an HTML file renamed .pdf cannot run when served.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_a_zip_and_a_tar_of_one_tree_are_read_identically`
- `tests/Feature/Serving/DownloadServingTest.php::test_an_html_file_renamed_pdf_cannot_run`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_a_hostile_archive_is_refused_with_the_committed_identifier`

</details>

### V5.2.3

**Tested** · Level 2

Uncompressed size, entry count and compression ratio are all checked while reading, so a bomb is refused before it is written anywhere.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_it_refuses_a_ratio_above_the_cap_and_accepts_one_below_it`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_a_hostile_archive_is_refused_with_the_committed_identifier`

</details>

### V5.2.4

**Tested** · Level 3

The quota is per build rather than per user, and the number of builds a project may run is itself governed. An upload from CI is one build's artifact and is held to the same caps. The files a person uploads by hand are branding assets, each refused over its byte cap before it is read.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_it_refuses_a_tree_over_the_total_size_cap`
- `tests/Feature/Builds/FairAdmissionTest.php::test_fifty_builds_from_one_organisation_do_not_delay_another`
- `tests/Feature/Artifacts/GarbageCollectorTest.php::test_the_newest_copies_are_retained_per_component_and_older_ones_are_not`
- `tests/Feature/Branding/ThemeJourneyTest.php::test_an_oversized_upload_is_refused_before_it_is_read`

</details>

### V5.2.5

**Tested** · Level 3

A symlink in an archive is refused outright. There is no allowlist, because a documentation tree has no legitimate use for one.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_a_hostile_archive_is_refused_with_the_committed_identifier`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_the_nginx_config_disables_symlink_resolution`

</details>

### V5.2.6

**Tested** · Level 3

The one image DocUp decodes, an uploaded branding asset, is refused from its header when it declares more pixels than the cap (4,000,000 by default), before any pixel buffer is allocated; a documentation image is never decoded at all.

**Note.** Re-assessed after review. This row was "not applicable" on the ground that DocUp never decodes an image. That holds for documentation trees (their bytes never pass through PHP), but RasterReencoder decodes every raster logo, favicon and social image to strip metadata, which is exactly the pixel-flood surface this requirement names. The cap is checked by getimagesizefromstring, which reads the header and allocates nothing.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Branding/AssetPipelineTest.php::test_a_decompression_bomb_is_refused_from_its_header`
- `tests/Feature/Branding/AssetPipelineTest.php::test_a_large_logo_is_downscaled_and_a_small_one_is_left_alone`

</details>

### V5.3.1

**Tested** · Level 1

The artifact root is served by the edge with no interpreter attached, and a renamed executable extension is served as bytes rather than run.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Serving/DownloadServingTest.php::test_an_html_file_renamed_pdf_cannot_run`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_the_configured_artifact_root_is_what_the_edge_serves`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_both_edge_configurations_use_the_internal_prefix`

</details>

### V5.3.2

**Tested** · Level 1

🛑 A storage key is the build identifier and nothing else - no slug, no language, no user-supplied name - so there is no attacker-controlled component in any path DocUp constructs.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_every_object_is_keyed_by_build_id_alone`
- `tests/Feature/Serving/DownloadServingTest.php::test_the_handed_off_storage_key_contains_no_slug`
- `tests/Feature/Serving/CanonicalPathTest.php::test_a_hostile_path_is_refused_with_the_status_the_corpus_commits_to`

</details>

### V5.3.3

**Tested** · Level 3

Zip slip: an entry's path is canonicalised and refused if it leaves the tree, and the corpus carries the cases.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_a_hostile_archive_is_refused_with_the_committed_identifier`
- `tests/Feature/Artifacts/ArtifactIngestorTest.php::test_it_escapes_an_attacker_supplied_entry_name_in_the_message`

</details>

### V5.4.1

**Tested** · Level 2

A download's filename is generated from the project and version, never taken from the request, and the response names it.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Serving/DownloadServingTest.php::test_each_format_downloads_with_a_project_version_filename`
- `tests/Feature/Serving/DownloadServingTest.php::test_an_unknown_format_is_refused`

</details>

### V5.4.2

**Tested** · Level 2

The Content-Disposition filename is built from slugs that are already constrained to a URL-safe alphabet, so there is nothing to escape.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Serving/DownloadServingTest.php::test_each_format_downloads_with_a_project_version_filename`
- `tests/Feature/Serving/DownloadServingTest.php::test_every_security_header_this_endpoint_sets_is_preserved_through_the_handoff`

</details>

### V5.4.3

**Compensating control** · Level 2

DocUp ships no antivirus scanner.

**The control instead.** DocUp ships no malware scanner, and that is a scope decision rather than an oversight: DocUp serves documentation built from repositories an operator connected, to readers that operator chose, and an AV engine in that path would be a second daemon with its own signature feed, its own egress and its own privilege - on a profile whose whole claim is that it runs on one host from one compose file. What is in place instead: a documentation tree is refused unless every entry is of a known type and within its caps (V5.2.2, V5.2.3); nothing in a tree is ever executed server-side (V5.3.1); the tree is served from a path with no interpreter, with `X-Content-Type-Options: nosniff` and a content-security policy, so a planted executable is bytes a reader must choose to download and run; and the build that produced it ran in a sandbox with no credentials and an egress allowlist, so a compromised dependency cannot have reached anything. 🛑 What this does NOT cover: an operator who serves documentation whose repository was compromised is serving whatever that repository contained. An operator for whom that risk is unacceptable should scan at the storage layer: built documentation is a Docker volume, or a bucket with `DOCUP_ARTIFACT_DRIVER=s3`, and a scanner on either sees every tree. That recommendation is in the operator guide's storage page, "Scan built documentation for malware".

*Accepted 2026-12-09 in 8a7a9db.*

## V6 Authentication

### V6.1.1

**Tested** · Level 1

`docs/operator/docs/authentication.md` publishes every limit - 5 password attempts a minute, 20 failed sign-ins an hour to one account, 5 two-factor codes, 10 passkey attempts - and 🛑 the clause this requirement really turns on: how malicious account lockout is prevented. The limiter is keyed on the submitted username AND the IP. Keyed on the IP alone one office locks itself out; keyed on the username alone an attacker locks out any account they can name, which turns a brute-force defence into a denial-of-service tool pointed at whoever they choose. The hourly limit on the account is keyed that way because many addresses defeat the pair, so it counts failures only and never holds an address the account has signed in from.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_figure_is_read_from_the_code`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_the_page_explains_why_the_limiter_is_keyed_on_both`
- `tests/Feature/Providers/ProviderCorpusTest.php::test_a_flood_is_throttled_before_any_argon2_verification`

</details>

### V6.1.2

**Not met** · Level 2

There is no context-word list, so there is no list to document. DocUp does not refuse a password for containing the product's name, the installation's hostname, an organisation's name or the user's own.

**What limits the effect.** 🛑 Removed on 2026-12-18 by the maintainer's decision, after the check refused ordinary passwords in use; the remaining word and pattern checks went the same day. The policy is length and the four character types, and nothing else. Multi-factor sign-in can be required per organisation, and the sign-in rate limits bound online guessing. `docs/operator/docs/authentication.md` says plainly that no such list is applied, so an operator reads the gap rather than assuming the control.

*Accepted 2026-12-18 in 39d3f5a.*

### V6.1.3

**Tested** · Level 2

🛑 DocUp is the poster child for this requirement: eleven pathways - password, password plus TOTP, passkeys, break-glass, API token, share link, share password, OIDC, SAML, LDAP, mTLS and asserted identity - and they are NOT equally strong. All are now listed in one table with what an attacker must defeat, and the page states plainly that for the federated ones DocUp knows an identity was asserted and not how hard it was to assert. The count is asserted, so a twelfth cannot arrive unlisted.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_authentication_pathway_is_listed`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_the_page_is_registered_everywhere`

</details>

### V6.2.1

**Tested** · Level 1

Ten characters, above the standard's floor of eight and below its recommended fifteen. 🛑 Fifteen was the policy until 2026-12-18, when the maintainer lowered it to ten as too long in daily use.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/PasswordPolicyTest.php::test_the_length_bounds_are_the_published_ones`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_figure_is_read_from_the_code`

</details>

### V6.2.2

**Tested** · Level 1

Fortify's password-update action, behind the dashboard's own authentication. The change applies the shared policy with the account known - and password confirmation stays reachable while the MFA gate is blocking, because a user who must change their password cannot be required to enrol first.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/PasswordPolicyTest.php::test_a_password_change_requires_the_current_password`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_password_confirmation_is_reachable_while_blocked`

</details>

### V6.2.3

**Tested** · Level 1

`UpdateUserPassword` requires `current_password:web` alongside the new one, so a stolen session cannot change the password it is riding on without the password it does not know. 🛑 Asserted on the ACTION's rules rather than on a route, because that is where the requirement lives - Fortify owns the route and could be reconfigured, while the rule is the control.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/PasswordPolicyTest.php::test_a_password_change_requires_the_current_password`
- `tests/Feature/SessionSecurityTest.php::test_a_sensitive_mutation_needs_confirmation_within_five_minutes`

</details>

### V6.2.4

**Not met** · Level 1

🛑 No common-password check. A password is not compared with any list of common or top-3000 passwords.

**What limits the effect.** Removed on 2026-12-18 by the maintainer's decision, after the check refused the maintainer's own password in use. The policy is ten characters with an upper-case letter, a lower-case letter, a number and a symbol, and nothing else. What limits online guessing of a common password is the sign-in rate limits (V6.1.1) and multi-factor sign-in, which an organisation can require. The operator page states the gap.

*Accepted 2026-12-18 in 39d3f5a.*

### V6.2.5

**Not met** · Level 1

🛑 A composition rule IS imposed: at least one upper-case letter, one lower-case letter, one number and one symbol. The requirement forbids that, and DocUp does it by the maintainer's decision of 2026-12-18.

**What limits the effect.** The four types are stated under every field that sets a password, so a person meets the rule before they type rather than after a refusal. The ten-character minimum still governs strength; the composition rule is the maintainer's chosen policy, recorded here rather than claimed as the standard's.

*Accepted 2026-12-18 in 39d3f5a.*

### V6.2.6

**Tested** · Level 1

Every credential field is `type="password"`, including the reader sign-in pages, which are the ones easiest to forget because they are rendered outside the dashboard's own layout.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/PasswordFieldsTest.php::test_every_password_field_is_of_type_password`
- `tests/Feature/Branding/CredentialBrandingRefusalTest.php::test_the_reader_credential_page_carries_installation_branding_only`

</details>

### V6.2.7

**Tested** · Level 1

Nothing blocks paste, nothing disables autocomplete on a password field, and nothing interferes with a browser's own helper or an external manager - asserted as an absence, because that is the only way this requirement can be asserted. The operator page states it too.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/PasswordFieldsTest.php::test_nothing_stops_a_password_being_pasted_or_filled`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_figure_is_read_from_the_code`

</details>

### V6.2.8

**Tested** · Level 1

🛑 Argon2id is the configured driver, and the test asserts THAT as well as the behaviour - because bcrypt truncates at 72 bytes, so an installation that switched driver would silently start modifying long passwords. Leading and trailing spaces are preserved; nothing trims, folds case or truncates before hashing.

<details><summary>Evidence (1)</summary>

- `tests/Feature/Auth/PasswordPolicyTest.php::test_nothing_modifies_the_password_it_validates`

</details>

### V6.2.9

**Tested** · Level 2

The ceiling is 256 characters, asserted to be at least the 64 this requirement requires. It exists for Argon2id's sake - an unbounded body fed to a deliberately expensive KDF is a cheap way to spend a worker - and not to constrain anybody's passphrase.

<details><summary>Evidence (1)</summary>

- `tests/Feature/Auth/PasswordPolicyTest.php::test_the_length_bounds_are_the_published_ones`

</details>

### V6.2.10

**Tested** · Level 2

🛑 Asserted as an ABSENCE, which is the only way: no column holds a password's age or expiry, no scheduled task expires one, no middleware forces a change. The test names the four columns whose presence would suggest otherwise. Forced rotation produces `Summer2026!` and then `Autumn2026!`, and the operator page says so.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/PasswordPolicyTest.php::test_no_periodic_password_rotation_is_imposed`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_the_page_states_what_is_deliberately_absent`

</details>

### V6.2.11

**Not met** · Level 2

A password containing a word specific to this installation or account is accepted. The check existed and was removed on 2026-12-18 by the maintainer's decision, because in use it refused ordinary passwords.

**What limits the effect.** 🛑 The attack this requirement names is real: someone targeting one installation tries its own names first. Nothing in the password policy reduces it now. The sign-in rate limits bound online guessing, and an operator who wants a stronger control can require multi-factor sign-in for every organisation, which makes a guessed password alone insufficient.

*Accepted 2026-12-18 in 39d3f5a.*

### V6.2.12

**Not met** · Level 2

No breached-password check. A new password is not looked up in any breach corpus, and there is no setting to turn one on.

**What limits the effect.** 🛑 Removed on 2026-12-18 by the maintainer's decision: the policy is length and the four character types only. The opt-in Pwned Passwords setting went with it. The sign-in rate limits and multi-factor sign-in are what stand against a reused breached password.

*Accepted 2026-12-18 in 39d3f5a.*

### V6.3.1

**Tested** · Level 1

The limiters are registered for login, the two-factor challenge and passkeys, exactly as the documentation describes them, and a reader credential flood is throttled BEFORE any Argon2id verification - which is the ordering that matters, because the hash is the expensive part and throttling after it is a denial of service with extra steps.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Providers/ProviderCorpusTest.php::test_a_flood_is_throttled_before_any_argon2_verification`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_figure_is_read_from_the_code`

</details>

### V6.3.2

**Tested** · Level 1

🛑 No default account exists, in either direction: the installer creates the first administrator INTERACTIVELY with a password the operator chooses, and the development seeder refuses to run in production. There is no `admin`, no `root` and no shipped credential to disable - which is why `docup:install` skips the step rather than inventing one when it cannot prompt.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Operations/InstallSeedTest.php::test_the_seeder_refuses_outside_local_and_testing`
- `tests/Feature/BedrockTest.php::test_the_development_seeder_refuses_to_run_in_production`
- `tests/Feature/Operations/FirstRunTest.php::test_the_manual_step_reads_the_password_from_the_container`

</details>

### V6.3.3

**Tested** · Level 2

MFA is enforceable per installation and per organisation and REQUIRED above `project_writer` where enforcement is on, via TOTP. 🛑 The gate is on the whole web group and exactly one class decides it, both asserted architecturally - a per-route MFA check is a per-route MFA omission waiting to happen. The installation switch dominates the organisation's, so one organisation cannot opt out of the installation's requirement.

**Note.** L3 wants a hardware factor. Passkeys ship DISABLED pending an assessment of the library, so DocUp meets L2 here and not L3 - stated rather than implied, and the operator page says which pathway is which strength.

<details><summary>Evidence (5)</summary>

- `tests/Arch/ArchitectureTest.php::test_the_mfa_gate_is_on_the_whole_web_group`
- `tests/Arch/ArchitectureTest.php::test_only_one_class_decides_whether_mfa_is_enforced`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_a_project_scoped_admin_is_blocked`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_the_installation_switch_dominates`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_organisation_enforcement_blocks_a_non_enrolled_admin`

</details>

### V6.3.4

**Tested** · Level 2

🛑 THIS REQUIREMENT FOUND A REAL DEFECT. `docup:install` enforced its own hardcoded 12-character minimum, so the most privileged account on the installation was created under a weaker policy than every later password change. An installer is a pathway. It now applies `PasswordPolicy::rules()`, the same object Fortify's reset and change actions use, and the operator page lists all eleven pathways so an undocumented one is visible.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_authentication_pathway_is_listed`
- `tests/Feature/Operations/FirstRunTest.php::test_the_manual_step_reads_the_password_from_the_container`
- `tests/Feature/Auth/PasswordPolicyTest.php::test_the_length_bounds_are_the_published_ones`

</details>

### V6.4.1

**Tested** · Level 1

An invitation is the only system-generated initial secret, and it is held to every clause: CSPRNG-drawn, 🛑 NEVER STORED (only its hash), expiring in fourteen days, acceptable exactly once, and it becomes a role assignment rather than a password - so it cannot become the long-term credential, because it was never a credential.

<details><summary>Evidence (5)</summary>

- `tests/Feature/InvitationAndTokenTest.php::test_the_invitation_code_is_never_stored`
- `tests/Feature/InvitationAndTokenTest.php::test_an_invitation_expires_in_fourteen_days`
- `tests/Feature/InvitationAndTokenTest.php::test_an_invitation_cannot_be_accepted_twice`
- `tests/Feature/InvitationAndTokenTest.php::test_an_expired_invitation_is_rejected`
- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`

</details>

### V6.4.2

**Tested** · Level 1

No password hints and no knowledge-based authentication, anywhere - asserted as an absence and stated as a deliberate one on the operator page. They are a second, weaker password that people publish on social media.

<details><summary>Evidence (1)</summary>

- `tests/Feature/Docs/AuthenticationPageTest.php::test_the_page_states_what_is_deliberately_absent`

</details>

### V6.4.3

**Tested** · Level 2

🛑 The reset flow does not bypass MFA: a person who resets their password and signs in with the new one is sent to the second-factor challenge, not past it (RM-717). While the MFA gate blocks, only logout, the enrolment page, password confirmation and the two-factor endpoints are reachable. The reset also applies the full password policy.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Auth/SecondFactorTest.php::test_a_password_reset_still_asks_for_the_second_factor`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_the_two_factor_endpoints_are_reachable_while_blocked`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_the_enrolment_page_is_reachable_while_blocked`

</details>

### V6.4.4

**Compensating control** · Level 2

There is no self-service recovery for a lost second factor, and no identity proofing to perform at any level, because DocUp proofs no identity at enrolment either.

**The control instead.** A lost factor is an administrative action: an installation owner clears the enrolment, which is audited, and the user enrols again. 🛑 The honest statement is that this is exactly as strong as the installation owner's own authentication and no stronger - which is why MFA is enforceable ON the owner, why break-glass requires MFA plus step-up plus an audited window, and why `doctor` reports the owner-holds-everything combination as a finding on a single-operator install. An installation that needs proofing at enrolment strength must put it at the identity provider; DocUp does not pretend to perform it.

*Accepted 2026-12-09 in a23d7d2.*

<details><summary>Evidence (3)</summary>

- `tests/Feature/Access/BreakGlassTest.php::test_an_installation_owner_with_mfa_and_step_up_may_open_a_window`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_an_installation_owner_is_covered_by_the_installation_switch`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_authentication_pathway_is_listed`

</details>

### V6.5.1

**Tested** · Level 2

Every one-shot secret in the product is one-shot, and each is asserted separately because they are separate mechanisms: a TOTP code (the framework's window, rate limited to five attempts a minute on the pending login), an invitation, a reader handoff code, an OIDC state and a SAML relay state.

<details><summary>Evidence (3)</summary>

- `tests/Feature/InvitationAndTokenTest.php::test_an_invitation_cannot_be_accepted_twice`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_a_state_is_consumable_exactly_once`
- `tests/Feature/Saml/SamlExchangeTest.php::test_a_relay_state_is_consumable_exactly_once`

</details>

### V6.5.2

**Tested** · Level 2

🛑 Every stored authenticator is above the 112-bit line, so the standard hash is the correct choice and not a shortcut: the architecture test asserts an entropy floor on every CSPRNG draw in the codebase, and the invitation code and token plaintext are never stored at all. Where a LOW-entropy secret is stored - a share-link password, which a human types - it is Argon2id with a per-row salt.

<details><summary>Evidence (4)</summary>

- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`
- `tests/Feature/InvitationAndTokenTest.php::test_the_token_plaintext_is_never_stored`
- `tests/Feature/InvitationAndTokenTest.php::test_the_invitation_code_is_never_stored`
- `tests/Feature/Saml/SamlExchangeTest.php::test_the_relay_state_is_stored_hashed`

</details>

### V6.5.3

**Tested** · Level 2

🛑 Enforced ARCHITECTURALLY rather than reviewed: no secret may come from a non-cryptographic source anywhere in `app/`, so `mt_rand`, `rand`, `uniqid` and `shuffle` cannot appear on a secret path at all. Security tokens are additionally forbidden from being UUIDv7, which is a sortable timestamp and not a secret.

<details><summary>Evidence (2)</summary>

- `tests/Arch/CryptographyArchitectureTest.php::test_no_secret_comes_from_a_non_cryptographic_source`
- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`

</details>

### V6.5.4

**Tested** · Level 2

Far above the 20-bit floor: the entropy test asserts a minimum on every draw, and the two codes a human sees - the reader handoff code and the invitation - are drawn well beyond it. There are no four-character lookup secrets in the product.

<details><summary>Evidence (2)</summary>

- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`
- `tests/Feature/InvitationAndTokenTest.php::test_the_invitation_code_is_never_stored`

</details>

### V6.5.5

**Tested** · Level 2

Every short-lived secret has a defined lifetime and each is asserted at its own figure: a handoff code at 30 seconds, a reader grant at 10 minutes, an OIDC exchange and a SAML relay state swept, an invitation at fourteen days. 🛑 The handoff code's 30 seconds is inside this requirement's 10-minute ceiling by a factor of twenty, which is deliberate: it crosses a domain boundary in a URL.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/OidcExchangeTest.php::test_an_expired_exchange_is_refused`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_the_sweep_leaves_a_live_exchange_alone`
- `tests/Feature/Docs/SessionsPageTest.php::test_every_reader_figure_matches_the_code`

</details>

### V6.6.1

**Not applicable** · Level 2

There is no PSTN authentication of any kind - no SMS, no voice call.

**Why it does not apply.** 🛑 Not offered at all, which is the LEVEL 3 position rather than the L2 one this requirement describes, so the requirement's conditions never arise: there is no phone number to have validated and no risk disclosure to write. SIM swapping is not a hypothetical, and a self-hosted product that added an SMS gateway would also be adding a third-party dependency to its authentication path. Stated as a deliberate absence on the operator page, because an absence is invisible otherwise.

<details><summary>Evidence (1)</summary>

- `tests/Feature/Docs/AuthenticationPageTest.php::test_the_page_states_what_is_deliberately_absent`

</details>

### V6.6.2

**Tested** · Level 2

Every out-of-band secret is bound to the request that produced it and cannot complete another: a state from one realm cannot complete the other, a token from the other realm is refused, a nonce from another exchange is refused, and a handoff code is bound to its own project.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_state_from_one_realm_cannot_complete_the_other`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_nonce_from_another_exchange_is_refused`
- `tests/Feature/Saml/SamlExchangeTest.php::test_a_relay_state_is_consumable_exactly_once`

</details>

### V6.6.3

**Tested** · Level 2

🛑 The two-factor limiter is keyed on the PENDING LOGIN - which exists only in the session between a correct password and a correct code - at five attempts a minute. Six-digit codes are brute-forceable in a way passwords are not, so five attempts a minute against a million possibilities is the entire defence, and keying it on the pending login rather than the account means an attacker cannot consume somebody else's budget.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/SecondFactorTest.php::test_a_sixth_code_for_one_pending_sign_in_is_refused`
- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_figure_is_read_from_the_code`

</details>

### V6.8.1

**Tested** · Level 2

🛑 This is the requirement DocUp's whole product shape makes acute: five identity providers serving five projects in ONE browser session is a demonstrated exit criterion, so cross-provider spoofing is not a corner case here. An identity is keyed on the BINDING plus the subject - the binding serving as the namespace this requirement names - so the same `sub` at two providers is two identities, and a token from one realm is refused by the other.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Providers/FiveProviderSessionTest.php::test_five_providers_serve_five_projects_in_one_session`
- `tests/Feature/Providers/FiveProviderSessionTest.php::test_each_project_is_guarded_by_its_own_binding`
- `tests/Feature/Providers/FiveProviderSessionTest.php::test_no_credential_reaches_another_project`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_token_from_the_other_realm_is_refused`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_two_projects_authenticate_against_two_realms_in_one_session`

</details>

### V6.8.2

**Tested** · Level 2

Both halves - PRESENCE and integrity - and the abuse corpus carries the cases that distinguish them, because an implementation that checks a signature's validity without checking that it covers the assertion is the classic SAML break: a stripped signature, a wrapped signature, a signature over another element, a signature from another key, a SHA-1 digest, and `alg: none` with a published symmetric key on the OIDC side.

<details><summary>Evidence (6)</summary>

- `tests/Feature/Saml/SamlAcsTest.php::test_a_stripped_signature_is_refused_with_its_own_event`
- `tests/Feature/Saml/SamlAcsTest.php::test_a_wrapped_signature_is_refused_with_its_own_event`
- `tests/Feature/Saml/SignatureVerifierTest.php::test_a_signature_referencing_another_element_is_refused`
- `tests/Feature/Saml/SignatureVerifierTest.php::test_a_signature_from_another_key_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_alg_none_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_forged_signature_is_refused`

</details>

### V6.8.3

**Tested** · Level 2

A replayed assertion is refused, with its own audit event so an operator can tell a replay from a malformed document, and the relay state it arrived on is consumable exactly once.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Saml/ResponseValidatorTest.php::test_a_replayed_assertion_is_refused`
- `tests/Feature/Saml/SamlAcsTest.php::test_a_replayed_assertion_is_refused_with_its_own_event`
- `tests/Feature/Saml/SamlExchangeTest.php::test_a_relay_state_is_consumable_exactly_once`

</details>

### V6.8.4

**Not applicable** · Level 2

DocUp expects no specific authentication strength, method or recentness of an identity provider, so there is nothing to verify in the assertion.

**Why it does not apply.** 🛑 A deliberate refusal rather than a gap, and the same decision as V10.3.4. Requiring `acr`, `amr` or `auth_time` would put a third party on the authorisation path in a way that can FAIL: a provider that stopped asserting the value would lock out every reader, which is the fail-open dilemma - and DocUp gives `fail_mode` exactly one value, `closed`. The requirement's own fallback clause is therefore DocUp's permanent position: it assumes the minimum strength was used, and the operator page states in those words that DocUp knows an identity was asserted and "not how hard it was to assert", directing anybody who needs a guaranteed strength to enforce it at the provider. DocUp's own controls - enforceable MFA and five-minute step-up on six sensitive areas - are what it can actually guarantee, and they are V6.3.3 and V7 rows.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/AuthenticationPageTest.php::test_every_authentication_pathway_is_listed`
- `tests/Feature/Auth/MfaEnforcementTest.php::test_a_project_scoped_admin_is_blocked`

</details>

## V7 Session Management

### V7.1.1

**Tested** · Level 2

The documented figures are the enforced figures: 15-minute idle and 12-hour absolute for the dashboard, 8-hour idle and 24-hour absolute for a reader, and the page states the one deviation plainly - DocUp does not force a reader back to the identity provider on a fixed interval, so a provider with a shorter maximum authentication age needs the reader limits set below it.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Docs/SessionsPageTest.php::test_every_dashboard_figure_matches_the_code`
- `tests/Feature/Docs/SessionsPageTest.php::test_every_reader_figure_matches_the_code`
- `tests/Feature/SessionSecurityTest.php::test_an_idle_session_is_ended`
- `tests/Feature/SessionSecurityTest.php::test_a_session_past_its_absolute_lifetime_is_ended_even_when_active`

</details>

### V7.1.2

**Tested** · Level 2

🛑 Unlimited, deliberately, with the reasoning written down and the termination paths named. A cap on parallel sessions defends against credential sharing; this product's realistic failure modes are a stolen cookie and a departed employee, which a session count does not prevent and the epoch bump does. What a cap reliably produces is an operator locked out mid-incident by a forgotten tab.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Docs/SessionsPageTest.php::test_the_page_answers_the_concurrency_question_and_says_why`
- `tests/Feature/Readers/ReaderSessionTest.php::test_bumping_the_authz_epoch_stops_service_on_the_next_request`
- `tests/Feature/Readers/ReaderSessionTest.php::test_revoking_a_session_stops_service_on_the_next_request`

</details>

### V7.1.3

**Tested** · Level 2

🛑 The federated row, and the honest one: the page states deprovisioning latency as the sum of three things - the epoch bump, the grant TTL and the refresh-session ceiling - and says in those words that the worst case is NOT zero. That is deliberate: the alternative every product reaches for is "revocation is immediate", which is false.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Docs/SessionsPageTest.php::test_the_page_states_the_deprovisioning_latency_honestly`
- `tests/Feature/Access/PolicySimulatorTest.php::test_a_deprovisioned_identity_is_refused`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_below_the_current_epoch_is_refused`
- `tests/Feature/Providers/ProvisioningSeamTest.php::test_a_deprovisioning_is_audited_with_its_latency`

</details>

### V7.2.1

**Tested** · Level 1

🛑 Every verification is server-side and the reader grant is the hard case: it is a signed statement carried to a custom domain, so it is verified at the edge against DocUp's own JWKS rather than trusted. A tampered grant is refused, one signed by a retired key is refused, and one below the current epoch is refused - so the signature alone is never sufficient.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Readers/GrantTest.php::test_a_tampered_grant_is_refused`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_signed_by_a_retired_key_is_refused`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_below_the_current_epoch_is_refused`
- `tests/Feature/Readers/ReaderSessionTest.php::test_a_revoked_session_handle_alone_is_challenged`

</details>

### V7.2.2

**Tested** · Level 1

Dynamically generated, never a static secret. 🛑 An architecture test forbids deriving a security token from UUIDv7 - which would be a time-ordered, partly guessable identifier - and every CSPRNG draw is held to a 16-byte floor.

<details><summary>Evidence (3)</summary>

- `tests/Arch/ArchitectureTest.php::test_tokens_are_not_generated_from_uuid_v7`
- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`
- `tests/Arch/CryptographyArchitectureTest.php::test_no_secret_comes_from_a_non_cryptographic_source`

</details>

### V7.2.3

**Tested** · Level 1

Reference tokens are CSPRNG-drawn, stored hashed with an indexed prefix, and above the entropy floor. A minted token can be found by its plaintext - which is the property an indexed prefix buys - and a revoked one cannot.

<details><summary>Evidence (4)</summary>

- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`
- `tests/Feature/InvitationAndTokenTest.php::test_a_minted_token_can_be_found_by_its_plaintext`
- `tests/Feature/InvitationAndTokenTest.php::test_a_revoked_token_is_not_found`
- `tests/Arch/ArchitectureTest.php::test_tokens_are_not_generated_from_uuid_v7`

</details>

### V7.2.4

**Tested** · Level 1

The session identifier is regenerated on authentication AND on privilege change, which is the half most products miss. A fresh session is served, a session with no stamp is ended outright rather than adopted, and a reader whose project turns private loses a live session.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Auth/SecondFactorTest.php::test_signing_in_replaces_the_session_identifier`
- `tests/Feature/Auth/PermissionEpochTest.php::test_a_privilege_change_regenerates_the_dashboard_session_on_the_next_request`
- `tests/Feature/Auth/PermissionEpochTest.php::test_a_session_stamped_under_an_older_epoch_is_regenerated`
- `tests/Feature/SessionSecurityTest.php::test_a_session_with_no_stamp_is_ended`
- `tests/Feature/Readers/ReaderSessionTest.php::test_a_live_session_is_refused_when_the_project_turns_private`

</details>

### V7.3.1

**Tested** · Level 2

15 minutes for the dashboard, 8 hours for a reader, both enforced in code rather than left to the session store - and the page explains why the store's lifetime is deliberately longer than the idle limit: a 15-minute store lifetime would discard the stamp the absolute limit is measured from.

<details><summary>Evidence (3)</summary>

- `tests/Feature/SessionSecurityTest.php::test_an_idle_session_is_ended`
- `tests/Feature/Docs/SessionsPageTest.php::test_every_dashboard_figure_matches_the_code`
- `tests/Feature/Docs/SessionsPageTest.php::test_every_reader_figure_matches_the_code`

</details>

### V7.3.2

**Tested** · Level 2

🛑 12 hours for the dashboard and 24 for a reader, and the test that matters is the one asserting a session past its absolute lifetime is ended EVEN WHEN ACTIVE - because an absolute limit a busy user renews is an idle limit with a longer number.

<details><summary>Evidence (3)</summary>

- `tests/Feature/SessionSecurityTest.php::test_a_session_past_its_absolute_lifetime_is_ended_even_when_active`
- `tests/Feature/SessionSecurityTest.php::test_an_expired_api_session_gets_401`
- `tests/Feature/Docs/SessionsPageTest.php::test_every_reader_figure_matches_the_code`

</details>

### V7.4.1

**Tested** · Level 1

🛑 Termination is stateful and immediate, and the grant - the one self-contained token in the system - is handled the way this requirement's own text prescribes: a per-user epoch that every grant is compared against, so raising it invalidates every grant issued before it without a revocation list to distribute.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Readers/ReaderSessionTest.php::test_revoking_a_session_stops_service_on_the_next_request`
- `tests/Feature/Readers/ReaderSessionTest.php::test_bumping_the_authz_epoch_stops_service_on_the_next_request`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_below_the_current_epoch_is_refused`
- `tests/Feature/Readers/GrantTest.php::test_an_expired_grant_is_refused`

</details>

### V7.4.2

**Tested** · Level 1

A disabled or deleted identity loses every session: revoking a reader identity ends all of them, a deprovisioned identity is refused by the simulator and by a live request alike, and IdP-sourced role assignments are reconciled - added AND REMOVED - on every login. A dashboard account's sessions are ended by `docup:users:sign-out` (RM-716).

<details><summary>Evidence (4)</summary>

- `tests/Feature/Operations/UsersSignOutTest.php::test_an_operator_ends_every_dashboard_session_of_one_person`
- `tests/Feature/Access/PolicySimulatorTest.php::test_a_deprovisioned_identity_is_refused`
- `tests/Feature/Readers/ReaderSessionTest.php::test_revoking_a_session_stops_service_on_the_next_request`
- `tests/Feature/Providers/ProvisioningSeamTest.php::test_a_deactivation_stamps_the_column_and_revokes_the_sessions`

</details>

### V7.4.3

**Not met** · Level 2

Changing an authentication factor does not offer to end other sessions. A changed or reset password ends them without asking; a changed second factor leaves them.

**What limits the effect.** `AuthenticateSession` runs on every dashboard request, so a session that was signed in with the old password is ended on its next one. What DocUp does NOT have is the explicit OPTION this requirement asks for, a prompt reading "sign out my other sessions", or any ending of them when the second factor changes. What stands in its place: the 12-hour absolute lifetime, which is short enough that an unended session is bounded without any action; the 15-minute idle limit; and the permission epoch, which is compared on every request, so a role change ends service for every session it applies to on the next request rather than at the next login. 🛑 For readers, which is the larger population and the one holding cross-domain sessions, the control DOES exist and is stronger than the requirement: revoking a reader identity ends every session everywhere at once. The gap is the dashboard's, where the population is the operator's own staff and the absolute lifetime is twelve hours. Recorded as a gap in `docs/operator/docs/sessions.md` under "What we have not built" rather than argued away, so a buyer reads it before asking.

*Accepted 2026-12-09 in 15ce4d8.*

<details><summary>Evidence (4)</summary>

- `tests/Feature/Docs/SessionsPageTest.php::test_the_page_names_what_is_not_built`
- `tests/Feature/Auth/AccountSecurityTest.php::test_a_changed_password_signs_out_the_accounts_other_sessions`
- `tests/Feature/SessionSecurityTest.php::test_a_session_past_its_absolute_lifetime_is_ended_even_when_active`
- `tests/Feature/Readers/ReaderSessionTest.php::test_revoking_a_session_stops_service_on_the_next_request`

</details>

### V7.4.4

**Tested** · Level 2

🛑 Logout is reachable from every authenticated page, and the test that proves it is the awkward case: logout is reachable even while the MFA enrolment gate is holding the user - because a gate that traps somebody with no way out is a support ticket, and a product that makes signing out hard trains people to leave sessions open.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Auth/MfaEnforcementTest.php::test_logout_is_reachable_while_blocked`
- `tests/Feature/Readers/ReaderSessionTest.php::test_logging_out_of_one_project_leaves_the_other_signed_in`

</details>

### V7.4.5

**Tested** · Level 2

An administrator can end sessions for one person or for many: end one dashboard account's sessions, with its reader sessions, through `docup:users:sign-out` (RM-716); revoke a reader identity; or revoke every reader session on a project. 🛑 Bumping the authorisation epoch ends reader grants, not sessions: a reader with a live session is given a fresh grant.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Operations/UsersSignOutTest.php::test_an_operator_ends_every_dashboard_session_of_one_person`
- `tests/Feature/Readers/ReaderSessionTest.php::test_revoking_a_session_stops_service_on_the_next_request`
- `tests/Feature/Readers/ReaderSessionRevocationTest.php::test_the_command_signs_every_reader_of_a_project_out`
- `tests/Feature/Docs/SessionsPageTest.php::test_the_page_answers_the_concurrency_question_and_says_why`

</details>

### V7.5.1

**Tested** · Level 2

🛑 A five-minute window, over the six areas the requirement names. The test enumerates the REQUIREMENT'S areas rather than the code's list, and a second test reads the real route table to check that every sensitive mutation route carries the middleware.

<details><summary>Evidence (4)</summary>

- `tests/Feature/SessionSecurityTest.php::test_the_sensitive_list_covers_every_area_the_requirement_names`
- `tests/Feature/SessionSecurityTest.php::test_every_sensitive_dashboard_mutation_requires_a_recent_login`
- `tests/Feature/SessionSecurityTest.php::test_a_sensitive_mutation_needs_confirmation_within_five_minutes`
- `tests/Feature/SessionSecurityTest.php::test_the_step_up_refusal_is_not_401`

</details>

### V7.5.2

**Not met** · Level 2

A user cannot list their own active sessions, and cannot terminate a chosen one. Not built.

**What limits the effect.** There is no session-management screen in the dashboard. What exists is every other half of the lifecycle: a 15-minute idle limit, a 12-hour absolute limit that an active user cannot renew, an identifier regenerated on authentication and privilege change, and a permission epoch compared on every request. For readers, revoking an identity ends every session it holds, which is what this requirement is ultimately asking for - but it is an administrator's action rather than the user's own. 🛑 Stated as not built, in the page and here, rather than answered with the controls above as though they were the same thing. They are not: a user who suspects a stolen cookie cannot see it in use or end that one session. Their own remedy is to change their password, which ends every other session on its next request.

*Accepted 2026-12-09 in 15ce4d8.*

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/SessionsPageTest.php::test_the_page_names_what_is_not_built`
- `tests/Feature/SessionSecurityTest.php::test_a_session_past_its_absolute_lifetime_is_ended_even_when_active`

</details>

### V7.6.1

**Tested** · Level 2

Behaves as documented, and the documentation is the honest version: the page states the three components of deprovisioning latency and that the worst case is not zero. A grant below the current epoch is refused and a deprovisioned identity is refused, so the coordination is enforced rather than described.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Docs/SessionsPageTest.php::test_the_page_states_the_deprovisioning_latency_honestly`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_below_the_current_epoch_is_refused`
- `tests/Feature/Access/PolicySimulatorTest.php::test_a_deprovisioned_identity_is_refused`

</details>

### V7.6.2

**Tested** · Level 2

🛑 A session is never created without an explicit act. A handoff code is single-use and expires in thirty seconds, a grant cannot be minted from a denial, a share link in a query string converts to a cookie only on the reader's own navigation, and a stalled key rotation refuses to mint rather than minting under an uncertain key.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Readers/ReaderSessionTest.php::test_a_handoff_code_cannot_be_redeemed_twice`
- `tests/Feature/Readers/GrantTest.php::test_a_denial_cannot_be_minted`
- `tests/Feature/Providers/ReaderProviderTest.php::test_a_share_link_in_a_query_string_converts_to_a_cookie`
- `tests/Feature/Readers/GrantTest.php::test_a_stalled_rotation_refuses_to_mint`

</details>

## V8 Authorization

### V8.1.1

**Tested** · Level 1

The policy language, the four-column lattice and the first-match-wins rule order are documented, and the documentation is checked against the implementation rather than written beside it.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/AccessPageTest.php::test_the_page_documents_every_decision_input`
- `tests/Feature/Access/PolicyCorpusTest.php::test_every_case_has_a_live_proof`

</details>

### V8.1.2

**Not applicable** · Level 2

DocUp has no field-level permissions to document.

**Why it does not apply.** Authorisation in DocUp decides whether an identity may read a documentation URL or administer a project. There is no record-with-fields surface where one consumer sees a subset of an object's properties: a reader is served a page or is not. The API's object shapes are the same for every caller who may see the object at all, which is asserted by the API contract tests rather than assumed.

### V8.1.3

**Tested** · Level 3

One contextual attribute enters an authorisation decision - the reader IP allowlist - and it is documented as such. No decision reads time of day, geolocation or device.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/AccessPageTest.php::test_the_page_documents_every_decision_input`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_reader_outside_the_ip_allowlist_is_refused_with_a_valid_session`

</details>

### V8.1.4

**Tested** · Level 3

The documentation states what the IP allowlist is evaluated against, when, and what happens when it fails - which is a refusal, never a challenge or a step-up, because an address is not something a reader can re-present.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/AccessPageTest.php::test_the_page_documents_every_decision_input`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_reader_outside_the_ip_allowlist_is_refused_with_a_valid_session`

</details>

### V8.2.1

**Tested** · Level 1

Function-level access is a role check inside the tenant context, and a role from another organisation reaches nothing.

<details><summary>Evidence (2)</summary>

- `tests/Feature/CrossTenantAccessTest.php::test_a_project_scoped_role_still_cannot_reach_another_organisation`
- `tests/Feature/RoleResolutionTest.php::test_installation_roles_resolve_inside_a_tenant_context`

</details>

### V8.2.2

**Tested** · Level 1

🛑 IDOR and BOLA: an identifier from another organisation answers 404 - not 403 - and a malformed one answers 404 rather than 500.

<details><summary>Evidence (3)</summary>

- `tests/Feature/CrossTenantAccessTest.php::test_direct_identifier_access_returns_404_across_tenants`
- `tests/Feature/CrossTenantAccessTest.php::test_a_non_member_gets_404_rather_than_403`
- `tests/Feature/CrossTenantAccessTest.php::test_a_malformed_identifier_is_404_not_500`

</details>

### V8.2.3

**Not applicable** · Level 2

There is no field-level authorisation surface, for the reason given at V8.1.2.

**Why it does not apply.** BOPLA is a vulnerability of an API that returns an object whose properties are differently privileged. DocUp's API returns an object to a caller who may see the object, or 404. The one place a property is withheld rather than the object - a build log for an anonymous reader - is a separate endpoint with its own authorisation, asserted by `BuildLogApiTest`, not a field filter.

### V8.2.4

**Tested** · Level 3

The one contextual control DocUp has is evaluated on every request, not only at session start: a reader whose session is valid and whose address has left the allowlist is refused on the next request.

<details><summary>Evidence (1)</summary>

- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_reader_outside_the_ip_allowlist_is_refused_with_a_valid_session`

</details>

### V8.3.1

**Tested** · Level 1

🛑 Every decision is made by one server-side function and nothing in the browser is trusted with any part of it. An architecture test forbids a second decision path, and no request header can select a project in any environment.

<details><summary>Evidence (3)</summary>

- `tests/Arch/ArchitectureTest.php::test_only_the_access_namespace_decides_reader_access`
- `tests/Feature/Edge/TrustedProxyTest.php::test_a_forwarded_host_never_selects_the_project`
- `tests/Feature/Serving/HandoffHeaderParityTest.php::test_the_edge_strips_the_inbound_headers`

</details>

### V8.3.2

**Tested** · Level 3

🛑 A change to what an identity may read takes effect on the next request where the application decides it. DocUp does sign one self-contained token, the Ed25519 reader grant (RM-710): it carries the combined epoch it was minted under and is refused once that epoch moves, and where the edge verifies a grant without asking the application it is believed for at most its ten-minute lifetime. API tokens and every other security token are CSPRNG values stored hashed, refused as soon as they are revoked.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_group_removed_at_the_idp_is_removed_on_next_login`
- `tests/Feature/Builds/BuildLogApiTest.php::test_a_revoked_token_is_rejected_rather_than_downgraded`
- `tests/Feature/InvitationAndTokenTest.php::test_a_revoked_token_is_not_found`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_below_the_current_epoch_is_refused`
- `tests/Arch/ArchitectureTest.php::test_tokens_are_not_generated_from_uuid_v7`

</details>

### V8.3.3

**Tested** · Level 3

A reader's own identity decides every byte served to them. The cross-domain handoff carries a one-time grant rather than a bearer credential, and no service acts on a reader's behalf with its own standing.

<details><summary>Evidence (2)</summary>

- `tests/Unit/Readers/HandoffSafetyTest.php::test_a_verifier_satisfies_only_its_own_challenge`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_private_version_200s_for_a_member_through_the_gate`

</details>

### V8.4.1

**Tested** · Level 2

Multi-tenancy is enforced by a scope applied at the query layer, and the cross-tenant suite tries the UI, the API, the index and a direct identifier.

<details><summary>Evidence (3)</summary>

- `tests/Feature/CrossTenantAccessTest.php::test_the_api_index_lists_only_the_members_own_projects`
- `tests/Feature/CrossTenantAccessTest.php::test_the_ui_returns_404_for_another_organisations_project`
- `tests/Feature/TenancyScopeTest.php::test_spanning_all_organisations_temporarily_restores_the_previous_tenant`

</details>

### V8.4.2

**Compensating control** · Level 3

Administrative access requires a second factor and, for the widest actions, a fresh step-up - but DocUp assesses no device posture and runs no risk engine.

**The control instead.** What is in place: MFA can be enforced per organisation and is required outright for the one action that crosses a tenant boundary; break-glass needs an installation owner, a second factor, a step-up inside its freshness window and a written reason, is capped at three an hour, reaches exactly one project, and is audited whether it succeeds or is refused. Network location is never a factor at all, so it cannot be the sole one. What is absent: continuous identity verification, device security posture and contextual risk analysis. 🛑 Each would need a signal DocUp does not have and should not collect - a device inventory, a geolocation feed, a behavioural baseline - and DocUp deliberately does not build them. An installation that needs them already has them: they belong to the identity provider in front of DocUp, which is why OIDC and SAML are first-class and why conditional access configured there applies to DocUp's dashboard without DocUp knowing anything about it. The residual risk is an installation using local accounts with no IdP. For that case the documentation says plainly that MFA enforcement is the whole of the control and recommends an IdP for anything stronger.

*Accepted 2026-12-09 in 8a7a9db.*

## V9 Self-contained Tokens

### V9.1.1

**Tested** · Level 1

An ID token's signature is verified against the provider's published key before any claim in it is read, and a forged signature is refused.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_forged_signature_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_correct_token_verifies`
- `tests/Feature/Saml/SamlAcsTest.php::test_a_stripped_signature_is_refused_with_its_own_event`

</details>

### V9.1.2

**Tested** · Level 1

Asymmetric algorithms only. `alg: none` is refused, a symmetric algorithm is refused, and a published symmetric key cannot be used - so key confusion has no path.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_alg_none_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_symmetric_algorithm_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_published_symmetric_key_is_not_usable`

</details>

### V9.1.3

**Tested** · Level 1

🛑 Key material comes only from the issuer's configured JWKS. The token's own headers choose nothing: an unpinned `kid` is refused, and an unknown one does not buy an unbounded refresh of the key set.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_an_unpinned_kid_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_an_unknown_kid_does_not_buy_an_unbounded_refresh`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_key_without_alg_is_usable_and_the_token_does_not_choose`

</details>

### V9.2.1

**Tested** · Level 1

Expiry is enforced, including the case where the claim is absent altogether - which is the one a naive check treats as valid forever.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_expiry_is_enforced_including_an_absent_claim`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_an_expired_exchange_is_refused`

</details>

### V9.2.2

**Tested** · Level 2

An ID token proves authentication and is never accepted as an authorisation credential: the implicit-flow response that offers one as a bearer token is refused, and without spending the state.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_an_implicit_flow_response_is_refused_without_spending_the_state`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_wrong_at_hash_is_refused_and_a_missing_one_accepted`

</details>

### V9.2.3

**Tested** · Level 2

The audience and the issuer are both checked, and a token minted for the other configured realm in the same installation is refused.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_wrong_audience_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_wrong_issuer_is_refused`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_token_from_the_other_realm_is_refused`

</details>

### V9.2.4

**Tested** · Level 2

DocUp signs reader grants for many audiences with one key (RM-710), and each grant names the domain and the surface it was minted for: a grant for one domain is refused on another, and one for the search surface is refused on the proxy surface. The consuming side, a token for another audience being accepted, is V9.2.3.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Readers/GrantTest.php::test_a_grant_is_refused_on_another_domain`
- `tests/Feature/Readers/GrantTest.php::test_a_grant_is_refused_on_another_surface`

</details>

## V10 OAuth and OIDC

### V10.1.1

**Tested** · Level 2

🛑 No token of a provider's ever reaches a browser. The exchange happens server-side, the ID token is consumed once and never stored, and what the reader's browser receives is DocUp's own session cookie - `HttpOnly` and host-prefixed. Git-provider OAuth refresh tokens are sealed with envelope encryption and never returned in any API or UI response.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Oidc/OidcExchangeTest.php::test_a_state_is_consumable_exactly_once`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_every_cookie_the_factory_makes_obeys_the_table`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_the_plaintext_is_absent_from_the_stored_row`
- `tests/Arch/CryptographyArchitectureTest.php::test_no_security_token_is_placed_in_a_url`

</details>

### V10.1.2

**Tested** · Level 2

🛑 State, PKCE verifier and nonce are each CSPRNG-drawn, per-transaction, and bound to the user agent session that started the flow. A state is consumable exactly once, a state from one realm cannot complete another, an unknown state is its own refusal, the nonce is compared against a STORED DIGEST rather than a value travelling with the response, and a weak PKCE verifier is refused.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Oidc/OidcExchangeTest.php::test_a_state_is_consumable_exactly_once`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_the_nonce_is_compared_against_a_stored_digest`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_a_weak_pkce_verifier_is_refused`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_state_from_one_realm_cannot_complete_the_other`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_a_verifier_satisfies_only_its_own_challenge`

</details>

### V10.2.1

**Tested** · Level 2

Both defences, not one: every authorisation URL carries S256 PKCE, and the state is checked and spent. An expired exchange is refused, the sweep leaves a live one alone, and 🛑 the provider's own query string cannot shadow a parameter DocUp sets - which is how a crafted authorization endpoint would otherwise replace `redirect_uri`.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Oidc/OidcExchangeTest.php::test_every_authorisation_url_carries_s256_pkce`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_an_unknown_state_is_its_own_refusal`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_an_expired_exchange_is_refused`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_the_endpoints_own_query_cannot_shadow_docups_parameters`

</details>

### V10.2.2

**Tested** · Level 2

🛑 DocUp interacts with MANY authorization servers by design - one binding per project is the product's whole premise - so mix-up is a first-class threat here rather than an edge case. The defence is that a state belongs to exactly one binding, and the answer must arrive at that binding's own callback address, or name its issuer (RFC 9207), before the code is sent anywhere. The issuer is then pinned twice: the discovery document must declare the issuer the binding is configured for, byte-identically, and the ID token's `iss` must match it again.

<details><summary>Evidence (6)</summary>

- `tests/Feature/Oidc/ProviderMetadataTest.php::test_a_document_declaring_another_issuer_is_refused`
- `tests/Feature/Oidc/ProviderMetadataTest.php::test_a_near_miss_issuer_is_refused`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_state_from_one_realm_cannot_complete_the_other`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_code_from_another_provider_is_sent_to_nobody`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_token_from_the_other_realm_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_wrong_issuer_is_refused`

</details>

### V10.3.1

**Tested** · Level 2

🛑 Since agent access over MCP was added, DocUp is a resource server for its own MCP endpoints (RM-843), and it accepts only access tokens its own authorization server issued. Each token is bound to the one endpoint it was asked for (RFC 8707's `resource`), and a token for another endpoint is invalid there; no third party's access token is accepted anywhere.

<details><summary>Evidence (3)</summary>

- `tests/Feature/OAuth/McpBearerValidationTest.php::test_a_token_for_another_endpoint_is_invalid_there`
- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_the_resource_must_be_an_enabled_endpoint`
- `tests/Feature/OAuth/OAuthRefreshRotationTest.php::test_a_refresh_is_bound_to_its_client_and_endpoint`

</details>

### V10.3.2

**Tested** · Level 2

An MCP access token names a reader identity and the single scope `docs:read`, and what it may read is decided by `EffectiveAccess` as that reader, at each request: the token grants nothing the reader could not read in a browser. Turning the organisation's MCP off, blocking the client or disabling the reader's sign-in method refuses it at the next request.

<details><summary>Evidence (4)</summary>

- `tests/Feature/OAuth/McpBearerValidationTest.php::test_a_valid_token_is_a_reader_identity_principal`
- `tests/Feature/OAuth/McpBearerValidationTest.php::test_switching_the_organisation_off_refuses_the_token`
- `tests/Feature/OAuth/McpBearerValidationTest.php::test_a_blocked_client_is_refused_on_the_next_request`
- `tests/Feature/OAuth/GrantLifetimeTest.php::test_disabling_the_readers_binding_refuses_the_next_request`

</details>

### V10.3.3

**Tested** · Level 2

🛑 This one DOES apply even though DocUp is not a resource server, because it is the identity-pinning question and getting it wrong lets one reader inherit another's access. A reader identity is keyed on the binding plus the subject - never on an email address or a username, either of which a provider can reassign - and a token with no subject is refused rather than defaulted.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_token_with_no_subject_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_wrong_issuer_is_refused`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_a_token_from_the_other_realm_is_refused`
- `tests/Feature/Providers/FiveProviderSessionTest.php::test_each_project_is_guarded_by_its_own_binding`

</details>

### V10.3.4

**Not applicable** · Level 2

DocUp requires no specific authentication strength, method or recentness of a provider.

**Why it does not apply.** DocUp refuses to put a third party on the authorisation path, and an `acr`/`amr` requirement would do exactly that: a provider that stopped asserting the value would lock out every reader, which is the fail-open versus fail-closed dilemma. DocUp's equivalent controls are its own - MFA enforceable per installation and per organisation above `project_writer`, and step-up re-authentication within five minutes for six sensitive areas - and those are V6 and V7 rows.

### V10.4.1

**Tested** · Level 1

🛑 DocUp is an OAuth authorization server for agents (RM-843 corrected the earlier "not applicable"). A redirect URI is compared with the client's registered list by exact string comparison, RFC 8252's loopback port being the one exception; the redirect DocUp sends is built from the registration, never from the request. An unregistered redirect or unknown client is shown an error on DocUp's own page and never redirected. A registered URI is `https`, or `http` on the loopback, and is rebuilt from RFC 3986's characters (RM-842).

<details><summary>Evidence (4)</summary>

- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_an_unregistered_redirect_or_unknown_client_is_shown_here_and_never_redirected`
- `tests/Feature/OAuth/ClientIdMetadataDocumentTest.php::test_only_the_port_of_a_loopback_redirect_may_differ`
- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_a_hostile_state_cannot_move_the_redirect`
- `tests/Unit/OAuth/MetadataDocumentsRedirectsTest.php::test_a_character_no_uri_may_hold_refuses_the_registration`

</details>

### V10.4.2

**Tested** · Level 1

An authorization code is single-use. 🛑 A second redemption is refused and revokes every token the first one bought.

<details><summary>Evidence (1)</summary>

- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_a_code_is_single_use_and_its_replay_revokes_the_grant`

</details>

### V10.4.3

**Tested** · Level 1

An authorization code lives 60 seconds (`AuthorizationCodes::LIFETIME_SECONDS`), inside even the Level 2 and 3 ceiling of one minute, and is bound to its PKCE verifier, redirect URI and client.

<details><summary>Evidence (1)</summary>

- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_a_code_is_bound_to_its_verifier_redirect_and_client_and_expires`

</details>

### V10.4.4

**Tested** · Level 1

The authorization server grants exactly three things, as its metadata says: the authorization code with PKCE, refresh, and the identity assertion grant an administrator turns on. 🛑 The implicit response type and the password and client-credentials grants are refused by name. As an OIDC client, DocUp also refuses an implicit-flow answer from a provider without spending the reader's pending state.

<details><summary>Evidence (5)</summary>

- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_no_grant_the_metadata_does_not_advertise_is_accepted`
- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_the_scope_is_docs_read_only`
- `tests/Feature/OAuth/OAuthMetadataTest.php::test_the_server_metadata_advertises_exactly_what_is_enforced`
- `tests/Feature/OAuth/IdJagGrantTest.php::test_it_is_off_until_an_administrator_names_a_provider`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_an_implicit_flow_response_is_refused_without_spending_the_state`

</details>

### V10.4.5

**Tested** · Level 1

🛑 Refresh tokens rotate: every refresh returns a new access token and a new refresh token, and reusing a rotated refresh token revokes the whole grant, which is RFC 9700's defence for a public client. A refresh token is bound to its client and endpoint.

<details><summary>Evidence (3)</summary>

- `tests/Feature/OAuth/OAuthRefreshRotationTest.php::test_a_refresh_rotates_both_tokens`
- `tests/Feature/OAuth/OAuthRefreshRotationTest.php::test_reusing_a_rotated_refresh_token_revokes_the_grant`
- `tests/Feature/OAuth/OAuthRefreshRotationTest.php::test_a_refresh_is_bound_to_its_client_and_endpoint`

</details>

### V10.4.6

**Tested** · Level 2

🛑 Both halves. As an authorization server for agents, DocUp requires PKCE with S256 on every authorization request and refuses `plain` and a missing challenge; the code is bound to the verifier. As a client, it requires S256 of every provider it talks to: a provider advertising only `plain` is refused at configuration time, from the probe, with a reason, and every authorisation URL DocUp builds carries S256.

<details><summary>Evidence (5)</summary>

- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_pkce_is_s256_only`
- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_a_code_is_bound_to_its_verifier_redirect_and_client_and_expires`
- `tests/Feature/Oidc/ProviderMetadataTest.php::test_a_provider_advertising_only_plain_pkce_is_refused`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_every_authorisation_url_carries_s256_pkce`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_a_weak_pkce_verifier_is_refused`

</details>

### V10.4.7

**Tested** · Level 2

There is no registration endpoint. A client that is not pre-registered by an administrator is known only by its Client ID Metadata Document, which is the unauthenticated case this requirement is about, and it is constrained: the document is fetched through the egress client and never from a private or internal address, a document that breaks a rule is no client, the consent screen names the client's host rather than its claimed name, and an organisation can require an administrator's approval before any unknown client is used, or block a client or its host outright.

<details><summary>Evidence (6)</summary>

- `tests/Feature/OAuth/ClientApprovalTest.php::test_there_is_no_registration_endpoint`
- `tests/Feature/OAuth/ClientIdMetadataDocumentTest.php::test_a_document_at_a_private_address_is_never_fetched`
- `tests/Feature/OAuth/ClientIdMetadataDocumentTest.php::test_a_document_that_breaks_a_rule_is_no_client`
- `tests/Feature/OAuth/ClientIdMetadataDocumentTest.php::test_a_name_cannot_forge_the_page_around_it`
- `tests/Feature/OAuth/ClientApprovalTest.php::test_an_unapproved_client_waits_and_the_same_authorization_proceeds_once_approved`
- `tests/Feature/OAuth/ClientApprovalTest.php::test_blocking_a_client_or_its_host_ends_its_grants_everywhere_and_refuses_it`

</details>

### V10.4.8

**Tested** · Level 2

A grant, and so every refresh token in it, has an absolute expiry set when it is issued and never extended by use: the organisation's lifetime, capped by the reader's own session lifetime and clamped to 90 days.

<details><summary>Evidence (2)</summary>

- `tests/Feature/OAuth/OAuthRefreshRotationTest.php::test_the_grant_lifetime_is_the_organisations_capped_by_the_readers_session`
- `tests/Feature/OAuth/OAuthRefreshRotationTest.php::test_the_lifetime_is_clamped_to_ninety_days`

</details>

### V10.4.9

**Tested** · Level 2

A reader sees and ends their own agents' connections on the Connected apps page, an administrator can disconnect any in the organisation, and a client can revoke through RFC 7009's endpoint. Revoking either token ends the grant at the next request, and another client cannot revoke a grant that is not its own.

<details><summary>Evidence (4)</summary>

- `tests/Feature/OAuth/ConnectedAppsPageTest.php::test_a_person_sees_and_ends_their_own_connections_only`
- `tests/Feature/OAuth/ConnectedAppsPageTest.php::test_an_administrator_decides_registers_and_disconnects_on_the_page`
- `tests/Feature/OAuth/OAuthRevocationTest.php::test_revoking_either_token_ends_the_grant_on_the_next_request`
- `tests/Feature/OAuth/OAuthRevocationTest.php::test_another_client_cannot_revoke_a_grant`

</details>

### V10.4.10

**Tested** · Level 2

🛑 Both halves. As an authorization server, a client an administrator registered as confidential must authenticate at the token endpoint (`client_secret_basic`), and revocation is refused to any client but the grant's own. As a client, DocUp's token endpoint must be an absolute HTTPS URL with no query, because that request carries the client secret: `http` there would put it on the wire in clear, and a pre-loaded query could shadow a parameter DocUp sets. The secret itself is sealed, and the egress client refuses a disallowed scheme again on the wire.

<details><summary>Evidence (6)</summary>

- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_a_confidential_client_authenticates_with_basic`
- `tests/Feature/OAuth/IdJagGrantTest.php::test_a_confidential_client_must_authenticate`
- `tests/Feature/OAuth/OAuthRevocationTest.php::test_another_client_cannot_revoke_a_grant`
- `tests/Feature/Oidc/ProviderMetadataTest.php::test_every_endpoint_must_be_an_https_url`
- `tests/Feature/Egress/HardenedEgressClientTest.php::test_it_refuses_a_disallowed_scheme_and_reports_a_credential_first`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_the_plaintext_is_absent_from_the_stored_row`

</details>

### V10.4.11

**Tested** · Level 2

The authorization server has one scope, `docs:read`, and no `offline_access`; a request for anything else is refused. As a client, DocUp asks providers for the scopes it needs and no more, and the configuration that could widen them is validated: a project-scoped role mapping is refused, so a binding cannot be configured to grant dashboard authority from a provider's claim.

<details><summary>Evidence (4)</summary>

- `tests/Feature/OAuth/OAuthAuthorizationCodeTest.php::test_the_scope_is_docs_read_only`
- `tests/Feature/Oidc/OidcCorpusTest.php::test_a_project_scoped_role_mapping_is_refused`
- `tests/Feature/Providers/ReaderProviderTest.php::test_a_bearer_token_grants_exactly_its_scope`
- `tests/Feature/Providers/ReaderProviderTest.php::test_a_share_link_grants_exactly_its_own_scope`

</details>

### V10.5.1

**Tested** · Level 2

🛑 The nonce is compared against a STORED DIGEST, not against a value carried with the response - so a replayed ID token cannot bring its own nonce along. A nonce from another exchange is refused and a replayed one has its own rejection identifier.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_nonce_from_another_exchange_is_refused`
- `tests/Feature/Oidc/OidcExchangeTest.php::test_the_nonce_is_compared_against_a_stored_digest`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_wrong_at_hash_is_refused_and_a_missing_one_accepted`

</details>

### V10.5.2

**Tested** · Level 2

A reader identity is keyed on the binding plus `sub`, never on an email address a provider can reassign, and a token with no subject is refused. See V10.3.3 - the same property, asked from the other side.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_token_with_no_subject_is_refused`
- `tests/Feature/Providers/FiveProviderSessionTest.php::test_each_project_is_guarded_by_its_own_binding`
- `tests/Feature/Providers/FiveProviderSessionTest.php::test_no_credential_reaches_another_project`

</details>

### V10.5.3

**Tested** · Level 2

🛑 Exactly this requirement, exactly this comparison. The discovery document's `issuer` must equal the binding's configured issuer byte-for-byte, compared with `hash_equals`; a near miss - a trailing slash, a suffix, a different case, an explicit port, leading whitespace - is refused.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Oidc/ProviderMetadataTest.php::test_a_document_declaring_another_issuer_is_refused`
- `tests/Feature/Oidc/ProviderMetadataTest.php::test_a_near_miss_issuer_is_refused`
- `tests/Feature/Oidc/ProviderMetadataTest.php::test_a_matching_document_is_accepted`
- `tests/Feature/Oidc/ProviderMetadataTest.php::test_a_document_missing_a_required_field_is_refused`

</details>

### V10.5.4

**Tested** · Level 2

The `aud` claim must equal the binding's client id, and the surrounding refusals are what make it a verification rather than a formality: `alg: none` is refused, a symmetric algorithm is refused, a published symmetric key is not usable, an unpinned `kid` is refused, and an unknown `kid` does not buy an unbounded JWKS refresh.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_wrong_audience_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_alg_none_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_a_symmetric_algorithm_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_an_unpinned_kid_is_refused`
- `tests/Feature/Oidc/IdTokenVerifierTest.php::test_an_unknown_kid_does_not_buy_an_unbounded_refresh`

</details>

### V10.5.5

**Not applicable** · Level 2

DocUp does not implement OIDC back-channel logout.

**Why it does not apply.** There is no back-channel logout endpoint, so there is no logout token to type-check and no forced-logout denial of service to mitigate - the surface does not exist. 🛑 The consequence is stated plainly rather than presented as a feature: signing out at the identity provider does not sign a reader out of DocUp. `docs/operator/docs/sessions.md` states the deprovisioning latency as the epoch bump plus the grant TTL plus the refresh-session ceiling, and says in those words that it is not zero. An operator who needs immediate termination revokes the reader identity.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Docs/SessionsPageTest.php::test_the_page_states_the_deprovisioning_latency_honestly`
- `tests/Feature/Readers/ReaderSessionTest.php::test_revoking_a_session_stops_service_on_the_next_request`

</details>

### V10.6.1

**Not applicable** · Level 2

DocUp is not an OpenID Provider.

**Why it does not apply.** Its authorization server for agents issues OAuth access and refresh tokens for its MCP endpoints and no ID token, so no relying party signs anybody in with it. Its own authorization endpoint accepts the code flow only (V10.4.4). As an OIDC client, DocUp never accepts an implicit answer from a provider, asserted under V10.4.4 in the sharper form: the answer is refused WITHOUT spending the pending state.

### V10.6.2

**Not applicable** · Level 2

DocUp is not an OpenID Provider and accepts no logout request from a relying party.

**Why it does not apply.** See V10.6.1. DocUp's own logout ends its own session only, and 🛑 the property that matters there is tested: logging out of one project leaves a reader signed in to the other, so one project cannot force a logout across an installation.

<details><summary>Evidence (1)</summary>

- `tests/Feature/Readers/ReaderSessionTest.php::test_logging_out_of_one_project_leaves_the_other_signed_in`

</details>

### V10.7.1

**Tested** · Level 2

🛑 Before an agent is given access, the reader is asked, on DocUp's own dashboard host, and only the word Allow is agreement. A client an administrator has not approved waits for that approval instead of being shown to the reader; a refused one ends on DocUp's error page, never at the client.

<details><summary>Evidence (4)</summary>

- `tests/Feature/OAuth/ClientApprovalTest.php::test_the_consent_screen_says_who_what_where_and_for_how_long`
- `tests/Feature/OAuth/ClientApprovalTest.php::test_only_the_word_allow_is_agreement`
- `tests/Feature/OAuth/ClientApprovalTest.php::test_an_unapproved_client_waits_and_the_same_authorization_proceeds_once_approved`
- `tests/Feature/OAuth/ClientApprovalTest.php::test_a_refused_client_ends_on_an_error_page_and_never_at_the_client`

</details>

### V10.7.2

**Tested** · Level 2

The consent screen says who is asking (the client, by the host that vouches for it rather than a name it chose), what it may do (read documentation), where (the organisation and endpoint) and for how long (the grant's lifetime).

<details><summary>Evidence (2)</summary>

- `tests/Feature/OAuth/ClientApprovalTest.php::test_the_consent_screen_says_who_what_where_and_for_how_long`
- `tests/Feature/OAuth/ClientIdMetadataDocumentTest.php::test_a_name_cannot_forge_the_page_around_it`

</details>

### V10.7.3

**Tested** · Level 2

A reader reviews the agents they have allowed, and ends any of them, on the Connected apps page; an administrator does the same for the organisation. Ending one ends its tokens at the next request.

<details><summary>Evidence (3)</summary>

- `tests/Feature/OAuth/ConnectedAppsPageTest.php::test_a_person_sees_and_ends_their_own_connections_only`
- `tests/Feature/OAuth/ConnectedAppsPageTest.php::test_an_administrator_decides_registers_and_disconnects_on_the_page`
- `tests/Feature/OAuth/OAuthRevocationTest.php::test_revoking_either_token_ends_the_grant_on_the_next_request`

</details>

## V11 Cryptography

### V11.1.1

**Tested** · Level 2

Four key classes, each with a documented lifecycle and an owner: the application key, the per-record data keys under a wrapping key, the audit key, and the daily analytics salt. 🛑 The audit key is separate from APP_KEY, but the application process holds it, because it computes each event's HMAC (RM-709). What resists rewriting old rows is not the key: the application's database account cannot update or delete them (the append-only grants and triggers), and the daily anchor is copied to an independently configured store, so a rewritten chain no longer matches it.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Docs/KeysPageTest.php::test_the_page_documents_every_key`
- `tests/Feature/Docs/KeysPageTest.php::test_the_page_lists_every_sealed_family`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_every_record_has_its_own_data_key`
- `tests/Feature/Analytics/RetentionTest.php::test_rotation_destroys_yesterdays_salt_and_keeps_todays`

</details>

### V11.1.2

**Tested** · Level 2

The inventory is the keys page, and it says for each key what it may and may not protect. The data-classification gate is the other half: every column in the schema carries a classification and CI fails on an unclassified one, so "what is protected by which key" has an answer that cannot drift.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Docs/KeysPageTest.php::test_the_page_documents_every_key`
- `tests/Feature/DataProtection/ColumnCoverageTest.php::test_no_column_is_unclassified`
- `tests/Feature/Operations/UpgradePlanTest.php::test_the_whole_migration_history_classifies`

</details>

### V11.2.1

**Tested** · Level 2

🛑 DocUp implements no cryptographic primitive. Encryption is libsodium's XChaCha20-Poly1305, called directly by the envelope cipher rather than through Laravel's Crypt, hashing is PHP's Argon2id, signatures are OpenSSL, and randomness is `random_bytes`. An architecture test refuses any hand-rolled comparison or digest on a secret path.

<details><summary>Evidence (3)</summary>

- `tests/Feature/BedrockTest.php::test_hashing_actually_uses_argon2id`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_it_seals_and_opens_every_credential_kind`
- `tests/Arch/CryptographyArchitectureTest.php::test_no_secret_is_compared_without_a_constant_time_function`

</details>

### V11.2.2

**Tested** · Level 2

Envelope encryption is the agility mechanism: the payload is sealed under a per-record data key and only the wrapping of that key changes on rotation, so a new algorithm or a new key re-wraps rather than re-encrypting every row. A previous key still opens a record while the rotation is in flight, which is what makes the upgrade non-breaking.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_rotation_rewraps_the_key_without_touching_the_payload`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_a_previous_key_still_opens_a_record`
- `tests/Feature/Operations/SealedRecordTest.php::test_the_outgoing_webhook_rollover_envelope_is_rotated`

</details>

### V11.2.3

**Tested** · Level 2

Every primitive is at or above 128-bit security: XChaCha20-Poly1305 and AES-256-GCM for data, SHA-256 for the audit chain, 256-bit CSPRNG tokens, and Argon2id at or above the OWASP floor for passwords.

<details><summary>Evidence (3)</summary>

- `tests/Feature/BedrockTest.php::test_argon2id_parameters_meet_the_owasp_floor`
- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`
- `tests/Feature/AuditChainTest.php::test_a_row_whose_contents_do_not_match_its_hash_is_named`

</details>

### V11.3.1

**Tested** · Level 1

No block mode is chosen by DocUp at all - the sealing layer is an AEAD construction and there is no code path that selects a mode, a padding scheme or an IV. An architecture test forbids one appearing.

<details><summary>Evidence (2)</summary>

- `tests/Arch/CryptographyArchitectureTest.php::test_nothing_selects_a_cipher_mode_or_padding_scheme`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_it_seals_and_opens_every_credential_kind`

</details>

### V11.3.2

**Tested** · Level 1

The configured cipher is one of exactly two approved AEAD ciphers, and anything else is refused at boot rather than at first use.

<details><summary>Evidence (2)</summary>

- `tests/Arch/CryptographyArchitectureTest.php::test_the_configured_cipher_is_an_approved_aead`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_it_seals_and_opens_every_credential_kind`

</details>

### V11.3.3

**Tested** · Level 2

🛑 Authenticated encryption throughout, and the authentication is bound to the record rather than only to the bytes: a ciphertext moved to another row does not open, and a payload presented as the wrong kind of credential is refused. That is the modification this requirement is about - a valid ciphertext in the wrong place.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_a_ciphertext_cannot_be_moved_to_another_record`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_it_refuses_a_payload_that_does_not_match_its_kind`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_it_refuses_an_unknown_field`

</details>

### V11.4.1

**Tested** · Level 1

SHA-256 and above for every cryptographic use. An architecture test refuses MD5 and SHA-1 anywhere in the application, including in a cache-key helper, which is where a weak digest usually gets in on the grounds that it is "not security".

<details><summary>Evidence (2)</summary>

- `tests/Arch/CryptographyArchitectureTest.php::test_no_disallowed_hash_function_is_used`
- `tests/Feature/AuditChainTest.php::test_a_row_whose_contents_do_not_match_its_hash_is_named`

</details>

### V11.4.2

**Tested** · Level 2

Argon2id, with parameters asserted against the OWASP floor rather than left at a framework default, and `docup:doctor` fails on a weakened configuration. 🛑 Reader credential verification is throttled before the hash runs, because a deliberately expensive function reachable without a limit is a denial-of-service primitive.

<details><summary>Evidence (3)</summary>

- `tests/Feature/BedrockTest.php::test_argon2id_parameters_meet_the_owasp_floor`
- `tests/Feature/Providers/ReaderProviderTest.php::test_argon2id_is_at_or_above_the_owasp_floor`
- `tests/Feature/Providers/ProviderCorpusTest.php::test_a_flood_is_throttled_before_any_argon2_verification`

</details>

### V11.4.3

**Tested** · Level 2

The audit chain and the anchor digest are SHA-256, which is 256 bits of output where collision resistance is the property being relied on - the chain's whole purpose is that no second history produces the same head.

<details><summary>Evidence (3)</summary>

- `tests/Feature/AuditChainTest.php::test_a_row_whose_contents_do_not_match_its_hash_is_named`
- `tests/Feature/AuditAnchorDigestTest.php::test_the_file_opens_with_a_header_and_chains_each_line`
- `tests/Feature/AuditAnchorDigestTest.php::test_verify_fails_when_a_digest_line_is_removed`

</details>

### V11.4.4

**Not applicable** · Level 2

No key is derived from a password.

**Why it does not apply.** Data keys are CSPRNG-generated per record and wrapped, never stretched from a passphrase: there is no password-derived key in the product. The application key and the audit key are supplied as key material (`openssl rand`), which the installation documentation and `docup:doctor` both state. Password hashing itself is V11.4.2.

### V11.5.1

**Tested** · Level 2

🛑 Every security token is CSPRNG, at least 256 bits, stored hashed, and **never a UUIDv7** - which is exactly the condition this requirement calls out. The architecture test exists because the schema's primary keys ARE UUIDv7, so the one mistake available here is reaching for the key generator that is already to hand.

<details><summary>Evidence (3)</summary>

- `tests/Arch/ArchitectureTest.php::test_tokens_are_not_generated_from_uuid_v7`
- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`
- `tests/Arch/CryptographyArchitectureTest.php::test_no_secret_comes_from_a_non_cryptographic_source`

</details>

### V11.6.1

**Tested** · Level 2

Key generation is `random_bytes` for symmetric material and OpenSSL for the internal CA's keys, with no parameter DocUp chooses that could produce a weak key. Signature verification is the one place a wrong algorithm would be silent, so a stripped signature and an algorithm substitution each have their own refusal and their own event.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Saml/SamlAcsTest.php::test_a_stripped_signature_is_refused_with_its_own_event`
- `tests/Feature/Tls/CertificateSourcesTest.php::test_a_mismatched_key_is_refused`
- `tests/Arch/CryptographyArchitectureTest.php::test_every_csprng_draw_meets_the_entropy_floor`

</details>

## V12 Secure Communication

### V12.1.1

**Tested** · Level 1

The edge lowers nothing: the shipped Caddyfile declares no `protocols` floor, which leaves Caddy's own TLS 1.2 minimum and TLS 1.3 preference, and a test refuses a configuration that lowers either.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_the_shipped_edge_does_not_lower_the_tls_floor`
- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_no_edge_configuration_enables_a_deprecated_protocol`

</details>

### V12.1.2

**Tested** · Level 2

No cipher list is configured, so the defaults stand: forward-secret suites only, strongest preferred. A configuration that names a suite outside that set fails the test.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_the_shipped_edge_configures_no_cipher_list`
- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_no_edge_configuration_enables_a_deprecated_protocol`

</details>

### V12.1.3

**Tested** · Level 2

🛑 An mTLS client certificate is only an identity after the edge has validated it against the configured trust anchor and handed it over from a trusted hop. An unparseable certificate is not a rejected credential - it is not a credential - and a duplicated header is refused outright.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Mtls/MtlsBoundaryTest.php::test_a_certificate_from_a_trusted_hop_satisfies_the_binding`
- `tests/Feature/Mtls/MtlsBoundaryTest.php::test_an_expired_certificate_is_a_rejected_credential`
- `tests/Feature/Mtls/MtlsBoundaryTest.php::test_a_duplicated_certificate_header_is_refused_outright`
- `tests/Feature/Mtls/MtlsBoundaryTest.php::test_the_probe_fails_without_a_certificate_header`

</details>

### V12.2.1

**Tested** · Level 1

🛑 Plaintext HTTP on a configured hostname is a 308 to HTTPS, not an alternative route to the same bytes. TLS itself cannot be switched off - an endpoint configured as `https` on a served hostname is a validation error the application refuses to boot on - and the `tls:` CI job probes the running edge rather than trusting the configuration file.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_the_plaintext_listener_redirects_to_https`
- `tests/Feature/Tls/EdgeTlsPolicyTest.php::test_the_redirect_is_not_configurable`
- `tests/Feature/Tls/TlsConfigurationTest.php::test_https_on_a_served_hostname_is_a_validation_error`
- `tests/Feature/Domains/CustomDomainTest.php::test_hsts_is_off_by_default_and_permitted_where_it_is_safe`
- `tests/Feature/Tls/EdgeHandshakeTest.php::test_an_unpermitted_hostname_never_completes_a_handshake`

</details>

### V12.2.2

**Tested** · Level 1

Certificates come from a public ACME directory by default; the development issuer that is not publicly trusted is refused outright in production.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Tls/CertificateSourcesTest.php::test_the_development_issuer_is_refused_in_production`
- `tests/Feature/Tls/EdgeHandshakeTest.php::test_a_permitted_hostname_with_no_stored_certificate_is_issued_on_demand`

</details>

### V12.3.1

**Tested** · Level 2

Every outbound request leaves through `App\Egress`, and an architecture test holds it there (RM-713). It has three clients: the hardened client, for every destination a tenant or an operator names, and two transports that each reach one configured origin and nothing else - Sentry's, for the operator's DSN, and Meilisearch's, for the configured engine - and follow no redirect. None downgrades. `docup:doctor` reports whether the database link is actually encrypted, read from the session's own cipher rather than from a configuration file.

<details><summary>Evidence (6)</summary>

- `tests/Arch/ArchitectureTest.php::test_only_the_egress_namespace_makes_outbound_requests`
- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_default_options_are_the_safe_ones`
- `tests/Feature/Egress/MeilisearchTransportTest.php::test_a_request_the_transport_will_not_make_is_refused_before_it_leaves`
- `tests/Feature/Egress/MeilisearchTransportTest.php::test_a_redirect_is_never_followed`
- `tests/Feature/Operations/DatabaseTransportTest.php::test_an_unencrypted_link_is_reported`
- `tests/Feature/Operations/DatabaseTransportTest.php::test_the_check_reads_the_session_cipher_rather_than_the_configuration`

</details>

### V12.3.2

**Tested** · Level 2

The one egress client validates peer certificates and the option that would disable it is unreachable: the configuration reads nothing from the environment, and an architecture test forbids any code path relaxing the address policy.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_resolved_options_enforce_the_address_policy`
- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_egress_configuration_reads_nothing_from_the_environment`
- `tests/Arch/ArchitectureTest.php::test_nothing_in_the_application_disables_the_egress_address_policy`

</details>

### V12.3.3

**Compensating control** · Level 2

The internal hops - application to database, to Valkey, to the search engine, and the edge's byte handoff - are unencrypted on the default single-host profile.

**The control instead.** DocUp's supported deployment is one host running one compose file: every internal hop is a Docker bridge between containers on that host, and no internal hop crosses a physical network. The byte handoff is a unix domain socket or a loopback redirect, not a network call at all. What is in place: `docup:doctor` reports the database link's actual transport, read from the session cipher, so an operator who has moved the database to another host is told the link is unencrypted rather than left to assume; `MYSQL_ATTR_SSL_CA` is honoured and documented; and the internal edge endpoints refuse any caller that is not local, so a compromised neighbour on the bridge cannot reach them even unencrypted (`EdgeEndpointsTest`). 🛑 What this does NOT cover: an installation that splits the stack across hosts without turning on TLS per hop. That configuration is untested, and the operator guide's "More than one host" table says in plain words that these links must then be encrypted, how for the database, and that Valkey and the search engine need a tunnel the operator provides - which is why the doctor check exists rather than a configuration flag that could be left at its default. Both compose files pass `MYSQL_ATTR_SSL_CA` to the application (RM-714).

*Accepted 2026-12-09 in 8a7a9db.*

### V12.3.4

**Tested** · Level 2

Where an internal CA is used - the internal ACME directory for air-gapped names - the consuming side trusts that directory specifically, and the development issuer cannot be trusted in production at all.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Tls/AcmeIssuanceTest.php::test_an_internal_directory_issues_for_an_air_gapped_name`
- `tests/Feature/Tls/CertificateSourcesTest.php::test_the_development_issuer_is_refused_in_production`

</details>

## V13 Configuration

### V13.1.1

**Tested** · Level 2

🛑 The inventory is a configuration file that ships EMPTY, which is a stronger form of documented than a page: `deploy/internal-destinations.conf` declares the private-address exceptions, the named hosts on the operator's own network that DocUp may reach, and an installation's are exactly the ones its operator wrote down. It is not a list of every destination: a public host is reachable by git fetches, webhooks and the other outbound calls, bounded by the address policy that refuses private, loopback and metadata addresses, not by a list. The case this requirement singles out - a user-supplied location the application then connects to, which is what a git clone URL and a webhook endpoint both are - goes through the one hardened client and its address policy, not through the allowlist.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_shipped_destination_file_declares_nothing`
- `tests/Feature/Egress/EgressConfigurationTest.php::test_a_declared_destination_matches_exactly`
- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_resolved_options_enforce_the_address_policy`
- `tests/Unit/Egress/IpAddressClassifierTest.php::test_every_denied_class_has_a_distinct_rejection`

</details>

### V13.2.1

**Compensating control** · Level 2

The database and the search engine are reached with per-component credentials from the environment, not with short-term tokens or client certificates. 🛑 Valkey has no credential by default (RM-715): it is reached only on the internal `data` network, which has no route off the host, and starts with a password only when REDIS_PASSWORD is set.

**The control instead.** 🛑 What this requirement is protecting against is a shared privileged account, and that part is met rather than compensated: there are four distinct database principals, not one. The application principal cannot UPDATE, DELETE, ALTER or DROP the audit tables, and holds no privilege that changes any table's definition; the maintenance principal that can purge a partition runs in the scheduler, the only service compose gives its password to; the runner has no database reachability whatsoever, enforced by nftables and self-tested at boot; and the search engine holds a key scoped to its own indexes. No container mounts the project directory, so none can read another's credential out of `.env`. ASVS 13.2.2's least-privilege property is therefore tested, not accepted. What is compensated is the credential *form*. A short-term token or a client certificate per component needs an issuer, a rotation path and a renewal failure mode - which on a single-host deployment means a vault daemon this product does not ship or bundle. The credentials are long-lived secrets in the environment, scoped per component. Mitigations in place: no credential is in source or in a build artifact (asserted by the secret-scanning gate and the first-run corpus); the first-run flow generates them rather than shipping defaults, and `docup:doctor` fails on a default or absent one; nothing crosses a physical network on the supported profile; and envelope encryption means a credential stored by DocUp for a third-party system is never a plaintext row even to the database principal. The residual risk is an attacker with the application container's environment, who holds those credentials until the operator rotates them. The keys documentation states the rotation procedure for each.

*Accepted 2026-12-09 in cf2a77b.*

### V13.2.2

**Tested** · Level 2

🛑 Four database principals, not one. The application cannot alter the audit log: UPDATE, DELETE, ALTER and DROP on both audit tables fail with MySQL's permission error, and it holds no privilege that changes a table's definition. The maintenance principal that can purge the log runs in the scheduler, the only service given its password; the runner can reach no database at all, and refuses to start if it can.

<details><summary>Evidence (6)</summary>

- `tests/Feature/AuditAppendOnlyTest.php::test_the_application_cannot_update_an_audit_event`
- `tests/Feature/AuditAppendOnlyTest.php::test_the_application_cannot_delete_an_audit_event`
- `tests/Feature/AuditPrincipalTest.php::test_the_application_principal_cannot_change_the_audit_log`
- `tests/Feature/Operations/MaintenanceCredentialTest.php::test_only_the_scheduler_receives_the_maintenance_password`
- `tests/Feature/Builds/SandboxIsolationTest.php::test_the_runner_refuses_to_start_when_the_sandbox_can_reach_the_database`
- `tests/Feature/Builds/CredentialIsolationTest.php::test_the_build_sandbox_cannot_see_the_fetch_credential`

</details>

### V13.2.3

**Tested** · Level 2

🛑 No default credential is left in place unnoticed. The installation generates its own secrets and `docup:doctor` fails on a missing or placeholder application key, a weak Argon2 configuration and an installation with no owner. One account does ship a published default (RM-715): the maintenance principal, `docup_maintenance`, whose password is `docup-maintenance` unless DB_MAINTENANCE_PASSWORD is set; the doctor fails in production when that login, or the application's shipped one, is accepted.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Operations/DatabaseCredentialsTest.php::test_the_doctor_fails_when_a_privileged_login_accepts_its_shipped_password`
- `tests/Feature/Operations/FirstRunCorpusTest.php::test_firstrun_004_doctor_reports_a_key_the_containers_predate`
- `tests/Feature/Operations/FirstRunTest.php::test_the_manual_step_reads_the_password_from_the_container`
- `tests/Feature/BedrockTest.php::test_argon2id_parameters_meet_the_owasp_floor`

</details>

### V13.2.4

**Tested** · Level 2

One hardened client, one allowlist, and 🛑 the allowlist is enforced at two layers that do not share a bug: the application's address policy refuses reserved, loopback and link-local ranges after resolution, and the sandbox network refuses the same destinations at nftables - which is what catches a redirect to the metadata service that the application layer resolved as public.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_resolved_options_enforce_the_address_policy`
- `tests/Unit/Egress/AddressGuardTest.php::test_a_bracketed_ipv6_literal_is_unwrapped_before_classification`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_a_build_reaching_the_cloud_metadata_endpoint_is_refused`
- `tests/Arch/ArchitectureTest.php::test_nothing_in_the_application_disables_the_egress_address_policy`

</details>

### V13.2.5

**Tested** · Level 2

The edge's own outbound calls are a fixed list in the shipped configuration - the permission endpoint, the certificate endpoint, and the ACME directory - and the build network's allowlist is a file the build itself cannot alter.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Tls/TlsConfigurationTest.php::test_the_caddyfile_asks_the_endpoint_config_names`
- `tests/Feature/Builds/SandboxIsolationTest.php::test_a_build_cannot_alter_the_backstop`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_a_non_allowlisted_package_host_is_refused_during_environment`

</details>

### V13.3.1

**Compensating control** · Level 2

Backend secrets live in the environment and in envelope-encrypted database rows, not in a key vault.

**The control instead.** DocUp does not bundle a secrets manager, and its supported deployment is one host: a vault on the same host, unlocked by a key on the same host, is a ceremony rather than a control, and a remote vault is an availability dependency this deployment profile does not have. What is in place for each half of the requirement: - **Not in source, not in a build artifact.** Asserted, not asserted-ish: gitleaks scans the commits of every pull request, and the whole history weekly, so a commit pushed without a pull request waits for the weekly run; the first-run corpus refuses a release whose provenance envelope does not match, and no fixture or seed in this repository carries a real credential. - **Created, stored, access-controlled and destroyed.** Credentials DocUp holds for third-party systems are sealed per record under their own data key, so the database alone does not open them; rotation re-wraps the key without touching the payload; and destruction is the hard purge, which is the one retention class an operator cannot switch off. - **Least privilege** is V13.3.2, tested separately. 🛑 The residual risk is explicit and documented: an attacker who reads the application container's environment holds the wrapping key, and from there every sealed row. That is the boundary a vault or an HSM would move, which is why V13.3.3 below is recorded as not met rather than quietly satisfied by this control.

*Accepted 2026-12-09 in cf2a77b.*

### V13.3.2

**Tested** · Level 2

🛑 No project-scoped input reaches a build container and no credential is readable from one - the single most load-bearing least-privilege property in the product, because a build runs untrusted code by design. A credential's plaintext is absent from its own stored row, and reading a certificate's private key writes an audit event.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Builds/CredentialIsolationTest.php::test_the_build_sandbox_cannot_see_the_fetch_credential`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_the_plaintext_is_absent_from_the_stored_row`
- `tests/Feature/Tls/CertificateSourcesTest.php::test_the_key_is_absent_from_every_array_form_of_the_row`
- `tests/Feature/Tls/CertificateSourcesTest.php::test_reading_a_key_writes_an_audit_event`

</details>

### V13.3.3

**Compensating control** · Level 3

Cryptographic operations run in the application process, not in an isolated security module. There is no HSM and no vault.

**The control instead.** 🛑 This one is recorded as **not met**, with its consequence stated, rather than argued away - which is the only honest disposition available and the reason this matrix distinguishes a compensating control from a pass. An attacker with code execution in the application container can read the wrapping key and therefore open every sealed row. No control listed here changes that. What is in place limits the blast radius rather than removing it: data keys are per record, so one leaked key opens one record and the wrapping key is the single thing worth protecting; 🛑 the audit key is also in the application process (RM-709), so code execution there can forge NEW audit events, but not rewrite old ones: the application's database account cannot update or delete audit rows, and the daily audit anchor is written to an independently configured store, so tampering with what was already anchored is detectable even by somebody who owns the database; and the build sandbox - the one place untrusted code runs - has no credential and no database reachability at all. For an installation that needs this requirement met: terminate the wrapping key in an external KMS. The envelope-encryption seam is where that plugs in, and `app/Credentials` has one call site for sealing and one for opening, which is what makes that a change rather than a rewrite. DocUp does not ship it, and this row says so.

*Accepted 2026-12-09 in cf2a77b.*

### V13.4.1

**Tested** · Level 1

Each edge serves files from two roots and no other: the application's `public/` and the artifact store, which the application never exposes (RM-717). A path traversal out of either is refused with the status the corpus commits to.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Edge/DocumentRootTest.php::test_each_edge_serves_from_the_two_roots_and_no_other`
- `tests/Feature/Serving/CanonicalPathTest.php::test_a_hostile_path_is_refused_with_the_status_the_corpus_commits_to`
- `tests/Feature/Serving/DocumentServingTest.php::test_a_sidecar_cannot_be_requested_directly`
- `tests/Feature/Serving/ExposureTest.php::test_nothing_above_the_document_root_is_reachable`

</details>

### V13.4.2

**Tested** · Level 2

🛑 Debug mode in production is a boot refusal, not a warning, and the unsafe-mode registry is the general case: every flag that weakens a control is named, and `docup:doctor` fails when one is set.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Operations/FirstRunCorpusTest.php::test_firstrun_005_the_shipped_environment_is_not_a_debug_installation`
- `tests/Feature/Unsafe/UnsafeModesTest.php::test_a_clean_installation_reports_one_pass`
- `tests/Arch/ArchitectureTest.php::test_every_unsafe_flag_is_in_the_registry`
- `tests/Feature/ComposeFilesTest.php::test_the_production_compose_file_contains_no_development_images`

</details>

### V13.4.3

**Tested** · Level 2

A directory in an artifact resolves to its index document or to a 404, never to a listing - which matters more here than in most products, because the edge serves those bytes and a listing would enumerate a private tree.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Serving/ExposureTest.php::test_no_edge_configuration_enables_directory_browsing`
- `tests/Feature/Serving/CanonicalPathTest.php::test_a_hostile_path_is_refused_with_the_status_the_corpus_commits_to`

</details>

### V13.4.4

**Tested** · Level 2

Only the methods a documentation host needs are answered. TRACE, TRACK and the rest are refused by the application before routing; the edge passes them through to that refusal (RM-717).

<details><summary>Evidence (2)</summary>

- `tests/Feature/Serving/HttpMethodTest.php::test_trace_is_refused`
- `tests/Feature/Serving/HttpMethodTest.php::test_only_the_documented_methods_are_answered`

</details>

### V13.4.5

**Tested** · Level 2

🛑 The TLS permission and certificate calls answer only the local hop, and a forwarded header does not make a caller local. The metrics endpoint is different, and said so (RM-713): it answers wherever the dashboard does, never on a documentation host, does not exist until a token is configured, and honours only that bearer token; `docup:doctor` reports when it has none.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Tls/EdgeEndpointsTest.php::test_the_internal_endpoints_are_unreachable_from_anywhere_else`
- `tests/Feature/Tls/EdgeEndpointsTest.php::test_a_forwarded_header_does_not_make_a_caller_local`
- `tests/Feature/Metrics/MetricsEndpointTest.php::test_it_is_absent_until_a_token_is_configured`
- `tests/Feature/Metrics/MetricsEndpointTest.php::test_only_the_configured_bearer_token_is_honoured`
- `tests/Feature/Metrics/MetricsEndpointTest.php::test_a_documentation_host_never_serves_the_exposition`

</details>

## V14 Data Protection

### V14.1.1

**Tested** · Level 2

🛑 Every column in the schema carries a data classification and CI fails on an unclassified one - including a column added by a migration, which is checked across the whole migration history rather than only against the current schema. That is the mechanism; the classification itself is the data-protection register.

<details><summary>Evidence (3)</summary>

- `tests/Feature/DataProtection/ColumnCoverageTest.php::test_no_column_is_unclassified`
- `tests/Feature/Operations/UpgradePlanTest.php::test_the_whole_migration_history_classifies`
- `tests/Feature/DataProtection/ColumnCoverageTest.php::test_every_personal_column_is_covered`

</details>

### V14.1.2

**Tested** · Level 2

Each protection level carries its requirements: whether it is encrypted at rest, whether it may be logged, how long it is kept, and whether erasure reaches it. The retention registry is the enforceable half - twenty-six classes, one reader, bounds per class - and `docup:retention:report` prints what is in force.

<details><summary>Evidence (4)</summary>

- `tests/Feature/DataProtection/ColumnCoverageTest.php::test_every_personal_column_is_covered`
- `tests/Arch/RetentionArchitectureTest.php::test_only_the_retention_block_reads_a_retention_variable`
- `tests/Arch/RetentionArchitectureTest.php::test_nothing_outside_the_registry_clamps_a_retention_figure`
- `tests/Feature/Retention/RetentionRegistryTest.php::test_every_retention_class_has_an_entry`

</details>

### V14.2.1

**Compensating control** · Level 1

Session material and API tokens never travel in a URL; the reader grant is a cookie. 🛑 Four credentials do, by design (RM-711): a share link's secret (`?docup_share=`), the handoff code on the sign-in callback, an invitation code and a password-reset token in the path. A shared password no longer does (RM-818): it is typed once on the sign-in page.

**The control instead.** Each is limited so that a copy in a log, a history or a Referer is worth little. A share link has a required expiry, can be revoked, and is exchanged on first use for a session cookie with a redirect that strips it from the address. The handoff code is single-use, expires in 30 seconds and is bound to a verifier the browser holds (PKCE). An invitation code is stored hashed, expires and is consumed on acceptance; a reset token expires in 60 minutes and is single-use. A shared password is never read from a request to the documentation (RM-818): a reader types it once on the dashboard's sign-in page and leaves with a session, and a script uses a reader token. The edge's access log records no query string, and its error log keeps only critical lines. An architecture test holds the list: any other credential parameter placed in a URL fails it. The residual risk is a share link captured from a URL before its expiry; the share link's revocation is the remedy.

*Accepted 2026-12-24 in 32d486e.*

### V14.2.2

**Tested** · Level 2

🛑 Private content never carries a public cache directive. This is an architecture invariant rather than a code review item: the policy linter refuses a publicly-cacheable rule that depends on an identity, a private project is `private` on both axes, and a credentialled rule cannot be made publicly cacheable at write time.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Serving/DocumentServingTest.php::test_a_non_public_project_is_private_on_both_axes`
- `tests/Feature/Access/PolicyLinterTest.php::test_a_public_cache_directive_is_refused_on_an_identity_rule`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_credentialled_rule_cannot_be_publicly_cacheable`

</details>

### V14.2.3

**Tested** · Level 2

🛑 Nothing leaves by default, and the two switches that change it are separate and audited. Analytics never holds a visitor identifier that outlives a day - the salt is destroyed and cannot be minted again for that day - so there is nothing to send to a tracker even if one were configured.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Analytics/RetentionTest.php::test_a_destroyed_salt_cannot_be_minted_again_for_its_day`
- `tests/Feature/Analytics/DashboardTest.php::test_turning_measurement_on_is_written_and_audited`
- `tests/Feature/Telemetry/TelemetryTest.php::test_telemetry_is_off_by_default_and_sends_nothing`

</details>

### V14.2.4

**Tested** · Level 2

The controls the classification register names are the controls in force: a registered secret is redacted in every encoding in every channel, the purge reaches every classified table, and every purged row leaves an audit event so that erasure is itself evidenced.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Retention/HardPurgeTest.php::test_every_purged_row_leaves_an_audit_event`
- `tests/Feature/Analytics/RetentionTest.php::test_every_analytics_table_is_purged`
- `tests/Feature/Builds/BuildLogTest.php::test_a_registered_secret_is_redacted_in_every_encoding`
- `tests/Feature/DataProtection/ColumnCoverageTest.php::test_no_column_is_unclassified`

</details>

### V14.3.1

**Tested** · Level 1

Signing out clears the session cookie with the same attributes it was set with - which is the half that is usually wrong, because a cookie forgotten with a different path or domain is not forgotten at all.

<details><summary>Evidence (2)</summary>

- `tests/Unit/Readers/HandoffSafetyTest.php::test_forgetting_a_cookie_uses_the_same_attributes`
- `tests/Feature/Readers/ReaderSessionTest.php::test_logging_out_of_one_project_leaves_the_other_signed_in`

</details>

### V14.3.2

**Tested** · Level 2

`no-store` on every private response, on every reader endpoint and on every signed-in dashboard page (RM-694), and the absence of it on a public document is asserted too - a blanket `no-store` would be correct for privacy and would also make a documentation host unusable, so both directions are tested.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Dashboard/SignInAndOutTest.php::test_signed_in_pages_are_not_kept_and_signing_out_clears_their_history`
- `tests/Feature/Readers/ReaderEndpointTest.php::test_the_jwks_is_public_and_short_cached`
- `tests/Feature/Serving/DocumentServingTest.php::test_a_non_public_project_is_private_on_both_axes`
- `tests/Feature/Serving/DocumentServingTest.php::test_a_public_document_is_publicly_cacheable_with_tags`

</details>

### V14.3.3

**Tested** · Level 2

The only things in browser storage are the session cookie and the dashboard's page history, which is encrypted with a key held in sessionStorage that signing out clears; a secret shown once travels as flash data, which is kept out of that history (RM-694). The cookie table is asserted row by row: every cookie the factory makes obeys it, the grant cookie expires within ten minutes, and the state cookie cannot smuggle an origin.

<details><summary>Evidence (5)</summary>

- `tests/Feature/Dashboard/SignInAndOutTest.php::test_signed_in_pages_are_not_kept_and_signing_out_clears_their_history`
- `tests/Feature/Organisations/ApiTokensPageTest.php::test_a_new_token_shows_its_secret_once_and_stores_only_its_hash`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_every_cookie_the_factory_makes_obeys_the_table`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_the_grant_cookie_expires_within_ten_minutes`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_the_state_cookie_cannot_smuggle_an_origin`

</details>

## V15 Secure Coding and Architecture

### V15.1.1

**Tested** · Level 1

The remediation windows are published figures in the governance documents, with the support window and the release cadence, and the security release process is set out rather than implied.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Governance/GovernanceArtefactsTest.php::test_governance_states_the_support_window_and_the_cadence_in_figures`
- `tests/Feature/Governance/GovernanceArtefactsTest.php::test_governance_sets_out_the_security_release_process`
- `tests/Feature/Governance/GovernanceArtefactsTest.php::test_the_governance_set_is_complete`

</details>

### V15.1.2

**Tested** · Level 2

🛑 A CycloneDX SBOM per release, and an **attestation** rather than a claim: the release workflow attests its own provenance and then verifies what it attested, and the first-run corpus checks the gate against what the envelope says. Two artefacts per SBOM, because "this document is the SBOM" and "this SBOM describes these bytes" are different questions.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Governance/GovernanceArtefactsTest.php::test_the_release_workflow_attests_and_verifies_its_own_provenance`
- `tests/Feature/Operations/FirstRunCorpusTest.php::test_provenance_001_the_release_gate_checks_what_the_envelope_claims`

</details>

### V15.1.3

**Tested** · Level 2

The expensive functionality is documented and bounded where it is documented: a build is asynchronous with a queue position a caller can read, a stage has a timeout, a workspace has a size ceiling, and search and analytics both degrade rather than block. 🛑 One organisation's fifty builds do not delay another's, which is the per-user half.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Builds/FairAdmissionTest.php::test_fifty_builds_from_one_organisation_do_not_delay_another`
- `tests/Feature/Builds/BuildLogApiTest.php::test_the_build_endpoint_carries_the_queue_position`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_a_long_sleep_hits_the_stage_timeout`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_a_large_writer_exhausts_the_workspace`

</details>

### V15.1.4

**Tested** · Level 3

🛑 The risky components are named, and the naming is load-bearing rather than advisory: the build toolchains - MkDocs, Sphinx, mdBook, Node - run arbitrary project code by design, so they are the components this requirement is about, and the build-image allowlist is where they are enumerated. An image outside it is refused, and an unpinned one is reported.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Builds/RunSpecificationTest.php::test_an_image_outside_the_allowlist_is_refused`
- `tests/Feature/Unsafe/BuildImagePinningTest.php::test_an_unpinned_image_is_reported`
- `tests/Arch/ArchitectureTest.php::test_every_preset_names_an_allowlisted_image_key`

</details>

### V15.1.5

**Tested** · Level 3

🛑 The dangerous functionality is a documented list, and every item on it is a refusal rather than a caution: executing a project's build commands, reading a project's YAML, following a project's git URL, serving a project's bytes. Each has its own corpus family and each is refused with a committed identifier.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Assurance/CorpusCoverageTest.php::test_every_corpus_case_is_claimed_by_a_test`
- `tests/Feature/Assurance/CorpusCoverageTest.php::test_every_expected_identifier_is_one_the_application_emits`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_every_exit_criterion_has_a_distinct_identifier_and_its_own_message`

</details>

### V15.2.1

**Tested** · Level 1

The release tag runs the gate, and the gate includes the restore drill and the dependency audit - so a release cannot be cut on components outside the published window without the gate failing first.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Governance/GovernanceArtefactsTest.php::test_a_release_tag_runs_the_restore_drill`
- `tests/Feature/Governance/GovernanceArtefactsTest.php::test_the_release_workflow_attests_and_verifies_its_own_provenance`

</details>

### V15.2.2

**Tested** · Level 2

The defences are the ones V15.1.3 documents, asserted: a stage timeout, a PID ceiling a fork bomb exhausts rather than the host, a workspace ceiling, a response cap the egress client aborts rather than buffers, and a cancellation that reaches a running container within five seconds.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Builds/SandboxRefusalsTest.php::test_a_fork_bomb_exhausts_the_pid_ceiling`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_a_long_sleep_hits_the_stage_timeout`
- `tests/Feature/Egress/HardenedEgressClientTest.php::test_it_aborts_a_response_that_exceeds_the_cap_rather_than_buffering_it`
- `tests/Feature/Builds/BuildLogStreamingTest.php::test_a_running_container_is_cancelled_within_five_seconds`

</details>

### V15.2.3

**Tested** · Level 2

🛑 MailPit and phpMyAdmin are ABSENT from the production compose file as images, not merely disabled - a disabled service is a service somebody enables. The production stack is exactly six services, each mapped to a component the specification names. The build runner is not among them: it comes from a file of its own, with building, and the Docker client exists in its image alone. The development overlay provides the rest on loopback only.

<details><summary>Evidence (4)</summary>

- `tests/Feature/ComposeFilesTest.php::test_the_production_compose_file_contains_no_development_images`
- `tests/Feature/ComposeFilesTest.php::test_the_production_stack_is_the_components_the_spec_names`
- `tests/Feature/ComposeFilesTest.php::test_the_development_overlay_provides_them_on_loopback_only`
- `tests/Feature/Builds/RunnerIsolationTest.php::test_the_docker_client_is_only_in_the_runner_image`

</details>

### V15.2.4

**Tested** · Level 3

Every build image is drawn from the allowlist and run with `--pull never`, so an image missing from the host fails the stage rather than being fetched from a registry. A digest pin is the operator's to set: `doctor` reports an unpinned image, and 🛑 the acknowledgement flag for an unpinned one does not turn the finding into a pass - it stays a finding, which is the difference between an operator accepting a risk and an operator hiding it.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Unsafe/BuildImagePinningTest.php::test_a_fully_pinned_set_passes`
- `tests/Feature/Unsafe/BuildImagePinningTest.php::test_an_unpinned_image_is_reported`
- `tests/Feature/Builds/RunSpecificationTest.php::test_the_rendered_argv_carries_the_hardening_flags`
- `tests/Feature/Unsafe/BuildImagePinningTest.php::test_the_acknowledgement_does_not_turn_the_finding_into_a_pass`

</details>

### V15.2.5

**Tested** · Level 3

🛑 This is the requirement DocUp's architecture is built around, and the strongest row in this matrix. The dangerous functionality - running a project's own build - executes in a container with no credential, no database reachability, an egress allowlist enforced at nftables, a PID ceiling, a disk ceiling and a timeout; the runner REFUSES TO START if the sandbox can reach the database; a build cannot reach a sibling on its own network; and it cannot alter the backstop that enforces any of it. And none of it is there until an operator turns building on: as shipped, no container can start another.

<details><summary>Evidence (6)</summary>

- `tests/Feature/Builds/BuildingIsOffByDefaultTest.php::test_nothing_in_the_default_stack_can_control_docker`
- `tests/Feature/Builds/SandboxIsolationTest.php::test_the_runner_refuses_to_start_when_the_sandbox_can_reach_the_database`
- `tests/Feature/Builds/SandboxIsolationTest.php::test_a_build_cannot_reach_a_sibling_on_the_sandbox_network`
- `tests/Feature/Builds/SandboxIsolationTest.php::test_a_build_cannot_alter_the_backstop`
- `tests/Feature/Builds/CredentialIsolationTest.php::test_the_build_sandbox_cannot_see_the_fetch_credential`
- `tests/Feature/Builds/TrustZoneTopologyTest.php::test_the_proxy_is_the_only_bridge_out_of_the_sandbox_zone`

</details>

### V15.3.1

**Tested** · Level 1

Every API resource is a declared presenter and the presenter set and the declared resource set are asserted to be the same - so a field reaches a client only by being written into a presenter. A secret column cannot be selected even by a permitted exception.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Api/OpenApiTest.php::test_the_presenter_methods_and_the_declared_resources_are_the_same_set`
- `tests/Arch/ArchitectureTest.php::test_no_permitted_exception_selects_a_secret_column`
- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_the_plaintext_is_absent_from_the_stored_row`

</details>

### V15.3.2

**Tested** · Level 2

🛑 The one egress client does not follow redirects, and git's own redirect following is disabled separately - which matters because a redirect is how an allowlisted host becomes the metadata service after the address check has already passed.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Source/GitSafetyTest.php::test_it_disables_git_redirect_following`
- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_default_options_are_the_safe_ones`
- `tests/Feature/Egress/EgressConfigurationTest.php::test_the_resolved_options_enforce_the_address_policy`

</details>

### V15.3.3

**Tested** · Level 2

No model is mass-assigned from a request. Every write goes through a declared service whose refusals have identifiers, an unknown field on a sealed record is refused outright, and a token cannot mint capability beyond the credential that asked for it.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Credentials/EnvelopeEncryptionTest.php::test_it_refuses_an_unknown_field`
- `tests/Arch/ArchitectureTest.php::test_no_api_controller_mints_a_token_without_the_credential_clamp`
- `tests/Feature/Api/TokenApiTest.php::test_a_rotation_is_clamped_to_the_credential_that_asks`
- `tests/Feature/Api/ResourceApiTest.php::test_an_undeclared_versioning_scheme_is_refused`

</details>

### V15.3.4

**Tested** · Level 2

The client IP comes from a trusted hop or not at all, the derivation rule is in the runbook so an operator can tell what their configuration implies, and 🛑 the requirement's own caveat - that even a correct IP is unreliable - is why an IP allowlist alone cannot satisfy a reader-policy requirement.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Edge/TrustedProxyTest.php::test_a_header_from_a_trusted_hop_is_honoured`
- `tests/Feature/Edge/TrustedProxyTest.php::test_a_spoofed_header_from_an_untrusted_hop_is_ignored`
- `tests/Feature/Docs/RunbookTest.php::test_the_runbook_states_the_client_ip_derivation_rule`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_a_gate_only_rule_is_refused_at_write_time`

</details>

### V15.3.5

**Tested** · Level 2

🛑 `declare(strict_types=1)` in every file and Larastan at level 8 repo-wide, level 9 in the serving, authentication, artifact and configuration namespaces - which is where type confusion would be exploitable rather than merely a bug. The architecture preset asserts the declaration rather than trusting it, and an attempt counter read from a header is read numerically.

**Note.** 🛑 `tests/Arch/PresetsTest.php` is cited as a WHOLE FILE and that is the second legal citation form. A Pest architecture file is a list of `arch()` expectations with no named test methods, so there is no `::method` to name - and the four presets it holds (`php`, `security`, `laravel`, `strict`) are what assert `declare(strict_types=1)` across the repository. `docup:asvs --check` resolves a citation without `::` by requiring the file to exist and to contain at least one `arch()` expectation.

<details><summary>Evidence (3)</summary>

- `tests/Arch/PresetsTest.php`
- `tests/Unit/Readers/HandoffSafetyTest.php::test_the_attempt_counter_is_read_numerically`
- `tests/Feature/UuidKeyTest.php::test_find_and_where_in_resolve_canonical_strings`

</details>

### V15.3.6

**Tested** · Level 2

🛑 DocUp ships two scripts (RM-713): the dashboard, which never receives documentation content, and the reader chrome (`/_/addons/docup.js`), which runs on documentation pages, in a closed shadow root, and takes its data from DocUp's own addons endpoint, never from the page. Project data reaches it in two forms: branding tokens, none of which admits raw markup or script, and an announcement DocUp renders on the server to five inline elements with escaped text, which the chrome filters to the same five again after parsing. The chrome's own tests run in the JS suite (`tests/Js`).

<details><summary>Evidence (5)</summary>

- `tests/Arch/BrandingArchitectureTest.php::test_no_token_type_admits_raw_markup_or_script`
- `tests/Arch/BrandingArchitectureTest.php::test_the_registry_holds_forty_five_tokens`
- `tests/Unit/Branding/ChromeAndEmailTest.php::test_the_announcement_keeps_the_five_elements_it_admits`
- `tests/Unit/Branding/ChromeAndEmailTest.php::test_escaped_markup_stays_text`
- `tests/Feature/Seo/GeneratedArtifactsTest.php::test_llms_txt_escapes_a_hostile_title`

</details>

### V15.3.7

**Tested** · Level 2

🛑 A duplicated header is refused outright rather than resolved to the first or the last value - which is the only safe answer, because every other answer is a guess about which hop the attacker controls. A page address given twice in a query is decided and described as one page: the one authorised is always the one answered for.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Mtls/MtlsBoundaryTest.php::test_a_duplicated_certificate_header_is_refused_outright`
- `tests/Feature/HeaderTrust/HeaderTrustTest.php::test_a_duplicated_header_is_refused_outright`
- `tests/Feature/Serving/ComponentCeilingServingTest.php::test_a_path_given_twice_is_authorised_and_answered_as_one`

</details>

## V16 Security Logging and Error Handling

### V16.1.1

**Tested** · Level 2

The inventory exists as documentation and is checked against the code: every channel, what each records, the format, where it goes, who may read it and how long it is kept.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Docs/LogInventoryPageTest.php::test_the_inventory_lists_every_configured_channel`
- `tests/Feature/Docs/LogInventoryPageTest.php::test_every_listed_retention_matches_the_registry`
- `tests/Arch/RetentionArchitectureTest.php::test_only_the_retention_block_reads_a_retention_variable`

</details>

### V16.2.1

**Tested** · Level 2

Every record is one line of JSON carrying the request identifier, and the identifier propagates from the request that triggered a build into that build's own log - so a timeline can be assembled across the two.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Logging/StructuredLogsTest.php::test_each_record_is_one_line_of_json_carrying_the_request_identifier`
- `tests/Feature/Logging/BuildCorrelationTest.php::test_the_trigger_stores_the_identifier_the_request_is_logging_under`
- `tests/Feature/Logging/RequestIdHeaderTest.php::test_every_response_names_the_request`

</details>

### V16.2.2

**Tested** · Level 2

Timestamps are UTC, the day boundary every retention rule uses is UTC rather than the installation's timezone, and `docup:doctor` fails on a clock that has drifted.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Analytics/RetentionTest.php::test_the_day_boundary_is_utc_and_not_the_installations_timezone`
- `tests/Feature/Operations/DoctorClockAndDnsTest.php::test_the_clock_check_measures_the_pair_and_says_what_it_cannot_prove`

</details>

### V16.2.3

**Tested** · Level 2

A channel that is not a Monolog channel is refused rather than silently unprocessed, and an architecture test asserts every configured channel carries the redactor - so a new channel cannot be added outside the inventory without failing.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Logging/StructuredLogsTest.php::test_a_non_monolog_channel_is_refused`
- `tests/Arch/ArchitectureTest.php::test_every_log_channel_is_structured_with_the_redactor_last`
- `tests/Feature/Docs/LogInventoryPageTest.php::test_the_inventory_lists_every_configured_channel`

</details>

### V16.2.4

**Tested** · Level 2

One line of JSON per record, with the same keys in every channel, and an unrecognised format still produces JSON rather than falling back to something a processor cannot read.

<details><summary>Evidence (2)</summary>

- `tests/Feature/Logging/StructuredLogsTest.php::test_an_unrecognised_format_still_produces_json`
- `tests/Feature/Logging/StructuredLogsTest.php::test_the_text_format_keeps_the_identifier`

</details>

### V16.2.5

**Tested** · Level 2

🛑 A registered secret is redacted in every encoding it could appear in, the redactor is the last processor to run so nothing re-introduces it, and a reader's subject never reaches the decision log in the clear.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Logging/StructuredLogsTest.php::test_the_redactor_is_the_last_processor_to_run`
- `tests/Feature/Builds/BuildLogTest.php::test_a_registered_secret_is_redacted_in_every_encoding`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_no_reader_subject_reaches_the_decision_log_in_the_clear`
- `tests/Arch/ArchitectureTest.php::test_every_log_channel_redacts_secrets`

</details>

### V16.3.1

**Tested** · Level 2

Authentication is audited on both outcomes, with the factors used, and the audit log is append-only at the database rather than by convention.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Access/BreakGlassTest.php::test_a_refused_attempt_is_audited`
- `tests/Feature/AuditAppendOnlyTest.php::test_the_application_cannot_update_an_audit_event`
- `tests/Feature/Oidc/TwoRealmLoginTest.php::test_two_projects_authenticate_against_two_realms_in_one_session`

</details>

### V16.3.2

**Compensating control** · Level 2

Every denial and every challenge is its own row. Allows are aggregated to one row per session, version and hour, so "all authorization decisions" is not literally true of an allow.

**The control instead.** 🛑 The asymmetry is deliberate and it is the only version of this requirement that survives contact with a documentation host. A reader opening one page with sixty assets authorises sixty times. Sixty rows per page view is the shape that makes an access log unaffordable, then switched off by an operator who needs the disk, then absent on the day somebody asks what happened - which is a worse outcome than aggregation by every measure. What is kept in full: every denial, every challenge, the rule that decided, the binding that satisfied it and the reason code, for ninety days, individually. Those are the rows an incident review, the containment self-test and the access simulator all read. An allow is still recorded - the session, the version and the hour are there - so "this identity read this version in this hour" is answerable; what is not answerable is which of the sixty assets they fetched. The aggregation is done by a nullable unique key rather than a branch, so a denial cannot be aggregated by a coding mistake: the key is NULL for a denial and a digest for an allow, and MySQL's treatment of NULL in a unique index does the rest.

*Accepted 2026-12-09 in 8a7a9db.*

### V16.3.3

**Tested** · Level 2

An attempt to bypass a control is recorded as an attempt, not as a coincidence: a refused break-glass, a simulated policy query, an automation rule that fired and every feature-flag flip are each audited with the identity that did it.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Access/PolicySimulatorRouteTest.php::test_a_simulation_is_audited`
- `tests/Feature/Features/FeatureRegistryTest.php::test_every_flip_is_audited`
- `tests/Feature/Automation/AutomationRuleTest.php::test_a_fired_rule_is_audited_with_its_identity`
- `tests/Feature/Access/ReaderAuthorisationTest.php::test_denials_are_individual_rows_and_allows_aggregate`

</details>

### V16.3.4

**Tested** · Level 2

An unexpected failure is logged with its trace and without its arguments, and a security control that fails degrades visibly - a provider binding that cannot be read degrades rather than throwing, and serves a branded 503 rather than falling through to a healthy one.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Credentials/NoTokenInLogsTest.php::test_a_logged_exception_keeps_its_trace_and_leaks_no_arguments`
- `tests/Feature/Providers/ProviderCorpusTest.php::test_an_unreadable_envelope_degrades_rather_than_throws`
- `tests/Feature/Providers/ReaderProviderTest.php::test_a_degraded_binding_does_not_fall_back_to_a_healthy_one`

</details>

### V16.4.1

**Tested** · Level 2

🛑 Log injection: an inbound request identifier carrying a newline and a forged JSON record produces no second record and is never adopted as the installation's own identifier.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Logging/LoggingCorpusTest.php::test_corpus_logging_002_an_inbound_header_cannot_forge_a_record`
- `tests/Feature/Logging/RequestIdHeaderTest.php::test_an_inbound_identifier_is_not_echoed_back_as_ours`
- `tests/Feature/Builds/BuildLogTest.php::test_nul_bytes_are_stripped_and_long_lines_truncated`

</details>

### V16.4.2

**Tested** · Level 2

🛑 The audit log cannot be modified by the application at all: database triggers refuse an UPDATE and a DELETE, the chain is hash-linked, and a daily anchor is written to a second store so that a tampered chain is detectable even by somebody who owns the database.

<details><summary>Evidence (4)</summary>

- `tests/Feature/AuditAppendOnlyTest.php::test_the_application_cannot_update_an_audit_event`
- `tests/Feature/AuditAppendOnlyTest.php::test_the_application_cannot_delete_an_audit_event`
- `tests/Feature/AuditAnchorDigestTest.php::test_verify_fails_when_the_two_stores_name_different_heads`
- `tests/Arch/SearchArchitectureTest.php::test_no_application_code_truncates_the_audit_trail`

</details>

### V16.4.3

**Compensating control** · Level 2

DocUp writes structured logs to standard error, keeps a rotated copy on the host, and writes its audit anchor to a second store. It does not itself ship logs to a separate system.

**The control instead.** DocUp's supported deployment is one host and one compose file, and it does not bundle a log pipeline: an installation that needs one has one, and a second opinionated shipper in this repository would be a daemon with its own credentials, its own egress and its own failure modes on a profile whose claim is that it has none of those. What is in place so that shipping is an operator's configuration rather than an engineering project: every channel is one line of JSON with the same keys, so any collector reads it without a parser; everything goes to standard error, which is where every container log driver already looks, and to a daily file on the host rotated at the application-log retention period; the log inventory documents each channel and its retention; and 🛑 the one thing that genuinely cannot wait for an external system - proof that the audit chain was not rewritten - is solved inside the product by anchoring the daily head to an independently configured store, which `audit:verify` and `docup:doctor` both check. The residual risk is an installation that never configures a collector: its logs live and die with the host, for the retention period and no longer. The operator documentation states that plainly.

*Accepted 2026-12-16 in 7fdd77b.*

### V16.5.1

**Tested** · Level 2

A reader is told nothing: a refusal carries no reason, a malformed identifier is a 404 rather than a 500, and an architecture test forbids any permitted exception from selecting a secret column.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Saml/SamlAcsTest.php::test_a_refusal_tells_the_reader_nothing`
- `tests/Feature/CrossTenantAccessTest.php::test_a_malformed_identifier_is_404_not_500`
- `tests/Feature/UuidKeyTest.php::test_route_binding_with_an_invalid_key_returns_404_not_500`
- `tests/Arch/ArchitectureTest.php::test_no_permitted_exception_selects_a_secret_column`

</details>

### V16.5.2

**Tested** · Level 2

An external dependency that fails degrades rather than failing open: a degraded provider binding serves a branded 503, a rate-limited announcement stops instead of retrying, and a search operator the engine cannot take degrades to terms.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Providers/ReaderProviderTest.php::test_a_degraded_binding_returns_a_branded_503`
- `tests/Feature/Previews/PreviewAnnouncementTest.php::test_a_rate_limited_status_degrades_and_stops`
- `tests/Feature/Search/EngineContractTest.php::test_an_operator_like_query_degrades_to_terms`

</details>

### V16.5.3

**Tested** · Level 2

🛑 Nothing fails open. The feature-flag registry has a no-fail-open invariant `docup:doctor` fails on, a break-glass override does not defeat a degraded binding or a stale index, and the build sandbox refuses to start rather than running without isolation.

<details><summary>Evidence (3)</summary>

- `tests/Feature/Features/FeatureRegistryTest.php::test_doctor_fails_on_an_unsound_registry`
- `tests/Feature/Access/BreakGlassTest.php::test_the_override_does_not_defeat_a_degraded_binding_or_a_stale_index`
- `tests/Feature/Builds/SandboxIsolationTest.php::test_the_runner_refuses_to_start_when_the_sandbox_can_reach_the_database`

</details>

### V16.5.4

**Tested** · Level 3

The framework's handler is the last resort for a web request, and the runner - the one process that is not a web request - treats a lost or silent worker as its own named outcome rather than letting a build hang.

<details><summary>Evidence (4)</summary>

- `tests/Feature/Logging/StructuredLogsTest.php::test_an_exception_keeps_its_stack_trace`
- `tests/Feature/Builds/SandboxRefusalsTest.php::test_every_exit_criterion_has_a_distinct_identifier_and_its_own_message`
- `tests/Feature/Builds/BuildAvailabilityTest.php::test_a_trigger_is_refused_when_the_sandbox_self_test_has_not_passed`
- `tests/Feature/Builds/BuildGovernorTest.php::test_fifty_infrastructure_failures_disable_nothing`

</details>

## V17 WebRTC

### V17.1.1

**Not applicable** · Level 2

There is no TURN service.

**Why it does not apply.** DocUp ships no TURN relay. The only outbound network capability in the product is one hardened HTTP client whose address policy refuses reserved, loopback and link-local ranges outright - which is the same protection this requirement asks a TURN service for, applied to the surface that does exist.

### V17.2.1

**Not applicable** · Level 2

There is no DTLS certificate, because there is no media server.

**Why it does not apply.** No media is transported. The documented key-management policy that this requirement would govern does exist (the keys documentation, covering the application key, data keys and the audit key), and it is verified under V11 and V14 rather than here.

### V17.2.2

**Not applicable** · Level 2

There is no media server to configure DTLS-SRTP on.

**Why it does not apply.** No DTLS endpoint of any kind exists in the product: there is nothing that speaks a datagram transport, so there is no cipher-suite selection to get wrong. 🛑 The analogous decision DocUp does make - which TLS versions and cipher suites the edge negotiates - is V12.1.1 and V12.1.2, and is measured by a real handshake against the running proxy rather than by reading configuration, because a protocol floor asserted from a config file is a floor nobody tested.

### V17.2.3

**Not applicable** · Level 2

There is no SRTP stream to authenticate.

**Why it does not apply.** There is no RTP, so there is no RTP injection: the surface this requirement protects does not exist. DocUp's equivalent question - can a client inject into a stream it should not reach - is asked of the one real-time surface it does have, the build-log WebSocket, and answered there: a subscriber is authorised per build before any frame is sent.

### V17.2.4

**Not applicable** · Level 2

There is no media server to feed malformed SRTP to.

**Why it does not apply.** No media parser exists to survive malformed input. 🛑 The requirement's actual concern - that a malformed frame must not stop service for everybody else - is one DocUp takes seriously on the surfaces it has, which is why a malformed archive is refused by the ingestor without affecting any other build and why one organisation's build flood cannot delay another's.

### V17.3.1

**Not applicable** · Level 2

There is no signalling server.

**Why it does not apply.** DocUp has one real-time surface - the build-log stream over WebSocket - and it is not WebRTC signalling. It is covered where it belongs: by the named rate-limiter registry, by `BuildLogBroadcastTest`, and by the channel authorisation rows at V4.4.1 to V4.4.4.

### V17.3.2

**Not applicable** · Level 2

There is no signalling message to malform.

**Why it does not apply.** See V17.3.1. The build-log stream's own malformed-input handling is asserted by `BuildLogApiTest` and `BuildLogStreamingTest`; neither is a WebRTC surface.
