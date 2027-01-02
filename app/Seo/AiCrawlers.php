<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo;

use Illuminate\Validation\Rule;
use Symfony\Component\Yaml\Yaml;

/**
 * §8.24.17's AI crawler and text-and-data-mining controls: which kinds of AI
 * user agent a project asks to stay away, and the list of agents in each kind.
 *
 * > "A project administrator MUST be able to allow or refuse, separately,
 * > crawlers that collect for model training, AI search crawlers, and agents
 * > fetching on a person's request. The generated `robots.txt` (§8.11.6)
 * > carries a group for each known user agent, from a list DocUp ships and
 * > updates with its releases. Refusing training also sends
 * > `tdm-reservation: 1` on the project's public responses and publishes
 * > `/.well-known/tdmrep.json` (W3C TDMRep) on its canonical mount."
 *
 * 🛑 Everything here is a request. `robots.txt` and TDMRep are honoured by
 * the crawlers that choose to honour them and by nobody else; a project that
 * must not be read by an AI company is a project whose access policy (§12)
 * refuses it. The dashboard says so beside the control.
 *
 * Pure: the project's three choices come in as strings, so the routing
 * snapshot can carry the answer without a query (§8.9.1) and the generator
 * and the dashboard reach the same one.
 */
final class AiCrawlers
{
    /** §8.24.17's three kinds, and the `projects` column that holds each. */
    public const array KINDS = [
        'training' => 'ai_training_crawlers',
        'search' => 'ai_search_crawlers',
        'user' => 'ai_user_agents',
    ];

    /** A project's choice for one kind. */
    public const array CHOICES = ['inherit', 'allow', 'refuse'];

    /** The list DocUp ships, relative to the application's base path. */
    public const string LIST = 'resources/ai-crawlers.yaml';

    /**
     * A robots.txt token: what an operator documents, and nothing that could
     * end the line it is written on.
     */
    private const string TOKEN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    /** @var array{reviewed: string, agents: list<array{token: string, category: string, operator: string, source: string}>}|null */
    private static ?array $list = null;

    /**
     * The rules for a change: any of the three kinds, each one of
     * {@see self::CHOICES}. A static method so the API's OpenAPI document can
     * declare the same fields the update validates (RM-831).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        $rules = [];

        foreach (array_keys(self::KINDS) as $kind) {
            $rules[$kind] = ['sometimes', 'string', Rule::in(self::CHOICES)];
        }

        return $rules;
    }

    /**
     * The shipped list, parsed once per process.
     *
     * 🛑 A malformed entry is a DocUp bug, not an author's, so it throws
     * rather than being skipped: a list that silently lost an entry would
     * stop refusing that crawler on every installation, and nobody would see
     * why.
     *
     * @return array{reviewed: string, agents: list<array{token: string, category: string, operator: string, source: string}>}
     *
     * @throws \UnexpectedValueException when the shipped file is malformed
     */
    public static function list(): array
    {
        if (self::$list !== null) {
            return self::$list;
        }

        $parsed = Yaml::parseFile(base_path(self::LIST));

        if (! is_array($parsed) || ! is_string($parsed['reviewed'] ?? null) || ! is_array($parsed['agents'] ?? null)) {
            throw new \UnexpectedValueException(self::LIST.' must hold a reviewed date and a list of agents.');
        }

        $agents = [];

        foreach ($parsed['agents'] as $entry) {
            $token = is_array($entry) ? ($entry['token'] ?? null) : null;
            $category = is_array($entry) ? ($entry['category'] ?? null) : null;

            if (! is_string($token) || preg_match(self::TOKEN, $token) !== 1 || ! is_string($category) || ! isset(self::KINDS[$category])) {
                throw new \UnexpectedValueException(self::LIST.' has an entry with no valid token or category.');
            }

            $agents[] = [
                'token' => $token,
                'category' => $category,
                'operator' => is_string($entry['operator'] ?? null) ? $entry['operator'] : '',
                'source' => is_string($entry['source'] ?? null) ? $entry['source'] : '',
            ];
        }

        return self::$list = ['reviewed' => $parsed['reviewed'], 'agents' => $agents];
    }

    /**
     * The installation's default for one kind: `refuse`, or `allow` for
     * anything else, since the shipped default is allow.
     */
    public static function installationDefault(string $kind): string
    {
        return config('docup.ai_crawlers.'.$kind) === 'refuse' ? 'refuse' : 'allow';
    }

    /**
     * What one kind is, after `inherit` takes the installation's default.
     *
     * @return 'allow'|'refuse'
     */
    public static function effective(string $kind, string $choice): string
    {
        return match ($choice) {
            'refuse' => 'refuse',
            'allow' => 'allow',
            default => self::installationDefault($kind) === 'refuse' ? 'refuse' : 'allow',
        };
    }

    /**
     * The tokens a project's robots.txt asks to stay away, in the list's
     * order.
     *
     * @param  array<string, string>  $choices  kind => the project's choice
     * @return list<string>
     */
    public static function refusedTokens(array $choices): array
    {
        $refused = [];

        foreach (self::list()['agents'] as $agent) {
            if (self::effective($agent['category'], $choices[$agent['category']] ?? 'inherit') === 'refuse') {
                $refused[] = $agent['token'];
            }
        }

        return array_values(array_unique($refused));
    }

    /**
     * Whether a project reserves text-and-data-mining rights (W3C TDMRep):
     * true exactly when training is refused.
     */
    public static function reservesTdm(string $trainingChoice): bool
    {
        return self::effective('training', $trainingChoice) === 'refuse';
    }

    /**
     * W3C TDMRep's `/.well-known/tdmrep.json`, from the locations that
     * reserve their rights. Each location is a path pattern on the host.
     *
     * @param  list<string>  $prefixes  the reserving mounts' path prefixes, `''` for the host root
     */
    public static function tdmRepJson(array $prefixes): string
    {
        $rules = [];

        foreach (array_values(array_unique($prefixes)) as $prefix) {
            $rules[] = ['location' => ($prefix === '' ? '' : '/'.trim($prefix, '/')).'/*', 'tdm-reservation' => 1];
        }

        return json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
    }
}
