<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Versions\VersioningScheme;

/**
 * One Read the Docs project, as its API v3 describes it.
 *
 * 🛑 **One parser, two transports.** {@see RtdApiSource} and
 * {@see RtdArchiveSource} both land here, so a field name is spelled once.
 * This is the shape Phase 33 kept finding the absence of: two readers of one
 * fact drift, and the one that drifts is the one nobody is testing. It also
 * means the committed capture under `tests/Fixtures/rtd` exercises exactly the
 * code the live fetch does.
 *
 * The field names are Read the Docs' own, taken from its published API v3
 * reference rather than guessed:
 *
 * ```
 * { "name": "Pip", "slug": "pip",
 *   "language": {"code": "en", "name": "English"},
 *   "repository": {"url": "https://github.com/pypa/pip", "type": "git"},
 *   "default_version": "stable", "default_branch": "master",
 *   "subproject_of": null, "translation_of": null,
 *   "urls": {"documentation": "http://pip.pypa.io/en/stable/", ...},
 *   "users": [{"username": "dstufft"}],
 *   "privacy_level": "public",
 *   "versioning_scheme": "multiple_versions_with_translations" }
 * ```
 *
 * 🛑 Two of those are the whole reason this class exists rather than an array.
 * `users` carries **only a username** — no email anywhere in the API — which
 * is why §8.21.1's "maintainers → invitations" cannot be done from the API
 * alone. And `urls.documentation` is the only place a **custom domain**
 * appears: Read the Docs publishes no domains endpoint at all, so a project
 * served at `https://docs.example.com/en/stable/` is the only evidence the
 * domain exists.
 */
final readonly class RtdProject
{
    /**
     * @param  list<string>  $maintainers  usernames; the API exposes no address
     * @param  list<string>  $tags
     */
    private function __construct(
        public string $slug,
        public string $name,
        public string $language,
        public ?string $defaultVersion,
        public ?string $defaultBranch,
        public ?string $repositoryUrl,
        public ?string $repositoryType,
        public ?string $subprojectOf,
        public ?string $translationOf,
        public ?string $documentationUrl,
        public string $privacyLevel,
        public string $versioningScheme,
        public array $maintainers,
        public array $tags,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws PortabilityRefused when the payload is not a project
     */
    public static function fromApi(array $payload): self
    {
        $slug = RtdSlug::assert($payload['slug'] ?? null);

        $language = $payload['language'] ?? null;
        $repository = $payload['repository'] ?? null;
        $urls = $payload['urls'] ?? null;

        return new self(
            slug: $slug,
            name: self::text($payload['name'] ?? null) ?? $slug,
            /*
             * 🛑 `language.code`, not `language`. The API nests it as
             * `{code, name}` and the bare string was the shape of an older
             * version — reading `$payload['language']` yields an array, which
             * casts to "Array" and silently creates a project whose every
             * version is in a language called `Array`.
             */
            language: mb_strtolower(
                (is_array($language) ? self::text($language['code'] ?? null) : self::text($language)) ?? 'en',
            ),
            defaultVersion: self::text($payload['default_version'] ?? null),
            defaultBranch: self::text($payload['default_branch'] ?? null),
            repositoryUrl: is_array($repository) ? self::text($repository['url'] ?? null) : null,
            repositoryType: is_array($repository) ? self::text($repository['type'] ?? null) : null,
            /*
             * 🛑 A slug or null, never a nested object. The API's own note
             * says these "now return only the project slug" where they used to
             * return a full project — so both shapes exist in the wild and
             * both are reduced to the slug here.
             */
            subprojectOf: self::slugOrNull($payload['subproject_of'] ?? null),
            translationOf: self::slugOrNull($payload['translation_of'] ?? null),
            documentationUrl: is_array($urls) ? self::text($urls['documentation'] ?? null) : null,
            privacyLevel: self::text($payload['privacy_level'] ?? null) ?? 'public',
            versioningScheme: self::text($payload['versioning_scheme'] ?? null)
                ?? 'multiple_versions_with_translations',
            maintainers: self::usernames($payload['users'] ?? null),
            tags: self::strings($payload['tags'] ?? null),
        );
    }

    /**
     * §8.6.9's scheme this project's URLs are in.
     *
     * 🛑 The three Read the Docs schemes are the three DocUp ones, one for
     * one, which is why §8.21.1 needs no generated redirects for the URL
     * *shape*: `multiple_versions_with_translations` is `/{lang}/{version}/`,
     * `multiple_versions_without_translations` is `/{version}/` and
     * `single_version_without_translations` is `/`. The importer writes the
     * column and the §7.3 grammar does the rest.
     *
     * An unrecognised value falls back to the two-segment grammar rather than
     * guessing something narrower: a project imported as single-version whose
     * URLs carry a version segment serves nothing, while the reverse merely
     * adds a segment the operator can see and fix.
     */
    public function scheme(): VersioningScheme
    {
        return match ($this->versioningScheme) {
            'multiple_versions_with_translations' => VersioningScheme::LangAndVersion,
            'multiple_versions_without_translations' => VersioningScheme::MultiVersion,
            'single_version_without_translations' => VersioningScheme::SingleVersion,
            default => VersioningScheme::LangAndVersion,
        };
    }

    /** @return list<string> */
    private static function usernames(mixed $users): array
    {
        if (! is_array($users)) {
            return [];
        }

        $out = [];

        foreach ($users as $user) {
            $name = is_array($user) ? self::text($user['username'] ?? null) : self::text($user);

            if ($name !== null) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $out = [];

        foreach ($values as $value) {
            $text = self::text($value);

            if ($text !== null) {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * A slug from a field that may hold a slug, a project object, or null.
     *
     * Returns null for anything unusable rather than refusing: a superproject
     * this importer was not asked about is a relationship to leave alone, not
     * a reason to abandon the migration.
     */
    private static function slugOrNull(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['slug'] ?? null;
        }

        return RtdSlug::looksUsable($value) ? (string) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return is_int($value) || is_float($value) ? (string) $value : null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
