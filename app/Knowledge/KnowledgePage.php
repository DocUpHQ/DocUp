<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

/**
 * One page's knowledge Markdown, as {@see KnowledgePages} read it (§8.24.6).
 */
final readonly class KnowledgePage
{
    /**
     * @param  string  $markdown  the page's sections, in document order
     * @param  int  $generation  the build generation read
     * @param  int  $extractorVersion  the extractor that wrote it
     */
    public function __construct(
        public string $markdown,
        public int $generation,
        public int $extractorVersion,
    ) {}
}
