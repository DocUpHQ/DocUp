<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use Pest\Arch\Factories\ObjectDescriptionFactory;
use PhpParser\ErrorHandler;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PHPUnit\Architecture\Services\ServiceContainer;

/**
 * One syntax tree for each source file, however many times the architecture
 * plugin asks for it.
 *
 * pest-plugin-arch caches by the namespace a rule names and by whether PHP's
 * own functions count as uses, and parses every file again for each. The
 * Laravel preset asks for `App` both ways, so it held two whole copies of
 * the source, and the source grew until that was more than phpunit.xml's
 * memory_limit. phpunit.xml says to answer that by holding less, never by
 * raising the limit.
 *
 * The rules read the same trees either way: a file's tree depends on nothing
 * but its text, and the plugin's name resolver leaves a tree it has already
 * resolved as it is.
 */
final class SharedSyntaxTrees implements Parser
{
    /** @var array<string, list<Stmt>|null> by the text's hash */
    private array $trees = [];

    /** @param  Parser  $parser  the plugin's own, which does the parsing */
    public function __construct(private readonly Parser $parser) {}

    /** Put one in front of the plugin's parser, unless there is one already. */
    public static function install(): void
    {
        // The plugin makes its parser when it first describes a file, and would replace one made earlier.
        ObjectDescriptionFactory::make(__FILE__);

        if (! ServiceContainer::$parser instanceof self) {
            ServiceContainer::$parser = new self(ServiceContainer::$parser);
        }
    }

    /** Let every tree go. The plugin's own cache has to be released as well. */
    public static function release(): void
    {
        if (isset(ServiceContainer::$parser) && ServiceContainer::$parser instanceof self) {
            ServiceContainer::$parser->trees = [];
        }
    }

    /** @return list<Stmt>|null */
    public function parse(string $code, ?ErrorHandler $errorHandler = null): ?array
    {
        $key = hash('xxh128', $code);

        if (! array_key_exists($key, $this->trees)) {
            $tree = $this->parser->parse($code, $errorHandler);
            $this->trees[$key] = $tree === null ? null : array_values($tree);
        }

        return $this->trees[$key];
    }

    /** {@inheritDoc} */
    public function getTokens(): array
    {
        return $this->parser->getTokens();
    }
}
