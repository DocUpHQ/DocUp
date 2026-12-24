<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Unsafe;

use Illuminate\Container\Container;

/**
 * §20.4's unsafe modes, as declarations rather than as five scattered
 * `config('docup.unsafe.*')` reads.
 *
 * 🛑 §8.22.11: "All **installation-level** escape hatches MUST live in one
 * 'unsafe modes' registry with consistent naming, and each MUST declare: what
 * it disables, what it force-degrades, its audit event, its dashboard banner
 * and its `doctor` finding. The set is the five in §20.4."
 *
 * Four since RM-660 (§8.14.8 and §20.4 amended under §1.1):
 * `DOCUP_ALLOW_RAW_HTML_BRANDING` opened raw head HTML that no page rendered,
 * so it was withdrawn with the field.
 *
 * Each case carries all five. Before this enum existed the five flags were
 * declared in `config/docup.php` and the rest was implied: two of the five had
 * a dashboard banner, none had a `doctor` finding of its own (one aggregate
 * line named the config keys), and the audit event existed for one of them and
 * only at the moment it was exercised. A registry whose entries are
 * `(bool) config(...)` reads in eight different files is a list of variable
 * names, not a registry.
 *
 * ## 🛑 Why this enum is the sole reader, and not just a catalogue
 *
 * `env('DOCUP_ACKNOWLEDGE_UNSANDBOXED', false)` with `=no` in the `.env` gives
 * the STRING "no" — Laravel's `Env` casts `true`, `false`, `empty` and `null`
 * and passes everything else through — and `(bool) "no"` is **true**. An
 * operator writing the most natural possible "off" value would have opened a
 * documented code-execution hatch, in every page's `<head>`, and nothing would
 * have said so.
 *
 * So the parse lives here, once, and it is strict: {@see self::isOn()} treats
 * only an explicit affirmative as open, treats an unrecognised value as
 * CLOSED, and {@see self::isUnreadable()} makes that choice visible so
 * `doctor` can fail on it rather than leave the operator to discover it from
 * behaviour. Closed-on-nonsense is the only safe direction for a flag whose
 * entire purpose is to remove a control.
 *
 * §8.22.10's invariant — "no security control sits behind a flag that
 * defaults open" — is about the default. This is about the typo, which is the
 * same failure arriving by a different route.
 */
enum UnsafeMode: string
{
    case SingleOrigin = 'single_origin';
    case AcknowledgeUnsandboxed = 'acknowledge_unsandboxed';
    case AllowUnlistedAuthTypes = 'allow_unlisted_auth_types';
    case AllowUnverifiedBuildImages = 'allow_unverified_build_images';

    /**
     * Flags §20.4 once listed and a later release withdrew, with why.
     *
     * Named so that the guides and the corpus may still say what they were,
     * and an operator be told to delete the line, while
     * `UnsafeModesArchitectureTest` refuses any other undeclared flag and
     * checks that nothing reads these. A withdrawn flag does nothing.
     *
     * @var array<string, string>
     */
    public const array WITHDRAWN = [
        'DOCUP_ALLOW_RAW_HTML_BRANDING' => 'RM-660: opened installation raw head HTML that no page rendered (§8.14.8)',
    ];

    /** Values that open a hatch. Anything else does not. */
    private const array AFFIRMATIVE = ['1', 'true', 'yes', 'on', 'enabled'];

    /** Values that close one, and are not a mistake worth reporting. */
    private const array NEGATIVE = ['', '0', 'false', 'no', 'off', 'disabled'];

    /**
     * The registry as a table, for `docs/operator/docs/operations.md`.
     *
     * 🛑 Generated rather than written, because §8.22.11 requires the hatches
     * to be listed "in one place" and a hand-copied table is a second place
     * — one that goes stale silently and that an operator then reads when
     * deciding whether a flag is safe to set. `App\Docs\GeneratedBlocks`
     * carries the full argument.
     *
     * State is deliberately absent: this renders in CI, from a checkout, and
     * what some other installation has in its `.env` is not a fact about the
     * documentation. `docup:unsafe:report` answers that, per installation.
     */
    public static function toMarkdown(): string
    {
        $out = '| Flag | Disables / degrades | Audit event |
';
        $out .= '|---|---|---|
';

        foreach (self::cases() as $case) {
            $out .= '| `'.$case->variable().'`'
                .' | '.ucfirst(implode('; ', $case->disables()))
                .' | `'.$case->auditAction().'.{enabled,disabled}` |
';
        }

        return $out;
    }

    /** The environment variable §20.4 names. */
    public function variable(): string
    {
        return match ($this) {
            self::SingleOrigin => 'DOCUP_UNSAFE_SINGLE_ORIGIN',
            self::AcknowledgeUnsandboxed => 'DOCUP_ACKNOWLEDGE_UNSANDBOXED',
            self::AllowUnlistedAuthTypes => 'DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES',
            self::AllowUnverifiedBuildImages => 'DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES',
        };
    }

    /** Where the value is read from. */
    public function configKey(): string
    {
        return 'docup.unsafe.'.$this->value;
    }

    /**
     * What it disables or force-degrades — §20.4's second column, as the
     * separate statements it actually is.
     *
     * @return non-empty-list<string>
     */
    public function disables(): array
    {
        return match ($this) {
            self::SingleOrigin => [
                'forces every project public',
                'disables private sharing',
                'disables tenant CSS and tenant JS',
                'disables shared-origin mounts',
            ],
            self::AcknowledgeUnsandboxed => [
                'permits runc with open egress, which production boot otherwise refuses',
                'leaves repository code sharing this host kernel with an unrestricted network',
            ],
            self::AllowUnlistedAuthTypes => [
                'permits project-scope configuration of driver types outside the allowlist',
            ],
            /*
             * What it does, not what its name promises: an image not pinned
             * by digest runs whether or not this is set, and doctor warns
             * either way. The flag records that the operator accepts it
             * (RM-780, B37-8).
             */
            self::AllowUnverifiedBuildImages => [
                'acknowledges build images that are not pinned by digest, which run whether or not it is set',
            ],
        };
    }

    /**
     * 🛑 §8.22.11's dashboard banner: a SENTENCE, not a flag name.
     *
     * "DOCUP_ACKNOWLEDGE_UNSANDBOXED is set" tells a reader which variable
     * somebody typed. It does not tell them that the code in every repository
     * they have connected can reach anything this host can.
     */
    public function banner(): string
    {
        return match ($this) {
            self::SingleOrigin => 'This installation serves the dashboard and documentation from one '
                .'registrable domain. Every project is forced public and nothing that is not public is '
                .'served, private sharing is off, and tenant CSS, tenant JS and shared-origin mounts '
                .'are disabled.',
            self::AcknowledgeUnsandboxed => 'Builds on this installation are permitted to run without '
                .'a sandbox and with an unrestricted network. Code from every repository you connect '
                .'shares this host kernel.',
            self::AllowUnlistedAuthTypes => 'Project administrators may configure authentication '
                .'driver types outside the reviewed allowlist. A tenant can point an identity driver '
                .'at anything this host can reach.',
            self::AllowUnverifiedBuildImages => 'Builds may use container images that are not pinned '
                .'by digest, so what ran a build is not fixed by what the build recorded.',
        };
    }

    /**
     * The `doctor` finding's detail, which says what to do about it.
     *
     * Separate from {@see banner()} on purpose: the banner is read by whoever
     * is using the dashboard and says what is true of the installation; the
     * finding is read by whoever runs `docup:doctor` at a deploy and says what
     * the alternative is.
     */
    public function doctorDetail(): string
    {
        return match ($this) {
            self::SingleOrigin => 'set: every project is forced public and private sharing is off. '
                .'Separate the dashboard and documentation origins (§8.1.5) to restore them.',
            self::AcknowledgeUnsandboxed => 'set: builds may run under runc with open egress. Restore '
                .'the §8.5.9 allowlist (DOCUP_SANDBOX_EGRESS=allowlist) or move to gVisor '
                .'(DOCUP_BUILD_ISOLATION=gvisor) and unset this.',
            self::AllowUnlistedAuthTypes => 'set: a project administrator may configure a driver type '
                .'outside the §8.13 allowlist. Unset it and add the type to the allowlist instead, '
                .'where it is reviewed once rather than per tenant.',
            self::AllowUnverifiedBuildImages => 'set: build images need not be digest-pinned. Set '
                .'DOCUP_IMAGE_<NAME>_DIGEST for each image in config/builds.php and unset this '
                .'(§8.5.14).',
        };
    }

    /**
     * The audit action recorded when this mode's state changes.
     *
     * `.enabled` or `.disabled` is appended by {@see UnsafeModes::announce()},
     * which is why this returns the stem. Two actions per mode rather than one
     * carrying a state field, because `authz.break_glass.opened` and
     * `.closed` set the convention and a log is read by grepping it.
     */
    public function auditAction(): string
    {
        return 'unsafe_mode.'.$this->value;
    }

    /** The raw configured value, uninterpreted. */
    public function configured(): mixed
    {
        /*
         * No configuration repository means no framework: a pure unit test of
         * the access kernel, which builds an {@see \App\Access\AccessRequest}
         * without booting the application, and the request reads this flag
         * (A-01). Nothing is configured there, so every hatch reads
         * closed, the direction an unreadable value already fails in.
         */
        if (! Container::getInstance()->bound('config')) {
            return null;
        }

        return config($this->configKey());
    }

    /**
     * 🛑 Whether the hatch is open, parsed strictly.
     *
     * An unrecognised value is CLOSED. See the class docblock: the alternative
     * reading, `(bool) "no"`, is true.
     */
    public function isOn(): bool
    {
        $value = $this->configured();

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (! is_string($value)) {
            // null, array, object: not an affirmative.
            return false;
        }

        return in_array(strtolower(trim($value)), self::AFFIRMATIVE, true);
    }

    /**
     * Whether the configured value is neither a recognised yes nor a
     * recognised no — so `doctor` can say so rather than let the operator
     * find out from behaviour.
     */
    public function isUnreadable(): bool
    {
        $value = $this->configured();

        if ($value === null || is_bool($value) || is_int($value)) {
            return is_int($value) && $value !== 0 && $value !== 1;
        }

        if (! is_string($value)) {
            return true;
        }

        $normalised = strtolower(trim($value));

        return ! in_array($normalised, self::AFFIRMATIVE, true)
            && ! in_array($normalised, self::NEGATIVE, true);
    }
}
