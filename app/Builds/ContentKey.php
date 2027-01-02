<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Builds\Toolchain\ToolchainPreset;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ProjectVersion;

/**
 * §8.7.9's content key — the one value that makes "build once" true.
 *
 * > "Builds MUST be identified by a content key over `organisation_id`,
 * > `component_id`, `commit_sha`, config digest, builder image, builder
 * > version, and — only when `base_url_mode='injected'` — the mount path;
 * > enforced `UNIQUE`, and satisfied from an existing successful build with
 * > the same key. This is what makes one repository feeding many projects
 * > build **once**."
 *
 * 🛑 **Every input is a property of the COMPONENT, never of a project.**
 * That is the whole content of §8.7.10 — "No project-scoped input ... MUST
 * enter a build container" — expressed as a hash rather than as a rule. If a
 * project id, a project slug, a canonical URL or a branding value were in
 * here, two projects mounting one component would compute two keys and build
 * twice, and the feature this phase exists for would be gone. The opposite
 * mistake is worse and quieter: an input that genuinely changes the output
 * and is NOT in the key means one project serves another project's bytes.
 *
 * 🛑 **The address is in the key only under `injected`.** Under `relative`,
 * the default, the build writes relative links and the same bytes work at any
 * prefix, so the address changes nothing and must not enter. Under `injected`
 * it is baked into the output, so it changes everything and must. §8.7.11
 * calls the second case out as a loss of cross-project reuse, and this is
 * where that loss happens: a different address is a different key is a
 * different build. Two projects that serve a component at the same path, each
 * on its own host, still share one.
 *
 * The key is a hex SHA-256 because `builds.content_key` is `CHAR(64)` under
 * a `UNIQUE` index, and the uniqueness is what enforces the rule — not a
 * `SELECT` first. A check-then-insert would let two concurrent builds of one
 * component both miss and both build, which is precisely the race a
 * monorepo's push across three projects produces.
 */
final readonly class ContentKey
{
    /**
     * 🛑 Versioned, and the version is inside the hash.
     *
     * The day an input is added or removed, every existing key must stop
     * matching — otherwise a build produced under the old definition would
     * satisfy a request computed under the new one, which is the "one
     * project serves another's bytes" failure arriving through an upgrade.
     * Bumping this is how that is made safe, and it costs one full rebuild
     * of everything, once.
     */
    private const SCHEMA = 'docup.content-key/4';

    /**
     * Compute the key for one component build.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $componentId  raw 16 bytes
     * @param  string  $commitSha  the pinned commit, per §8.5.1
     * @param  string  $ref  🛑 the branch or tag the commit was pinned from (RM-566)
     * @param  string  $configDigest  the `.docup.yaml` digest
     * @param  string  $envDigest  §8.5.2's, which §8.5.14 makes carry the image digest
     * @param  int  $pipelineVersion  the "builder version" of §8.7.9
     * @param  string|null  $servedPath  🛑 the address, ONLY where {@see self::servedPathFor()} gives one
     * @param  string|null  $publicVariables  RM-825: {@see self::publicVariablesDigest()}, or null when the component has none
     * @param  bool  $untrustedSource  §8.5.10: whether this build was withheld credentials and variables
     */
    public static function compute(
        string $organisationId,
        string $componentId,
        string $commitSha,
        string $ref,
        string $configDigest,
        string $envDigest,
        int $pipelineVersion,
        bool $untrustedSource,
        ?string $servedPath = null,
        ?string $publicVariables = null,
    ): string {
        $key = [
            'schema' => self::SCHEMA,

            /*
             * 🛑 The organisation is in the key, and §8.5.19 explains why at
             * length for the fragment cache: "two organisations with
             * byte-identical sources can never share a fragment and the
             * cache cannot act as a cross-tenant file-existence oracle". The
             * same argument applies here with more force, because a build is
             * not a cache entry — it is bytes somebody will be served.
             */
            'organisation' => bin2hex($organisationId),
            'component' => bin2hex($componentId),
            'commit' => $commitSha,

            /*
             * 🛑 The ref as well as the commit (RM-566). The build is told
             * its ref (READTHEDOCS_GIT_IDENTIFIER, the version name, the
             * "Edit this page" link), and a commit does not decide its ref:
             * `main` and the tag `v1.0` at one commit are two builds. Without
             * this, v1.0 published main's build, named itself `main`, and no
             * rebuild could correct it.
             */
            'ref' => $ref,
            'config_digest' => $configDigest,

            // §8.5.2's env digest already carries the builder image digest
            // (§8.5.14), so "builder image" and the image's own version are
            // both inside this one value rather than listed twice.
            'env_digest' => $envDigest,
            'pipeline_version' => $pipelineVersion,

            /*
             * Null for a build that works wherever it is mounted, and null is
             * not `/`: a site built for the root of its host is a different
             * build from one built for anywhere. One key for the two would
             * serve prefix-baked HTML at a prefix it was not built for.
             */
            'served_path' => $servedPath,

            /*
             * 🛑 §8.5.10's trust level, and leaving it out was a real
             * defect rather than a theoretical one.
             *
             * An untrusted build receives **no component variables**
             * (`ComponentEnvironment::none()`), so it produces different
             * bytes from a trusted build of the same commit — and the key is
             * a claim that identical keys mean identical bytes. Without this
             * field a preview build of commit X reached `published`, and an
             * ordinary build of the same commit found it through
             * `reusableBuildFor()` and published *its* artifacts: production
             * documentation missing every variable substitution. The common
             * case is a fast-forward merge of a branch that already had a
             * preview.
             *
             * It is wrong in both directions, and the other one is worse: a
             * trusted build's output, with a variable's value baked into the
             * HTML, reused for an untrusted build. §8.5.19 already holds
             * that "a configuration that referenced a secret may not be
             * served from the cache either", and a build is not a cache
             * entry — it is bytes somebody will be served.
             *
             * The variable *values* are still not in this key, which is a
             * separate pre-existing gap: changing a component variable's
             * value does not invalidate a build. `configDigest` covers the
             * configuration file and `envDigest` the image and limits;
             * neither covers variables. Recorded rather than fixed here,
             * because a digest over secret values is exactly what §8.5.19
             * forbids and a digest over public ones alone would claim more
             * than it delivers.
             */
            'untrusted_source' => $untrustedSource,
        ];

        /*
         * 🛑 RM-825 (§8.7.9): a component variable is in the build's
         * environment, so its value decides the output as the commit does.
         * Without it a changed value answered `unchanged` until the next
         * commit. Added only when there is one, so a component with none
         * keeps the key it had, and nothing rebuilds merely because this
         * was added. A secret is present only as a digest of its
         * ciphertext ({@see ComponentEnvironment::keyMaterialOf()}), never
         * its value.
         */
        if ($publicVariables !== null) {
            $key['public_variables'] = $publicVariables;
        }

        return hash('sha256', (string) json_encode($key, JSON_THROW_ON_ERROR));
    }

    /**
     * The digest of a component's variables' key material, by name, or null
     * when it has none (RM-825).
     *
     * @param  array<string, string>  $public  {@see ComponentEnvironment::keyMaterialOf()}
     */
    public static function publicVariablesDigest(array $public): ?string
    {
        if ($public === []) {
            return null;
        }

        ksort($public, SORT_STRING);

        return hash('sha256', (string) json_encode($public, JSON_THROW_ON_ERROR));
    }

    /**
     * The address to put in the key, or null when the build does not depend on one.
     *
     * 🛑 Two things decide it. `base_url_mode: injected` is somebody's
     * declaration, on the mount or, failing that, the component (§8.7.11). The
     * generator is the other: three of them write their address into every page
     * whatever anybody declared, so a component declared `relative` that is
     * built with one of those is `injected` in fact (RM-388).
     *
     * The whole address and not the component's mount path alone, which is what
     * this used to be. The generators need the whole of it, and a key that held
     * the last part would let two versions share a build made for one of them.
     *
     * @param  bool  $writesItsAddress  {@see ToolchainPreset::$writesItsAddress}, or false
     *                                  while the repository has not been read
     */
    public static function servedPathFor(
        ProjectVersion $version,
        ?ComponentMount $mount,
        Component $component,
        bool $writesItsAddress = false,
    ): ?string {
        $mode = $mount->base_url_mode ?? $component->default_base_url_mode;

        return $writesItsAddress || $mode === 'injected' ? ServedAddress::of($version, $mount) : null;
    }
}
