<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rules\Password;

/**
 * The dashboard password policy: the one place the rules come from.
 *
 * 🛑 **A class rather than a line in a Fortify action, because the policy has
 * to be readable from three places that must not drift**: the validation rules
 * applied on registration, reset and change; the operator documentation that
 * ASVS 5.0.0 V6.1.1 and V6.1.2 require to exist; and the test that checks the
 * documentation against the code. A policy stated in two places is a policy
 * that is wrong in one of them.
 *
 * What it does, and the requirement each part answers:
 *
 * - **A 15-character minimum** (V6.2.1). The standard's floor is 8 and its
 *   recommendation is 15, and length is the only lever that buys real entropy
 *   without pushing people towards `P@ssw0rd!`.
 * - **No composition rules at all** (V6.2.5). No upper case, no digit, no
 *   symbol requirement - those reduce the search space an attacker must cover
 *   and they are why `Password1!` is the most common corporate password.
 * - **At least 64 characters accepted** (V6.2.9); the ceiling is 256, which
 *   exists so a megabyte POST cannot turn one Argon2id hash into a denial of
 *   service, not to constrain anybody's passphrase.
 * - **A context-specific denylist** (V6.1.2, V6.2.11), built from the things
 *   an attacker targeting THIS installation would try first: the product name,
 *   the installation's own hostname, every organisation name on it, and the
 *   user's own name and email local part.
 * - **A common-password check** (V6.2.4, V6.2.12) against a list shipped with
 *   the product, so it works on an installation with no egress at all.
 *
 * 🛑 **What it deliberately does NOT do: call a third party by default.**
 * Laravel's `uncompromised()` rule queries the Pwned Passwords range API. It
 * is a good control and it is off unless an operator turns it on, for two
 * reasons stated here rather than discovered later. A self-hosted
 * documentation portal is routinely installed somewhere with no outbound
 * internet, where the rule would fail every password change; and Laravel's
 * implementation fails **open** on a network error, so an installation that
 * believed it had the control would silently not have it. An operator who
 * wants it sets `DOCUP_PASSWORD_BREACH_CHECK=true` and gets both the control
 * and the dependency, knowingly.
 */
final class PasswordPolicy
{
    /**
     * 🛑 15, not 8.
     *
     * V6.2.1 permits 8 and recommends 15. The reason to take the
     * recommendation is V6.2.4: it asks for a check against the top 3000
     * passwords **that match the policy**, and at fifteen characters almost
     * none of them do - the length floor does most of that requirement's work
     * before the list is consulted.
     */
    public const int MINIMUM_LENGTH = 15;

    /**
     * The ceiling, which exists for Argon2id's sake and not for the user's.
     *
     * Hashing cost is roughly constant in input length, but accepting an
     * unbounded body and feeding it to a deliberately expensive KDF is a cheap
     * way to spend a worker. 256 is far above V6.2.9's 64-character floor.
     */
    public const int MAXIMUM_LENGTH = 256;

    /**
     * Words a password may not contain, before the installation's own are added.
     *
     * 🛑 V6.1.2 wants this list DOCUMENTED, which is why it is a constant and
     * not an inline array: `docs/operator/docs/authentication.md` lists it and
     * a test compares the two, so the documentation cannot quietly fall behind
     * the code.
     */
    public const array CONTEXT_WORDS = [
        'docup',
        'documentation',
        'readthedocs',
        'docs',
        'portal',
    ];

    /**
     * How long the organisation-name part of the denylist is cached.
     *
     * The list is consulted on a password change - rare - and built from a
     * table that changes rarely. A minute is enough to keep a reset flow from
     * querying twice while being far too short for a renamed organisation to
     * matter.
     */
    private const int CONTEXT_CACHE_SECONDS = 60;

    /**
     * The validation rules, for Fortify's registration, reset and change actions.
     *
     * @param  User|null  $user  the account whose password is being set, when
     *                           known; its name and email join the denylist
     * @return list<Rule|ValidationRule|array<mixed>|string>
     */
    public static function rules(?User $user = null): array
    {
        $password = Password::min(self::MINIMUM_LENGTH)
            ->max(self::MAXIMUM_LENGTH);

        /*
         * 🛑 Opt-in, and the reason is in the class docblock: the rule is an
         * outbound request that fails open.
         */
        if ((bool) config('docup.auth.password.breach_check', false) === true) {
            $password = $password->uncompromised();
        }

        return [
            'required',
            'string',
            $password,
            new NotAContextWord(self::denylist($user)),
            new NotACommonPassword,
            'confirmed',
        ];
    }

    /**
     * Every word this installation's passwords may not contain.
     *
     * @return list<string> lower-cased, de-duplicated, each at least 4
     *                      characters - a shorter one would match almost any
     *                      passphrase and the rule would stop being usable
     */
    public static function denylist(?User $user = null): array
    {
        $words = self::CONTEXT_WORDS;

        /*
         * The installation's own hostname, split on its separators: an
         * attacker guessing at `docs.acme.example` tries `acme` long before
         * they try the whole string.
         */
        $url = config('app.url');

        $host = is_string($url)
            ? (string) parse_url($url, PHP_URL_HOST)
            : '';

        foreach (preg_split('/[.\-_]/', $host) ?: [] as $label) {
            $words[] = $label;
        }

        foreach (self::organisationWords() as $word) {
            $words[] = $word;
        }

        if ($user instanceof User) {
            $words[] = $user->name;
            $words[] = (string) strtok($user->email, '@');
        }

        $words = array_map(
            static fn (string $word): string => mb_strtolower(trim($word)),
            $words,
        );

        return array_values(array_unique(array_filter(
            $words,
            static fn (string $word): bool => mb_strlen($word) >= 4,
        )));
    }

    /**
     * Every organisation name and slug on this installation, as denylist words.
     *
     * 🛑 `withoutGlobalScopes()`, because the policy is the installation's and
     * not the current actor's: a password that contains ANOTHER organisation's
     * name is just as guessable, and the request setting the password may have
     * no organisation context at all - a password reset arrives
     * unauthenticated.
     *
     * @return list<string>
     */
    private static function organisationWords(): array
    {
        /** @var list<string> */
        return Cache::remember(
            'auth:password:context-words',
            self::CONTEXT_CACHE_SECONDS,
            static function (): array {
                $words = [];

                /** @var list<array{name: string, slug: string}> $rows */
                $rows = Organisation::query()
                    ->withoutGlobalScopes()
                    ->get(['name', 'slug'])
                    ->map(static fn (Organisation $organisation): array => [
                        'name' => $organisation->name,
                        'slug' => $organisation->slug,
                    ])
                    ->all();

                foreach ($rows as $row) {
                    $words[] = $row['name'];
                    $words[] = $row['slug'];

                    /*
                     * A multi-word name is also its words: "Acme Platform
                     * Engineering" should block `acme` as well as the whole
                     * phrase, because `acmeacmeacme` is the password somebody
                     * actually chooses.
                     */
                    foreach (preg_split('/[\s.\-_]+/', $row['name']) ?: [] as $part) {
                        $words[] = $part;
                    }
                }

                return array_values(array_filter($words, static fn (string $word): bool => $word !== ''));
            },
        );
    }
}
