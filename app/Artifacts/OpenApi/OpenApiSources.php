<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\RejectionCode;
use App\Config\ConfigRefused;
use App\Config\ConfigRejection;
use App\Config\YamlGate;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The files of one artifact's `openapi/` directory, parsed once each and only
 * when something reads them.
 *
 * 🛑 §8.23.2: "Documents MUST be parsed outside any sandbox, under hard caps
 * applied to the bytes before any parser runs". Every byte here came from an
 * archive the ingestor has already validated — names, entry kinds, sizes —
 * so the paths are trusted and the contents are not. The caps run first: the
 * size, then {@see YamlGate}'s single scan for aliases, document separators
 * and depth, and only then a parser.
 *
 * 🛑 Nothing here can reach the network or the filesystem. A document is
 * bytes the ingestor read out of the archive, and a `$ref` can only name
 * another key of {@see self::$files}; that is what makes "ingest MUST make no
 * network request" true by construction, and the architecture test proves no
 * client is reachable from this namespace.
 */
final class OpenApiSources
{
    /**
     * Symfony's flags, each for a reason.
     *
     * - `PARSE_OBJECT_FOR_MAP`: a mapping becomes a `stdClass`, so `{}` stays
     *   an object and a map keyed `0`, `1` is not mistaken for a list.
     * - `PARSE_DATETIME`: an unquoted date is otherwise silently turned into a
     *   Unix timestamp, which would change an author's `example: 2026-01-01`
     *   into a number. It comes back as a date string instead.
     * - `PARSE_EXCEPTION_ON_INVALID_TYPE`: a PHP object or constant tag is a
     *   refusal, never a value. Custom tags stay off, so `!foo` is refused.
     */
    private const int YAML_FLAGS = Yaml::PARSE_OBJECT_FOR_MAP
        | Yaml::PARSE_EXCEPTION_ON_ALIAS
        | Yaml::PARSE_DATETIME
        | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE;

    /** @var array<string, mixed> path => parsed tree */
    private array $parsed = [];

    /**
     * @param  array<string, string>  $files  path relative to `openapi/` => bytes
     * @param  MemoryBudget|null  $budget  the memory the parse may use; unchecked when null
     */
    public function __construct(
        private readonly array $files,
        private readonly OpenApiCaps $caps = new OpenApiCaps,
        private readonly ?MemoryBudget $budget = null,
    ) {}

    /** Whether the artifact holds this file. */
    public function has(string $path): bool
    {
        return array_key_exists($path, $this->files);
    }

    /**
     * The documents directly under `openapi/`, by name, sorted: the files
     * that are references rather than `$ref` targets (§8.23.1).
     *
     * @return array<int|string, string> name => path relative to `openapi/`; PHP makes a digit-only name an integer key
     */
    public function references(): array
    {
        $references = [];

        foreach (array_keys($this->files) as $path) {
            if (! str_contains($path, '/')) {
                $references[(string) preg_replace('/\.(json|ya?ml)$/', '', $path)] = $path;
            }
        }

        ksort($references, SORT_STRING);

        return $references;
    }

    /**
     * The file's decoded contents.
     *
     * @throws IngestRejected when the file is past a cap or cannot be parsed
     */
    public function tree(string $path): mixed
    {
        if (! array_key_exists($path, $this->parsed)) {
            $this->parsed[$path] = $this->parse($path, $this->files[$path] ?? '');
        }

        return $this->parsed[$path];
    }

    /** @throws IngestRejected */
    private function parse(string $path, string $bytes): mixed
    {
        $entry = 'openapi/'.$path;

        // Checked from the archive's declared size already; again here, on the
        // bytes, because this class may be handed bytes by another caller.
        if (strlen($bytes) > $this->caps->fileBytes) {
            throw IngestRejected::because(
                RejectionCode::OpenApiFileTooLarge,
                $entry,
                strlen($bytes).' bytes, cap is '.$this->caps->fileBytes,
            );
        }

        if (! mb_check_encoding($bytes, 'UTF-8')) {
            throw IngestRejected::because(RejectionCode::OpenApiUnparseable, $entry, 'the file is not UTF-8');
        }

        // A byte-order mark is legal in both formats and meaningless to both parsers.
        if (str_starts_with($bytes, "\u{FEFF}")) {
            $bytes = substr($bytes, 3);
        }

        $json = str_ends_with(strtolower($path), '.json');

        // 🛑 Before the parser, as every cap is: a parse that would exhaust
        // the worker's memory is refused, never attempted.
        $this->budget?->admit($entry, strlen($bytes), yaml: ! $json, contents: $bytes);

        return $json ? $this->parseJson($entry, $bytes) : $this->parseYaml($entry, $bytes);
    }

    /** @throws IngestRejected */
    private function parseJson(string $entry, string $bytes): mixed
    {
        try {
            // json_decode() counts the scalar as a level: depth N of nesting
            // needs N + 1, measured on PHP 8.5.
            return json_decode($bytes, false, max(1, $this->caps->depth) + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            if ($exception->getCode() === JSON_ERROR_DEPTH) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiTooDeep,
                    $entry,
                    'limit '.$this->caps->depth,
                );
            }

            throw IngestRejected::because(RejectionCode::OpenApiUnparseable, $entry, $exception->getMessage());
        }
    }

    /** @throws IngestRejected */
    private function parseYaml(string $entry, string $bytes): mixed
    {
        try {
            YamlGate::admitWithin($bytes, $this->caps->fileBytes, $this->caps->depth);
        } catch (ConfigRefused $refused) {
            throw IngestRejected::because(self::translate($refused->rejection), $entry, $refused->detail);
        }

        try {
            return self::dates(Yaml::parse(self::quoteTimestamps($bytes), self::YAML_FLAGS));
        } catch (ParseException $exception) {
            // 🛑 §8.23.2: an alias is refused by the parser, before it is expanded (RM-594).
            if (str_contains($exception->getMessage(), 'Aliases are disabled')) {
                throw IngestRejected::because(self::translate(ConfigRejection::AliasesForbidden), $entry, 'line '.$exception->getParsedLine());
            }

            throw IngestRejected::because(RejectionCode::OpenApiUnparseable, $entry, $exception->getMessage());
        }
    }

    /** §8.4.9's identifiers, as §8.23.2's. */
    private static function translate(ConfigRejection $rejection): RejectionCode
    {
        return match ($rejection) {
            ConfigRejection::TooLarge => RejectionCode::OpenApiFileTooLarge,
            ConfigRejection::AliasesForbidden => RejectionCode::OpenApiYamlAlias,
            ConfigRejection::TooDeep => RejectionCode::OpenApiTooDeep,
            ConfigRejection::MultipleDocuments => RejectionCode::OpenApiMultipleDocuments,
            default => RejectionCode::OpenApiUnparseable,
        };
    }

    /**
     * An unquoted timestamp, quoted, so it is read as the text the author wrote.
     *
     * Parsed as a date, `2020-01-01T00:00:00Z` came back as `2020-01-01`, a
     * fraction of a second was dropped and `0000-00-00` became `-0001-11-30`,
     * so an example a reader copied was one the API refused (RM-790, B11-19).
     *
     * Line by line: a plain value of a block mapping or sequence, or one
     * between a flow collection's delimiters, that is wholly a timestamp by
     * Symfony's own pattern. The lines of a block scalar (`|`, `>`) are text
     * and are never touched. A timestamp in a form this misses, such as a
     * flow collection over several lines, is still read by
     * {@see self::dates()}.
     */
    private static function quoteTimestamps(string $yaml): string
    {
        $timestamp = '[0-9]{4}-[0-9][0-9]?-[0-9][0-9]?(?:(?:[Tt]|[ \t]+)[0-9][0-9]?:[0-9]{2}:[0-9]{2}(?:\.[0-9]*)?(?:[ \t]*(?:Z|[-+][0-9][0-9]?(?::[0-9]{2})?))?)?';
        $parts = preg_split('/(\r\n|\n|\r)/', $yaml, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return $yaml;
        }

        $key = '(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^ #\'"{}\[\],&*!|>%@`-][^#]*?|-[^ #][^#]*?) *: +';

        // The column a block scalar's lines must be indented past.
        $block = null;

        foreach ($parts as $index => $line) {
            if ($index % 2 === 1) {
                continue;
            }

            $indent = strlen($line) - strlen(ltrim($line, ' '));

            if ($block !== null) {
                if (trim($line) === '' || $indent > $block) {
                    continue;
                }

                $block = null;
            }

            if (preg_match('/^( *(?:- +)*)('.$key.')?(.*)$/', $line, $match) !== 1) {
                continue;
            }

            [, $lead, $named, $value] = $match;

            if (preg_match('/^[|>][0-9+-]*(?: +#.*)?$/', $value) === 1) {
                $block = $named === '' ? $indent : strlen($lead);

                continue;
            }

            // A line with neither a key nor a dash may continue a plain
            // scalar over several lines, whose text quoting would change.
            if ($named === '' && ! str_contains($lead, '-')) {
                continue;
            }

            if (preg_match('/^('.$timestamp.')(\s*(?: #.*)?)$/', $value, $plain) === 1) {
                $parts[$index] = $lead.$named."'".$plain[1]."'".$plain[2];

                continue;
            }

            if (str_starts_with($value, '{') || str_starts_with($value, '[')) {
                $parts[$index] = $lead.$named.(string) preg_replace_callback(
                    '/("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\')|([\[{,]|: )([ \t]*)('.$timestamp.')(?=[ \t]*[,\]}])/',
                    static fn (array $flow): string => $flow[1] !== '' ? $flow[1] : $flow[2].$flow[3]."'".$flow[4]."'",
                    $value,
                );
            }
        }

        return implode('', $parts);
    }

    /**
     * Dates back to the strings an author wrote, near enough.
     *
     * A date with no time is written as one, so `2026-01-01` round-trips; a
     * timestamp comes back in RFC 3339 form. Recursion is bounded: the gate
     * has already held the document to the depth cap.
     */
    private static function dates(mixed $node): mixed
    {
        if ($node instanceof \DateTimeInterface) {
            return $node->format('H:i:s.u') === '00:00:00.000000' && $node->getOffset() === 0
                ? $node->format('Y-m-d')
                : $node->format(\DateTimeInterface::RFC3339);
        }

        if ($node instanceof \stdClass) {
            foreach (get_object_vars($node) as $key => $value) {
                $node->{$key} = self::dates($value);
            }

            return $node;
        }

        if (is_array($node)) {
            return array_map(self::dates(...), $node);
        }

        return $node;
    }
}
