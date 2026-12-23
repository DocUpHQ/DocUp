<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\RejectionCode;

/**
 * 🛑 The memory an OpenAPI ingest may use, so a document too large to read is
 * a refusal with an identifier and never a worker killed for exhausting
 * PHP's limit.
 *
 * **Measured, 2026-12-20, PHP 8.5**, on generated documents of 25,000 and
 * 33,000 operations. A parsed document is far larger than its bytes: a
 * 16 MiB YAML document took 253 MiB above what was already in use, peak, in
 * 5.5 s, and a 15.9 MiB JSON one 248 MiB in 0.5 s. PHP's `memory_limit` in
 * DocUp's image is the default 128 MiB, kept low on purpose (see
 * `deploy/Dockerfile`), so a document at §8.23.2's 16 MiB cap could not be
 * read under it at all; with this budget both were, and the limit was back
 * at 128 MiB afterwards.
 *
 * So the OpenAPI ingest, and nothing else, runs with PHP's limit raised to
 * this budget ({@see self::within()}), and each file is admitted only when
 * the memory already in use plus its measured cost fits
 * ({@see self::admit()}). The default fits one document at the cap with room
 * to spare; an operator on a small host lowers it and gets refusals sooner,
 * one on a large host raises it.
 */
final readonly class MemoryBudget
{
    /** Fits a 16 MiB YAML document, measured at 253 MiB, beside the application's own memory. */
    public const int DEFAULT_BYTES = 384 * 1024 * 1024;

    /** Below this the application itself does not fit. */
    public const int FLOOR_BYTES = 64 * 1024 * 1024;

    /**
     * Peak bytes of memory per byte of YAML: 253 MiB for 16 MiB, rounded up.
     *
     * Covers the gate's scan, the parse, the bundle and its JSON.
     */
    public const int YAML_FACTOR = 17;

    /** Peak bytes per byte of JSON: 248 MiB for 15.9 MiB, rounded up. */
    public const int JSON_FACTOR = 16;

    /**
     * 🛑 Peak bytes per structural token, for a document of tiny objects
     * (RM-549). The factors above were measured on ordinary documents, whose
     * bytes are mostly text; 16 MiB of `{"a":1}` takes 946 MiB once decoded,
     * 59 bytes per byte, which is about 150 per `{`, `:` and `,`. Admitted
     * on the byte factor, it reached PHP's limit inside `json_decode()`, a
     * fatal error that ended the worker and left the build running.
     */
    public const int NODE_COST = 160;

    /** @param  int  $bytes  the most memory, in bytes, the OpenAPI ingest may use */
    public function __construct(public int $bytes = self::DEFAULT_BYTES) {}

    /** `DOCUP_OPENAPI_MEMORY_MB`, never below {@see self::FLOOR_BYTES}. */
    public static function fromConfig(): self
    {
        $megabytes = config('artifacts.openapi.memory_mb');

        return new self(is_numeric($megabytes)
            ? max(self::FLOOR_BYTES, (int) $megabytes * 1024 * 1024)
            : self::DEFAULT_BYTES);
    }

    /**
     * Refuse a file whose parse would not fit.
     *
     * @param  string  $entry  the file, for the refusal
     * @param  int  $bytes  its size
     * @param  bool  $yaml  whether it is YAML, which costs more to parse than JSON
     * @param  string|null  $contents  its bytes, when the caller has them: then
     *                                 its structure is counted as well (RM-549)
     *
     * @throws IngestRejected
     */
    public function admit(string $entry, int $bytes, bool $yaml, ?string $contents = null): void
    {
        $cost = $bytes * ($yaml ? self::YAML_FACTOR : self::JSON_FACTOR);

        if ($contents !== null) {
            $cost = max($cost, $bytes + self::nodes($contents, $yaml) * self::NODE_COST);
        }
        $need = memory_get_usage() + $cost;

        /*
         * Garbage is not memory in use. PHP collects reference cycles only
         * when enough of them have gathered, so a worker that has run many
         * jobs can hold twice what it needs, and a file that fits would be
         * refused for it. Collected only when it would change the answer:
         * the common case costs nothing.
         */
        if ($need > $this->bytes) {
            gc_collect_cycles();
            $need = memory_get_usage() + $cost;
        }

        if ($need > $this->bytes) {
            throw IngestRejected::because(
                RejectionCode::OpenApiMemoryExceeded,
                $entry,
                sprintf(
                    'reading it needs about %d MiB, and this installation allows %d MiB (DOCUP_OPENAPI_MEMORY_MB)',
                    intdiv($need, 1024 * 1024) + 1,
                    intdiv($this->bytes, 1024 * 1024),
                ),
            );
        }
    }

    /**
     * An upper bound on the nodes a parse will build: the structural tokens,
     * outside JSON's strings. YAML's strings are counted too, which can only
     * overestimate, and its block lists are counted by their dashes.
     */
    private static function nodes(string $contents, bool $yaml): int
    {
        if (! $yaml) {
            $contents = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*+"/s', '""', $contents);
        }

        $nodes = substr_count($contents, '{') + substr_count($contents, '[')
            + substr_count($contents, ',') + substr_count($contents, ':');

        return $yaml ? $nodes + substr_count($contents, "\n-") + substr_count($contents, "\n -") : $nodes;
    }

    /**
     * Run the OpenAPI ingest with PHP's limit at least this budget, and put
     * the limit back afterwards.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function within(callable $work): mixed
    {
        $previous = (string) ini_get('memory_limit');
        $current = self::bytesOf($previous);

        if ($current !== -1 && $current < $this->bytes) {
            ini_set('memory_limit', (string) $this->bytes);
        }

        try {
            return $work();
        } finally {
            /*
             * Back to the image's limit, so the rest of the request or job is
             * held to it. The trees are garbage by now; if the process still
             * holds more than the old limit, PHP keeps the raised one rather
             * than fail, and the next request starts at the configured value.
             */
            gc_collect_cycles();
            gc_mem_caches();

            // PHP refuses a limit below what it has allocated, which is the
            // real figure, not the used one: measured, 300 MiB allocated
            // while 40 MiB was in use.
            if (self::bytesOf((string) ini_get('memory_limit')) !== $current && memory_get_usage(true) < $current) {
                ini_set('memory_limit', $previous);
            }
        }
    }

    /** A `memory_limit` value in bytes; -1 is no limit. */
    private static function bytesOf(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
