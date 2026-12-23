<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use App\Access\AccessRequest;
use App\Access\ComponentCeiling;
use App\Access\PublicReadability;
use App\Access\ReaderGate;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.7.7's ceiling is a required input of the access kernel (B-02).
 *
 * > "The kernel cannot be called without a component ceiling: the argument is
 * > non-nullable, and Larastan level 9 rejects a call that omits it."
 * > — §17, Phase 40's exit criteria
 *
 * A ceiling of `?AccessLevel $componentMinAccess = null`, with the kernel
 * skipping the conjunct on null, makes null mean both "no component answers
 * this path" and "this caller never passed it", and the second is invisible.
 * That is how the conjunct stayed dead (§18.23), and how the policy simulator
 * came to ignore it.
 *
 * PHP and Larastan now refuse a call that omits it. These tests pin the shape
 * that makes them refuse, and make the one remaining way to say "no ceiling",
 * {@see ComponentCeiling::none()}, a decision a reviewer has to approve.
 */
final class ComponentCeilingArchitectureTest extends TestCase
{
    /**
     * Every entry point that hands a request to the kernel.
     *
     * @var list<array{0: class-string, 1: string}>
     */
    private const array ENTRY_POINTS = [
        [AccessRequest::class, '__construct'],
        [ReaderGate::class, 'authorise'],
        [ReaderGate::class, 'simulate'],
        [ReaderGate::class, 'anonymousMayRead'],
        [PublicReadability::class, 'anonymousMayRead'],
        [PublicReadability::class, 'decide'],
    ];

    /**
     * 🛑 The files allowed to say "no component", each with its reason.
     *
     * An exact list, so a new caller that reaches for `none()` fails here until
     * somebody adds it with a reason, and a caller that stops needing it has
     * to come off the list.
     *
     * @var array<string, string>
     */
    private const array MAY_SAY_NONE = [
        'app/Serving/ManifestReader.php' => 'no published manifest, or no mount matches the path: there is no component to consult',
        'app/Search/SearchScopes.php' => 'the stale-generation refusal, which the kernel makes before any of the five conjuncts',
        'app/Access/DecisionTable.php' => 'no component is one value of the decision table\'s component axis, beside the four levels',
        'app/Portability/StaticExporter.php' => 'a version with no published file: there is no component to consult, and nothing to write',
    ];

    /**
     * 🛑 The batch entry points §8.12.9's derived surfaces decide their links
     * through (C-02).
     *
     * A sitemap, a search answer or a navigation tree lists pages from more
     * than one component, so it cannot pass one ceiling: it passes the
     * question, a closure from a path to that path's ceiling, and the gate asks
     * it of every link. The closure is as required as the ceiling it answers,
     * for B-02's reason.
     *
     * @var list<array{0: class-string, 1: string}>
     */
    private const array BATCH_ENTRY_POINTS = [
        [ReaderGate::class, 'mayReadEach'],
        [ReaderGate::class, 'anonymousMayReadEach'],
        [PublicReadability::class, 'anonymousMayReadEach'],
    ];

    /** The calls into the kernel that must state the ceiling where a reader can see it. */
    private const string KERNEL_CALL = '/(?:gate|readability)->(?:authorise|simulate|anonymousMayRead|mayReadEach|anonymousMayReadEach)\(/';

    public function test_every_entry_point_requires_a_component_ceiling(): void
    {
        foreach (self::ENTRY_POINTS as [$class, $method]) {
            $parameter = null;

            foreach ((new \ReflectionMethod($class, $method))->getParameters() as $candidate) {
                if ($candidate->getName() === 'componentCeiling') {
                    $parameter = $candidate;
                }
            }

            $where = $class.'::'.$method.'()';

            $this->assertNotNull($parameter, $where.' takes no componentCeiling');

            $type = $parameter->getType();

            $this->assertInstanceOf(\ReflectionNamedType::class, $type, $where);
            $this->assertSame(ComponentCeiling::class, $type->getName(), $where.' takes the ceiling as another type');
            $this->assertFalse($type->allowsNull(), '🛑 '.$where.' accepts a null ceiling again');
            $this->assertFalse($parameter->isOptional(), '🛑 '.$where.' lets a caller omit the ceiling again');
        }
    }

    public function test_every_batch_entry_point_requires_a_ceiling_for_each_path(): void
    {
        foreach (self::BATCH_ENTRY_POINTS as [$class, $method]) {
            $parameter = null;

            foreach ((new \ReflectionMethod($class, $method))->getParameters() as $candidate) {
                if ($candidate->getName() === 'componentCeiling') {
                    $parameter = $candidate;
                }
            }

            $where = $class.'::'.$method.'()';

            $this->assertNotNull($parameter, $where.' takes no componentCeiling');

            $type = $parameter->getType();

            $this->assertInstanceOf(\ReflectionNamedType::class, $type, $where);
            $this->assertSame(\Closure::class, $type->getName(), $where.' takes the ceiling as something other than a question per path');
            $this->assertFalse($type->allowsNull(), '🛑 '.$where.' accepts a null ceiling');
            $this->assertFalse($parameter->isOptional(), '🛑 '.$where.' lets a caller omit the ceiling');
        }
    }

    public function test_only_the_listed_files_say_there_is_no_component(): void
    {
        $found = [];

        foreach ($this->applicationFiles() as $relative => $code) {
            if (str_contains($code, 'ComponentCeiling::none()')) {
                $found[] = $relative;
            }
        }

        sort($found);
        $listed = array_keys(self::MAY_SAY_NONE);
        sort($listed);

        $this->assertSame(
            $listed,
            $found,
            '🛑 B-02: ComponentCeiling::none() is a decision. Add a new caller to MAY_SAY_NONE with its reason, '
                .'or take a caller that no longer needs it off the list.',
        );
    }

    public function test_every_kernel_call_names_its_ceiling(): void
    {
        $unnamed = [];

        foreach ($this->applicationFiles() as $relative => $code) {
            if (preg_match_all(self::KERNEL_CALL, $code, $matches, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            foreach ($matches[0] as [$call, $offset]) {
                $arguments = $this->argumentsAt($code, $offset + strlen($call));

                if (! str_contains($arguments, 'componentCeiling:') && ! str_contains($arguments, 'ComponentCeiling::')) {
                    $unnamed[] = $relative.': '.$call;
                }
            }
        }

        $this->assertSame([], $unnamed, 'a kernel call does not state its component ceiling by name');
    }

    /**
     * Every PHP file under `app/`, comments stripped, keyed by its path.
     *
     * @return array<string, string>
     */
    private function applicationFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/app', \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $files[$relative] = $this->code($file->getPathname());
        }

        return $files;
    }

    /** One file's source without its comments, so a docblock cannot satisfy or trip a test. */
    private function code(string $path): string
    {
        $out = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }

    /** The text of one call's argument list, from just after its opening parenthesis. */
    private function argumentsAt(string $code, int $start): string
    {
        $depth = 1;
        $length = strlen($code);

        for ($i = $start; $i < $length; $i++) {
            if ($code[$i] === '(') {
                $depth++;
            } elseif ($code[$i] === ')' && --$depth === 0) {
                return substr($code, $start, $i - $start);
            }
        }

        return substr($code, $start);
    }
}
