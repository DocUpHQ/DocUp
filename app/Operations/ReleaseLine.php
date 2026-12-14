<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * A release on the §15.3 version line, and the rule for jumping between two.
 *
 * §15.3 asks for "schema semver" and "supported jumps (any 1.x → 1.y with a
 * stated maximum skip)". This is where the skip is stated, because a maximum
 * that lives in prose is a maximum nothing enforces.
 *
 * 🛑 **The skip is two minors, and the number is not arbitrary.** §8.1.11
 * gives the three public contracts a two-minor deprecation policy, and the
 * schema is held to the same window by {@see ContractLedger}: a column is
 * announced dead in one release and removed two minors later. An operator who
 * skips more than two minors can therefore cross a complete deprecate-then-
 * remove cycle without ever running the release that stopped writing the
 * column — so the contraction lands on data the expansion never prepared.
 * Allowing a longer jump would mean either widening the deprecation window
 * (and carrying dead columns for longer) or admitting that long jumps are
 * untested. This states which: they are refused.
 */
final readonly class ReleaseLine implements \Stringable
{
    /**
     * 🛑 The stated maximum skip of §15.3, in minor versions.
     *
     * Equal to {@see ContractLedger::DEPRECATION_MINORS} and that equality is
     * asserted, not coincidental. If the deprecation window widens, this widens
     * with it or the guarantee breaks silently.
     */
    public const int MAXIMUM_MINOR_SKIP = 2;

    /**
     * What the `RELEASE` file says between releases.
     *
     * Read as no stamp at all, so a development tree is refused by
     * `docup:upgrade` exactly as a tree with no file is. Not a `-dev` suffix:
     * {@see self::tryParse()} accepts any suffix by design, so `1.5.0-dev`
     * would upgrade as `1.5.0`.
     */
    public const string UNRELEASED = 'unreleased';

    /**
     * @param  int  $major  the major version
     * @param  int  $minor  the minor version
     * @param  int  $patch  the patch version
     */
    public function __construct(
        public int $major,
        public int $minor,
        public int $patch,
    ) {}

    /**
     * Parse a `MAJOR.MINOR.PATCH` release identifier.
     *
     * A pre-release or build suffix is accepted and discarded: `1.4.0-rc.1`
     * upgrades by the same rules as `1.4.0`, because the schema a release
     * carries does not become provisional just because its label does.
     *
     * @throws \InvalidArgumentException when the value is not a semver triple
     */
    public static function parse(string $value): self
    {
        $line = self::tryParse($value);

        if ($line === null) {
            throw new \InvalidArgumentException('not a MAJOR.MINOR.PATCH release identifier: '.$value);
        }

        return $line;
    }

    /** Parse, or null when the value is not a semver triple. */
    public static function tryParse(string $value): ?self
    {
        if (preg_match('/^v?(\d+)\.(\d+)\.(\d+)(?:[-+].*)?$/', trim($value), $found) !== 1) {
            return null;
        }

        return new self((int) $found[1], (int) $found[2], (int) $found[3]);
    }

    /**
     * The release this code was built as, or null when nothing stamped it.
     *
     * 🛑 Null is a real answer and callers must handle it. An unstamped tree
     * is a development checkout, and inventing a version for it would make the
     * jump rule below compare a recorded release against a number this code
     * made up.
     */
    public static function current(): ?self
    {
        $stamped = config('docup.release');

        return is_string($stamped) && $stamped !== '' ? self::tryParse($stamped) : null;
    }

    /**
     * The release identifier a tree carries, read from its `RELEASE` file.
     *
     * 🛑 The tree, not the environment (RM-261). DocUp publishes no image:
     * `docker compose` builds the operator's own checkout (§11), so the only
     * thing that arrives with a release's migrations is the tree itself. A
     * value in `.env` is a second copy that outlives the code it describes:
     * left there across an upgrade, it would stamp a new release's migrations
     * with the old release's number, and {@see ContractLedger} decides what a
     * release may remove from that number.
     *
     * The release workflow refuses a tag the file does not match, so a
     * checked-out tag carries its own number and nobody types it.
     *
     * @param  string  $path  the `RELEASE` file at the root of the tree
     * @return string|null the identifier as written, or null for a tree that
     *                     is not a release: the file is missing, empty, or
     *                     says {@see self::UNRELEASED}
     */
    public static function stampIn(string $path): ?string
    {
        $written = is_file($path) ? file_get_contents($path) : false;
        $stamp = $written === false ? '' : trim($written);

        return $stamp === '' || $stamp === self::UNRELEASED ? null : $stamp;
    }

    /** `major.minor.patch`. */
    public function __toString(): string
    {
        return $this->major.'.'.$this->minor.'.'.$this->patch;
    }

    /** The `MAJOR.MINOR` series this release belongs to. */
    public function series(): string
    {
        return $this->major.'.'.$this->minor;
    }

    /** Whether two releases are the same version. */
    public function equals(self $other): bool
    {
        return $this->major === $other->major
            && $this->minor === $other->minor
            && $this->patch === $other->patch;
    }

    /** Is this release strictly newer than the other? */
    public function isAfter(self $other): bool
    {
        return [$this->major, $this->minor, $this->patch] > [$other->major, $other->minor, $other->patch];
    }

    /**
     * How many minors separate this release from an earlier one on the same major.
     *
     * Meaningless across majors, so callers check {@see sameMajor()} first.
     */
    public function minorsAfter(self $earlier): int
    {
        return $this->minor - $earlier->minor;
    }

    /** Whether two releases share a major version. */
    public function sameMajor(self $other): bool
    {
        return $this->major === $other->major;
    }

    /**
     * Why an upgrade from `$from` to this release is not supported, or null.
     *
     * Returns the operator-facing sentence rather than a boolean, because every
     * refusal here is one an operator has to act on and "unsupported jump" with
     * no numbers in it is a sentence that sends them to the source.
     */
    public function refusalFrom(self $from): ?string
    {
        if ($this->equals($from)) {
            return null;
        }

        if (! $this->sameMajor($from)) {
            return 'a major upgrade ('.$from.' → '.$this.') is not a supported jump. '
                .'Major releases have their own upgrade path and their own notes; '
                .'read the release notes for '.$this->major.'.0 before going further.';
        }

        if ($from->isAfter($this)) {
            return 'this installation is already on '.$from.', which is newer than '.$this.'. '
                .'Migrations are forward-only (§15.3), so a downgrade is a restore from backup '
                .'and never an upgrade run backwards.';
        }

        $skip = $this->minorsAfter($from);

        if ($skip > self::MAXIMUM_MINOR_SKIP) {
            return 'jumping '.$skip.' minor versions ('.$from.' → '.$this.') exceeds the supported '
                .'maximum of '.self::MAXIMUM_MINOR_SKIP.'. Upgrade to '
                .$from->major.'.'.($from->minor + self::MAXIMUM_MINOR_SKIP).' first, then continue. '
                .'The limit is the two-minor deprecation window (§8.1.11): a longer jump can cross a '
                .'whole deprecate-then-remove cycle whose first half never ran here.';
        }

        return null;
    }

    /** Does this release accept an upgrade from `$from`? */
    public function permitsJumpFrom(self $from): bool
    {
        return $this->refusalFrom($from) === null;
    }
}
