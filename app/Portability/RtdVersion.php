<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * One Read the Docs version, as its API v3 describes it.
 *
 * ```
 * { "slug": "stable", "verbose_name": "stable",
 *   "identifier": "3a6b3995c1...", "ref": "19.0.2",
 *   "built": true, "active": true, "hidden": false,
 *   "type": "tag", "privacy_level": "public" }
 * ```
 *
 * 🛑 **`ref` is the `stable` pointer, and it is only ever set on `stable`.**
 * Read the Docs' own reference describes it as "the version slug where the
 * `stable` version points to. `null` when it's not the stable version". So the
 * two pointers Phase 34's exit criterion asks for come from two different
 * places: `latest` from the project's `default_version`, and what `stable`
 * resolves to from this field on the `stable` row. An importer that looked for
 * a `stable_version` key on the project would find nothing and silently import
 * no pointer at all.
 *
 * 🛑 `type` is documented only as `branch` or `tag`. `external` (a pull-request
 * build) and `unknown` are observable in the wild and are not in the
 * reference, so {@see self::isImportable()} answers the question rather than
 * every call site matching on strings.
 */
final readonly class RtdVersion
{
    private function __construct(
        public string $slug,
        public ?string $verboseName,
        public ?string $identifier,
        public ?string $ref,
        public bool $built,
        public bool $active,
        public bool $hidden,
        public string $type,
        public string $privacyLevel,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws PortabilityRefused when the payload is not a version
     */
    public static function fromApi(array $payload): self
    {
        $slug = $payload['slug'] ?? null;

        if (! is_string($slug) || trim($slug) === '') {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceMalformed,
                'a version with no slug',
            );
        }

        return new self(
            slug: trim($slug),
            verboseName: self::text($payload['verbose_name'] ?? null),
            identifier: self::text($payload['identifier'] ?? null),
            ref: self::text($payload['ref'] ?? null),
            built: ($payload['built'] ?? false) === true,
            active: ($payload['active'] ?? true) === true,
            hidden: ($payload['hidden'] ?? false) === true,
            type: self::text($payload['type'] ?? null) ?? 'unknown',
            privacyLevel: self::text($payload['privacy_level'] ?? null) ?? 'public',
        );
    }

    /**
     * Whether this version becomes a DocUp version.
     *
     * 🛑 `external` is excluded, and it is the one that matters: an external
     * version is a **pull-request build**, which in DocUp is a preview — an
     * ephemeral version owned by §8.20's machinery, torn down when the pull
     * request closes, and refused to anything else by
     * `VersionRejection::KindNotCreatable`. Importing one would create a row
     * nothing will ever clean up.
     */
    public function isImportable(): bool
    {
        return $this->type !== 'external';
    }

    /**
     * §8.6.2's `kind`, from Read the Docs' `type`.
     *
     * A tag is a `release`, everything else is a `channel`. `unknown` lands on
     * `channel` deliberately: a channel is the weaker claim — it moves — and
     * importing a mystery as a release would assert immutability about a ref
     * this importer knows nothing about.
     */
    public function docupKind(): string
    {
        return $this->type === 'tag' ? 'release' : 'channel';
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
