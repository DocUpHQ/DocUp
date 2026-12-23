<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| No JavaScript dependency younger than the cooldown reaches the lock (§9.3.6)
|------------------------------------------------------------------------------
| `.npmrc`'s `min-release-age` binds only when npm writes the lock, and only
| an npm of 11.10 or later honours it: an older one ignores the key with a
| warning. CI installs with `npm ci`, which installs the lock as written and
| dates nothing. A lock written by npm 11.6 once held four packages under a
| week old, one published that day, and CI passed it (RM-324).
|
| So a pull request that changes `package-lock.json` is read here against its
| base:
|
|   1. every entry it adds or changes is dated from the npm registry, and one
|      published less than `min-release-age` days ago fails, by name;
|   2. an entry the base had that the head lost, while something in the head
|      still asks for it, fails: that is the lock a platform-specific npm
|      writes, and `npm ci` on Linux cannot install it;
|   3. a lock whose `name` is not `DocUp` fails: it was written somewhere
|      other than this repository's root.
|
| 🛑 It fails closed. An entry that is not from the npm registry, or whose
| version the registry gives no date for, is a failure, because "could not
| tell" is exactly what a cooldown exists to refuse.
|
| The cooldown is the larger of the base's and the head's figures, so a pull
| request cannot shorten the window it is judged by.
|
| 🛑 This file only READS. It runs no code from either revision and installs
| nothing; the only thing it fetches is each package's registry document.
|
| Every committed npm lock is read, each against its own `.npmrc` and its
| own expected name: the root's, and `deploy/node`'s, which is installed in
| the image that runs every Node project's build and was never read (RM-776,
| B45-3).
|
| A package npm bundled inside another's tarball (`"inBundle": true`) has no
| `resolved` of its own: it arrived inside the enclosing package, so that
| package's registry date stands for both. It passes only when that package
| is in the lock and is itself from the registry (RM-776, B45-4).
|
| Usage in CI:  php .github/scripts/lock-age.php <base> [<head>]
*/

require_once __DIR__.'/gate-scope.php';

final class LockAge
{
    /** The registry every entry must resolve from, and the one it is dated against. */
    public const string REGISTRY = 'https://registry.npmjs.org/';

    /** The name npm writes from this repository's root (package.json's own). */
    public const string LOCK_NAME = 'DocUp';

    /**
     * Every npm lock the repository commits, with the `.npmrc` that governs
     * it and the name npm writes into it there.
     *
     * @var list<array{lock: string, npmrc: string, name: string}>
     */
    public const array LOCKS = [
        ['lock' => 'package-lock.json', 'npmrc' => '.npmrc', 'name' => self::LOCK_NAME],
        ['lock' => 'deploy/node/package-lock.json', 'npmrc' => 'deploy/node/.npmrc', 'name' => 'docup-build-node'],
    ];

    /** A package name the registry can be asked about, scoped or not; nothing else reaches a URL. */
    private const string NAME = '#^(@[a-z0-9~][a-z0-9._~-]*/)?[a-z0-9~][a-z0-9._~-]*$#';

    /**
     * What is wrong with the head's lock, one line per problem; empty when nothing is.
     *
     * @param  string|null  $baseLock  the base's package-lock.json, or null when it had none
     * @param  string  $headLock  the head's package-lock.json
     * @param  int  $days  the cooldown, in days
     * @param  callable(string, string): ?int  $published  when a name's version was published, as a Unix time, or null when the registry does not say
     * @param  int  $now  the time to measure ages from, as a Unix time
     * @param  string  $lockName  the name npm writes into this lock where it lives
     * @return list<string>
     *
     * @throws JsonException when either lock is not JSON
     */
    public static function problems(?string $baseLock, string $headLock, int $days, callable $published, int $now, string $lockName = self::LOCK_NAME): array
    {
        $head = self::lock($headLock);
        $base = $baseLock === null ? ['name' => $lockName, 'packages' => []] : self::lock($baseLock);
        $problems = [];

        if ($head['name'] !== $lockName) {
            $problems[] = sprintf('the lock is named "%s", not "%s": it was not written where it lives', $head['name'], $lockName);
        }

        $asked = [];

        foreach ($head['packages'] as $path => $entry) {
            if ($path === '' || ($entry['link'] ?? false) === true) {
                continue;
            }

            $was = $base['packages'][$path] ?? null;

            if (is_array($was) && ($was['version'] ?? null) === ($entry['version'] ?? null) && ($was['resolved'] ?? null) === ($entry['resolved'] ?? null)) {
                continue;
            }

            if (($entry['inBundle'] ?? false) === true && self::bundledByRegistryPackage($path, $head['packages'])) {
                continue;
            }

            $name = self::nameOf($path, $entry);
            $version = is_string($entry['version'] ?? null) ? $entry['version'] : '';
            $resolved = is_string($entry['resolved'] ?? null) ? $entry['resolved'] : '';

            if (! str_starts_with($resolved, self::REGISTRY) || preg_match(self::NAME, $name) !== 1 || $version === '') {
                $problems[] = "{$path} is not a package from ".self::REGISTRY.', so its age cannot be read';

                continue;
            }

            /*
             * 🛑 RM-730: the tarball npm installs is `resolved`, and the age is
             * read for name and version. Unless the two name the same thing, a
             * lock could date an old ws@8.18.0 and install a package published
             * an hour ago from another URL, with that tarball's own integrity.
             * So `resolved` must be the URL the registry gives that name and
             * version, build metadata aside.
             */
            $expected = self::REGISTRY.$name.'/-/'.basename($name).'-'.preg_replace('/\+.*$/', '', $version).'.tgz';

            if ($resolved !== $expected) {
                $problems[] = "{$path} locks {$name}@{$version} but installs {$resolved}, not {$expected}";

                continue;
            }

            $key = $name.'@'.$version;

            if (isset($asked[$key])) {
                continue;
            }

            $asked[$key] = true;
            $when = $published($name, $version);

            if ($when === null) {
                $problems[] = "{$key}: the registry gives no publication date for this version";

                continue;
            }

            $age = $now - $when;

            if ($age < $days * 86400) {
                $problems[] = sprintf('%s was published %s, %s ago: younger than the %d-day cooldown in .npmrc', $key, gmdate('Y-m-d H:i', $when).' UTC', self::span($age), $days);
            }
        }

        foreach (self::lost($base['packages'], $head['packages']) as $line) {
            $problems[] = $line;
        }

        return $problems;
    }

    /**
     * When a registry document says a version was published, as a Unix time.
     *
     * @param  string  $document  the registry's full package document (`GET /<name>`)
     *
     * @throws JsonException when the document is not JSON
     */
    public static function publishedIn(string $document, string $version): ?int
    {
        $decoded = json_decode($document, true, 512, JSON_THROW_ON_ERROR);
        $time = is_array($decoded) && is_array($decoded['time'] ?? null) ? $decoded['time'] : [];
        $stamp = $time[$version] ?? null;

        if (! is_string($stamp)) {
            return null;
        }

        $parsed = strtotime($stamp);

        return $parsed === false ? null : $parsed;
    }

    /**
     * The cooldown an `.npmrc` sets, in days; 0 when it sets none.
     */
    public static function cooldown(?string $npmrc): int
    {
        foreach (preg_split('/\R/', (string) $npmrc) ?: [] as $line) {
            if (preg_match('/^\s*min-release-age\s*=\s*(\d+)\s*$/', $line, $match) === 1) {
                return (int) $match[1];
            }
        }

        return 0;
    }

    /**
     * The registry URL for a package's full document.
     *
     * @throws InvalidArgumentException when the name is not one the registry could hold
     */
    public static function documentUrl(string $name): string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException("not a package name: {$name}");
        }

        return self::REGISTRY.str_replace('/', '%2f', $name);
    }

    /**
     * Entries the base had and the head lost while the head still asks for them.
     *
     * @param  array<string, array<string, mixed>>  $base
     * @param  array<string, array<string, mixed>>  $head
     * @return list<string>
     */
    private static function lost(array $base, array $head): array
    {
        $present = [];

        foreach ($head as $path => $entry) {
            if ($path !== '') {
                $present[self::nameOf($path, $entry)] = true;
            }
        }

        $wanted = [];

        foreach ($head as $path => $entry) {
            $optionalPeers = is_array($entry['peerDependenciesMeta'] ?? null) ? $entry['peerDependenciesMeta'] : [];
            $fields = $path === '' ? ['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies'] : ['dependencies', 'optionalDependencies', 'peerDependencies'];

            foreach ($fields as $field) {
                foreach (array_keys(is_array($entry[$field] ?? null) ? $entry[$field] : []) as $name) {
                    $optional = $field === 'peerDependencies' && is_array($optionalPeers[$name] ?? null) && ($optionalPeers[$name]['optional'] ?? false) === true;

                    if (! $optional) {
                        $wanted[(string) $name] ??= $path === '' ? 'package.json' : $path;
                    }
                }
            }
        }

        $lines = [];

        foreach ($base as $path => $entry) {
            if ($path === '' || isset($head[$path])) {
                continue;
            }

            $name = self::nameOf($path, $entry);

            // Lost at one path and still installed at another is a dedupe, not a loss.
            if (! isset($present[$name]) && isset($wanted[$name])) {
                $lines[$name] = "{$name} is in the base's lock and missing from this one, and {$wanted[$name]} still asks for it: `npm ci` cannot install this lock";
            }
        }

        return array_values($lines);
    }

    /**
     * The package an entry installs: its alias target when it has one, else the folder it is installed in.
     *
     * @param  array<string, mixed>  $entry
     */
    /**
     * Whether the package that bundles this one is in the lock and came from
     * the registry, so its date covers what it bundled.
     *
     * @param  array<string, array<string, mixed>>  $packages
     */
    private static function bundledByRegistryPackage(string $path, array $packages): bool
    {
        $at = strrpos($path, '/node_modules/');

        if ($at === false) {
            return false;
        }

        $parent = $packages[substr($path, 0, $at)] ?? null;

        return is_array($parent)
            && ($parent['inBundle'] ?? false) !== true
            && str_starts_with(is_string($parent['resolved'] ?? null) ? $parent['resolved'] : '', self::REGISTRY);
    }

    private static function nameOf(string $path, array $entry): string
    {
        if (is_string($entry['name'] ?? null)) {
            return $entry['name'];
        }

        $at = strrpos($path, 'node_modules/');

        return $at === false ? $path : substr($path, $at + strlen('node_modules/'));
    }

    /**
     * A lock's name and its packages, typed.
     *
     * @return array{name: string, packages: array<string, array<string, mixed>>}
     *
     * @throws JsonException when the text is not JSON
     */
    private static function lock(string $text): array
    {
        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $decoded = is_array($decoded) ? $decoded : [];
        $packages = [];

        foreach (is_array($decoded['packages'] ?? null) ? $decoded['packages'] : [] as $path => $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $packages[(string) $path] = $entry;
            }
        }

        return ['name' => is_string($decoded['name'] ?? null) ? $decoded['name'] : '', 'packages' => $packages];
    }

    /**
     * An age in words a person reads at a glance.
     */
    private static function span(int $seconds): string
    {
        if ($seconds < 0) {
            return 'in the future';
        }

        if ($seconds < 86400) {
            return intdiv($seconds, 3600).' hours';
        }

        $days = intdiv($seconds, 86400);

        return $days === 1 ? '1 day' : "{$days} days";
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
    [$base, $head] = [$argv[1] ?? '', $argv[2] ?? 'HEAD'];

    if ($base === '' || trim($base, '0') === '') {
        fwrite(STDOUT, "::error::lock-age needs the base revision to compare with\n");
        exit(1);
    }

    $documents = [];
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => "Accept: application/json\r\nUser-Agent: docup-lock-age\r\n",
        'timeout' => 30,
        'ignore_errors' => false,
    ]]);
    $failed = false;

    foreach (LockAge::LOCKS as $lock) {
        $headLock = gate_scope_read($head, $lock['lock']);

        if ($headLock === null) {
            fwrite(STDOUT, "::error::{$head} has no {$lock['lock']}\n");
            $failed = true;

            continue;
        }

        $days = max(LockAge::cooldown(gate_scope_read($base, $lock['npmrc'])), LockAge::cooldown(gate_scope_read($head, $lock['npmrc'])));

        if ($days < 1) {
            fwrite(STDOUT, "::error::neither revision's {$lock['npmrc']} sets min-release-age\n");
            $failed = true;

            continue;
        }

        try {
            $problems = LockAge::problems(
                gate_scope_read($base, $lock['lock']),
                $headLock,
                $days,
                static function (string $name, string $version) use (&$documents, $context): ?int {
                    $documents[$name] ??= (($body = @file_get_contents(LockAge::documentUrl($name), false, $context)) === false ? null : $body);

                    return $documents[$name] === null ? null : LockAge::publishedIn($documents[$name], $version);
                },
                time(),
                $lock['name'],
            );
        } catch (JsonException|InvalidArgumentException $unreadable) {
            fwrite(STDOUT, "::error::{$lock['lock']}: {$unreadable->getMessage()}\n");
            $failed = true;

            continue;
        }

        foreach ($problems as $problem) {
            fwrite(STDOUT, "::error::{$lock['lock']}: {$problem}\n");
            $failed = true;
        }
    }

    if ($failed) {
        exit(1);
    }

    echo '::notice::'.count($documents).' changed package(s) dated across '.count(LockAge::LOCKS)." locks; none younger than its cooldown\n";
}
