<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Addons;

use App\Access\AccessSurface;
use App\Access\ComponentCeiling;
use App\Access\ReaderGate;
use App\Serving\ManifestReader;
use App\Serving\VersionUrl;

/**
 * 🛑 §8.7.17's per-version cross-reference map, for the payload.
 *
 * > "The addons payload MUST carry the per-version cross-reference map so the
 * > client progressively rewrites visible hrefs for humans, with the 302
 * > remaining the no-JavaScript and AI-agent path."
 *
 * ## What the client needs, and why it is a base rather than a table
 *
 * A reference in built HTML is `/_/x/{component}/{path}` (§8.7.16). The final
 * URL is that component's mount root inside the version being read, plus the
 * path — so the map is **one base per component**, not one entry per reference.
 * A per-reference table would be unbounded in the size of the documentation and
 * would have to be regenerated whenever a mount moved; a base changes only when
 * the composition does.
 *
 * It also means an unresolvable reference stays unresolvable at the client:
 * a component absent from this map is one the client leaves alone, so the link
 * still goes to `/_/x/...` and still gets §8.7.16's 404 from the server. 🛑 The
 * rewriter must never invent a target, because §8.7.16's whole argument for a
 * serve-time 302 is that "sending every typo to the home page is how a broken
 * link becomes invisible".
 *
 * ## 🛑 The base and the 302 must agree
 *
 * `App\Http\Controllers\Serving\CrossReferenceController` builds §8.7.16's `Location` from §7.3's parts
 * inline. This builds the same prefix through {@see VersionUrl}, which is where
 * §4.3 puts the one statement of the grammar — and
 * `PayloadContractTest::test_the_cross_reference_base_agrees_with_the_servers_302()`
 * asserts that base + path is byte-identical to the controller's `Location` for
 * the same reference. The equivalence is asserted rather than assumed because
 * the two are reached by different routes: the client uses this and a crawler
 * uses that, and a divergence would be invisible to whichever one nobody
 * tested.
 */
final readonly class CrossReferenceMap
{
    /**
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ReaderGate  $gate  §8.12.21's gate, asked whether the reader may open each component
     */
    public function __construct(private ManifestReader $manifests, private ReaderGate $gate) {}

    /**
     * Component key => the base URL a reference resolves against.
     *
     * Every base ends with a slash, so the client's rewrite is a concatenation
     * and cannot produce `/en/v1guide.html` for a component mounted at the
     * version root.
     *
     * 🛑 Only the components this reader may open (RM-296, §8.12.21). The map is
     * a name and an address for each, so sent whole it told anyone reading a
     * public version where a `restricted` component was mounted in it, which is
     * what `/_/x/{component}` and `/_/composition` already refuse to say. A
     * reference left out stays a `/_/x/` link, and that answers for itself.
     *
     * @return array<string, string>
     */
    public function for(AddonsContext $context): array
    {
        $version = $context->version;

        if ($version === null || $version->publishedManifestId === null) {
            return [];
        }

        $manifestId = $version->publishedManifestId;
        $roots = [];

        foreach ($this->manifests->crossReferences($manifestId) as $key => $entry) {
            $mountPath = trim($entry['mount_path'], '/');
            $roots[(string) $key] = $mountPath === '' ? '' : $mountPath.'/';
        }

        $readable = $roots === [] ? [] : $this->gate->mayReadEach(
            mount: $context->mount,
            version: $version,
            language: $context->route->language,
            paths: array_map(ReaderGate::linkTo(...), array_values($roots)),
            surface: AccessSurface::Addons,
            componentCeiling: fn (string $path): ComponentCeiling => $this->manifests->ceilingForPath($manifestId, $path),
            reader: $context->reader,
        );

        $scheme = $context->mount->versioningScheme();
        $map = [];

        foreach ($roots as $key => $root) {
            if ($readable[ReaderGate::linkTo($root)] ?? false) {
                $map[(string) $key] = VersionUrl::document($context->mount, $scheme, $version, $root);
            }
        }

        return $map;
    }
}
