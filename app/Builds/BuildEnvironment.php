<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

/**
 * The environment a build container receives: `DOCUP_*` and §8.4.13's fourteen
 * `READTHEDOCS_*` aliases, classified by §8.4.6's three scopes.
 *
 * > "Thousands of real `conf.py` files branch on these variables and
 * > `sphinx-rtd-theme` consumes them. The aliases are a documented
 * > compatibility shim with a stated deprecation policy, not an accident."
 *
 * 🛑 **The project scope is withheld, not emptied** (§8.4.6, §8.7.10). Only the
 * default `agnostic` mode is implemented, and §8.4.12's `project_bound` opt-in
 * is refused (RM-109), so a build is reusable by every project that mounts the
 * component — the property §8.7.9's content key depends on. Injecting one
 * project's `READTHEDOCS_CANONICAL_URL` into an artifact served under another
 * project's domain is the concrete harm, not a theoretical one.
 *
 * 🛑 **`$DOCUP_OUTPUT` and `$READTHEDOCS_OUTPUT` are the same directory**
 * (§8.4.5). Not two directories that are merged afterwards — the same one, so
 * a generator writing to either is writing to the place `collect` will read.
 */
final readonly class BuildEnvironment
{
    /** Where the repository is checked out inside the build container. */
    public const REPOSITORY_PATH = '/workspace/source';

    /** §8.4.5's single output directory. */
    public const OUTPUT_PATH = '/workspace/output';

    /** Where a Python toolchain's virtualenv lives, for the alias that names it. */
    public const VIRTUALENV_PATH = '/workspace/venv';

    /**
     * @param  string  $componentKey  the component's `key`, never a project slug
     * @param  string  $versionLabel  derived from the ref, never from a project
     * @param  string  $versionType  `branch`, `tag` or `external`
     * @param  string|null  $basePath  🛑 §8.7.11's `$DOCUP_BASE_PATH`, and the
     *                                 ONLY project-derived value permitted in a
     *                                 container — see {@see byScope()}
     */
    public function __construct(
        public string $productionDomain,
        public string $componentKey,
        public string $cloneUrl,
        public string $refIdentifier,
        public string $commitSha,
        public string $versionLabel,
        public string $versionType = 'branch',
        public ?string $basePath = null,
    ) {}

    /**
     * The same environment for a build that is served from `$basePath`.
     *
     * A method because the address is settled last: whether a build needs one
     * depends on its generator, which is known once the repository has been read.
     */
    public function servedFrom(?string $basePath): self
    {
        return new self(
            $this->productionDomain,
            $this->componentKey,
            $this->cloneUrl,
            $this->refIdentifier,
            $this->commitSha,
            $this->versionLabel,
            $this->versionType,
            $basePath,
        );
    }

    /**
     * The variables, by scope.
     *
     * Returned as a scope map rather than a flat array so that
     * {@see forContainer()} can drop a whole scope and an architecture test
     * can assert which scope a name belongs to. A flat array would make
     * "which of these is project-scoped?" a question about string prefixes.
     *
     * @return array<string, array<string, string>>
     */
    public function byScope(): array
    {
        return [
            EnvironmentScope::Installation->value => [
                // The marker thousands of conf.py files branch on. The
                // literal string "True", because that is the exact value Read
                // the Docs sets and the exact value those files compare
                // against; anything else silently takes the other branch.
                'READTHEDOCS' => 'True',
                'READTHEDOCS_OUTPUT' => self::OUTPUT_PATH,
                'READTHEDOCS_VIRTUALENV_PATH' => self::VIRTUALENV_PATH,
                'READTHEDOCS_REPOSITORY_PATH' => self::REPOSITORY_PATH,
                'READTHEDOCS_PRODUCTION_DOMAIN' => $this->productionDomain,

                'DOCUP' => 'True',
                'DOCUP_OUTPUT' => self::OUTPUT_PATH,
                'DOCUP_VIRTUALENV_PATH' => self::VIRTUALENV_PATH,
                'DOCUP_REPOSITORY_PATH' => self::REPOSITORY_PATH,
                'DOCUP_PRODUCTION_DOMAIN' => $this->productionDomain,
            ],

            EnvironmentScope::Component->value => [
                'READTHEDOCS_GIT_CLONE_URL' => $this->cloneUrl,
                'READTHEDOCS_GIT_IDENTIFIER' => $this->refIdentifier,
                'READTHEDOCS_GIT_COMMIT_HASH' => $this->commitSha,

                /*
                 * 🛑 Component-scoped, not project-scoped, and the distinction
                 * is not obvious. `READTHEDOCS_VERSION_NAME` is the **ref's**
                 * label — `main`, `v2.1` — which the component owns.
                 * `READTHEDOCS_VERSION` is the **consuming project's** version
                 * slug, which it does not. Read the Docs can treat them as the
                 * same thing because there one build belongs to one project.
                 */
                'READTHEDOCS_VERSION_NAME' => $this->versionLabel,
                'READTHEDOCS_VERSION_TYPE' => $this->versionType,

                'DOCUP_COMPONENT' => $this->componentKey,
                'DOCUP_GIT_CLONE_URL' => $this->cloneUrl,
                'DOCUP_GIT_IDENTIFIER' => $this->refIdentifier,
                'DOCUP_GIT_COMMIT_HASH' => $this->commitSha,
                'DOCUP_VERSION_NAME' => $this->versionLabel,
                'DOCUP_VERSION_TYPE' => $this->versionType,

                /*
                 * 🛑 §8.7.11's `$DOCUP_BASE_PATH`, and the one
                 * project-derived value §8.7.10 permits in a container.
                 *
                 * Read §8.7.10's list exactly: "project environment
                 * variable, secret, branding value, canonical URL,
                 * authentication context, **or mount path under
                 * `base_url_mode='relative'`**". The mount path under
                 * `injected` is deliberately absent from that list, and
                 * §8.7.11 says why it is safe: `injected` puts the address
                 * in the content key, so a build that saw an address is a
                 * build only that address can ever be served from.
                 * The project-agnostic invariant is not weakened; the
                 * build simply stops being shared, which is the cost
                 * §8.7.11 requires the dashboard to surface.
                 *
                 * In the COMPONENT scope rather than the project scope,
                 * because `forContainer()` drops the project scope
                 * entirely and this must reach the container. It is in the
                 * scope whose contents are in the content key, which is
                 * exactly the property that makes it safe.
                 *
                 * Absent, not empty, under `relative`: a generator reading
                 * `${DOCUP_BASE_PATH:-}` must see nothing, and an empty
                 * string is a value that some templates will happily
                 * prepend as `/`.
                 */
                ...($this->basePath === null ? [] : ['DOCUP_BASE_PATH' => $this->basePath]),
            ],

            /*
             * 🛑 Declared and never injected in the default mode. They are
             * listed rather than omitted so that the set is enumerable from
             * code — §8.4.13 owes a 14-variable table to the migration guide,
             * and a table assembled from a list that leaves out the forbidden
             * four would be wrong in the most misleading direction.
             */
            EnvironmentScope::Project->value => [
                'READTHEDOCS_PROJECT' => '',
                'READTHEDOCS_VERSION' => '',
                'READTHEDOCS_LANGUAGE' => '',
                'READTHEDOCS_CANONICAL_URL' => '',
            ],
        ];
    }

    /**
     * What actually enters the container.
     *
     * 🛑 §8.7.10, enforced here and asserted by
     * `ArchitectureTest::test_no_project_scoped_variable_reaches_a_build_container`.
     * The project scope is dropped entirely — the key is absent from the
     * returned array, not present with an empty value.
     *
     * @param  bool  $projectBound  §8.4.12's opt-in, which is not
     *                              implemented: true is refused, and
     *                              a test asserts the refusal.
     * @return array<string, string>
     */
    public function forContainer(bool $projectBound = false): array
    {
        $scopes = $this->byScope();

        $environment = array_merge(
            $scopes[EnvironmentScope::Installation->value],
            $scopes[EnvironmentScope::Component->value],
        );

        if ($projectBound) {
            throw new \LogicException(
                'build_context_mode: project_bound is not implemented (§8.4.12)',
            );
        }

        return $environment;
    }

    /**
     * The fourteen `READTHEDOCS_*` names §8.4.13 owes the migration guide.
     *
     * Derived from {@see byScope()} rather than restated, so the count can
     * never drift from the thing that injects them.
     *
     * @return list<string>
     */
    public static function readTheDocsAliases(): array
    {
        $blank = new self('docs.example.com', 'c', 'https://example.com/r.git', 'main', str_repeat('0', 40), 'main');

        $names = [];

        foreach ($blank->byScope() as $variables) {
            foreach (array_keys($variables) as $name) {
                if (str_starts_with($name, 'READTHEDOCS')) {
                    $names[] = $name;
                }
            }
        }

        sort($names);

        return $names;
    }
}
