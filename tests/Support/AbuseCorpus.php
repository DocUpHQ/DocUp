<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

/**
 * Read access to the permanent abuse corpus (§9.4).
 *
 * The corpus is append-only evidence: a numbered case says what attack was
 * tried, which requirement it defends and what the application must do. Phase
 * 37 made it a gate, and the gate needs one honest answer to "is this case
 * driven by anything?" — which `CorpusCoverageTest` answers by looking for the
 * case's identifier in the test tree. That only works if a test that defends a
 * case **says so**, so this exists to make saying so a single line.
 *
 * 🛑 Reads from the file, not from a copy. Nineteen test files predate this
 * helper and each decodes the corpus itself; they are left alone, because a
 * sweeping refactor of twenty security suites to save nineteen json_decode
 * calls is risk spent on tidiness. New call sites use this.
 */
final class AbuseCorpus
{
    /** @var list<array<string, mixed>>|null */
    private static ?array $cases = null;

    /**
     * One case, by its committed identifier.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException when no such case exists — a test naming a case
     *                           the corpus does not carry is a test asserting
     *                           against nothing
     */
    public static function case(string $id): array
    {
        foreach (self::all() as $case) {
            if (($case['id'] ?? null) === $id) {
                return $case;
            }
        }

        throw new \RuntimeException("The abuse corpus has no case [{$id}].");
    }

    /**
     * What the named case says must happen.
     *
     * The value rather than a literal, so that a case and the test defending it
     * cannot drift apart — which is exactly what had happened to the six
     * `config` cases Phase 37 found expecting identifiers the application
     * cannot produce.
     */
    public static function expect(string $id): string
    {
        $case = self::case($id);

        return is_string($case['expect'] ?? null)
            ? $case['expect']
            : throw new \RuntimeException("Corpus case [{$id}] has no scalar expectation.");
    }

    /**
     * The §-reference the named case defends, for a failure message that says
     * which requirement just stopped being true.
     */
    public static function defends(string $id): string
    {
        return (string) (self::case($id)['defends'] ?? '');
    }

    /**
     * Every case in one family.
     *
     * @return list<array<string, mixed>>
     */
    public static function ofCategory(string $category): array
    {
        return array_values(array_filter(
            self::all(),
            static fn (array $case): bool => ($case['category'] ?? null) === $category,
        ));
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        if (self::$cases !== null) {
            return self::$cases;
        }

        /** @var array{cases: list<array<string, mixed>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(self::path()),
            true,
            64,
            JSON_THROW_ON_ERROR,
        );

        return self::$cases = $corpus['cases'];
    }

    /**
     * 🛑 Resolved from this file's own location, not from `base_path()`.
     *
     * PHPUnit builds a data provider before the application is booted, so a
     * provider calling `base_path()` dies in the container with
     * "Call to undefined method Container::basePath()" — and dies as an
     * *invalid data provider*, which reads like a broken test rather than a
     * missing application.
     */
    public static function path(): string
    {
        return __DIR__.'/../Fixtures/AbuseCorpus/corpus.json';
    }
}
