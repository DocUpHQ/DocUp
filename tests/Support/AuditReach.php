<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Audit\Audit;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Whether a method can reach `Audit::record()` (§8.22.4).
 *
 * The answer comes from reading the code, not from running it. Starting at a
 * method, the analysis follows every call whose target it can name:
 * - `$this->method()`, and `self::`, `static::` and `parent::` calls;
 * - `$this->service->method()`, on a typed property;
 * - `$variable->method()`, on a typed parameter or on a local assigned from
 *   `new`, `app()`, `resolve()`, `->make()` or a typed property;
 * - `$this->factory()->method()`, through the factory's declared return type;
 * - `Class::method()`;
 * - the same calls inside closures, such as `DB::transaction(fn () => …)`.
 * It stops at the first `Audit::record()`. A call on an interface or an
 * abstract class follows every implementation the parsed code declares, and
 * counts only when every one of them reaches the log.
 *
 * Both limits make it report too little audit, never too much:
 * - A call whose target it cannot name is not followed. A method that audits
 *   only through such a call is reported as not auditing, and its caller has
 *   to say why it is exempt.
 * - A dispatched job or event is never followed, and neither is a closure
 *   handed to {@see self::DEFERRED}. §8.22.4 wants the audit row in the
 *   mutation's own transaction, and code that runs after the request, the
 *   commit or the queue is not in it.
 *
 * "Reaches" means a path exists, not that every branch takes it. The
 * analysis catches the action with no route to the audit log at all, the
 * kind that once let version pointers move unaudited. Whether a refused or
 * partial change writes its event stays with each feature's own tests.
 */
final class AuditReach
{
    /**
     * Calls whose closure argument runs later: after the commit, after the
     * response, or on a queue. An audit record inside one is not in the
     * transaction of the change that queued it.
     */
    public const array DEFERRED = ['afterCommit', 'afterResponse', 'defer', 'dispatch', 'dispatchAfterResponse', 'terminating'];

    /** @var array<string, array<int, ClassMethod>> by realpath, then by start line; filled as files are first needed */
    private array $methods = [];

    /** @var list<string> every class the directory holds, by its PSR-4 name */
    private array $declared = [];

    /** @var array<string, bool> keyed `Class::method` */
    private array $known = [];

    /** @var array<string, string> keyed `Class::method`: the next step on the path to the audit log */
    private array $via = [];

    /** @var array<string, true> methods being scanned right now */
    private array $scanning = [];

    private bool $metCycle = false;

    private readonly string $namespace;

    private readonly Parser $parser;

    /**
     * List the directory's classes. A file is parsed only when a walk first
     * needs one of its methods. The Arch suite shares one process with the
     * presets' own syntax trees, so a tree that is never visited is never built.
     *
     * @param  string|null  $directory  the code to read, laid out by PSR-4; app/ when null
     * @param  string  $namespace  the directory's namespace; only calls into it are followed
     */
    public function __construct(?string $directory = null, string $namespace = 'App\\')
    {
        $this->namespace = $namespace;
        $this->parser = (new ParserFactory)->createForHostVersion();
        $root = (string) realpath($directory ?? app_path());

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $relative = substr((string) $file->getRealPath(), strlen($root) + 1, -4);
                $this->declared[] = $namespace.str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
            }
        }
    }

    /**
     * Whether `$class::$method()`, run on an instance of `$class`, can reach `Audit::record()`.
     */
    public function reaches(string $class, string $method): bool
    {
        $key = $class.'::'.$method;

        if (isset($this->known[$key])) {
            return $this->known[$key];
        }

        if (isset($this->scanning[$key])) {
            $this->metCycle = true;

            return false;
        }

        $node = $this->node($class, $method);

        if ($node === null) {
            return $this->known[$key] = false;
        }

        $this->scanning[$key] = true;
        $outerCycle = $this->metCycle;
        $this->metCycle = false;

        $step = $this->scan($node, $class, $method);

        unset($this->scanning[$key]);

        if ($step !== null) {
            $this->via[$key] = $step;
        }

        // A "no" reached through a method still being scanned may become a
        // "yes" once that method finishes, so only a "yes", or a "no" that met
        // no cycle, is final.
        if ($step !== null || ! $this->metCycle) {
            $this->known[$key] = $step !== null;
        }

        $this->metCycle = $this->metCycle || $outerCycle;

        return $step !== null;
    }

    /**
     * The path from a method to the audit event it reaches, for a failure message.
     *
     * @return list<string> `Class::method` steps, ending in the `Audit::record()` call; empty when there is none
     */
    public function witness(string $class, string $method): array
    {
        if (! $this->reaches($class, $method)) {
            return [];
        }

        $path = [];
        $step = $class.'::'.$method;

        while (isset($this->via[$step]) && count($path) < 64) {
            $path[] = $step;
            $step = $this->via[$step];
        }

        $path[] = $step;

        return $path;
    }

    /**
     * The parsed method a call on `$class` would run, when its code is in the parsed set.
     */
    private function node(string $class, string $method): ?ClassMethod
    {
        try {
            $reflected = new \ReflectionMethod($class, $method);
        } catch (\ReflectionException) {
            return null;
        }

        $file = $reflected->getFileName();

        if ($file === false || $reflected->isAbstract() || ! str_starts_with($reflected->getDeclaringClass()->getName(), $this->namespace)) {
            return null;
        }

        $path = (string) realpath($file);

        return ($this->methods[$path] ??= $this->parse($path))[$reflected->getStartLine()] ?? null;
    }

    /**
     * Every method a file declares, by its start line, with names resolved.
     *
     * @return array<int, ClassMethod>
     */
    private function parse(string $path): array
    {
        $statements = (new NodeTraverser(new NameResolver))->traverse($this->parser->parse((string) file_get_contents($path)) ?? []);
        $methods = [];

        foreach ((new NodeFinder)->findInstanceOf($statements, ClassLike::class) as $type) {
            foreach ($type->getMethods() as $method) {
                $methods[$method->getStartLine()] = $method;
            }
        }

        return $methods;
    }

    /**
     * The next step from a method towards the audit log: the event it records
     * itself, or the first call that reaches one. Null when there is none.
     */
    private function scan(ClassMethod $node, string $self, string $method): ?string
    {
        $finder = new NodeFinder;
        $deferred = self::deferred($node);

        $record = $finder->findFirst($node->stmts ?? [], static fn (Node $n): bool => $n instanceof Expr\StaticCall
            && $n->class instanceof Node\Name && $n->class->toString() === Audit::class
            && $n->name instanceof Node\Identifier && $n->name->toString() === 'record'
            && ! self::within($n, $deferred));

        if ($record instanceof Expr\StaticCall) {
            return 'Audit::record('.self::actionOf($record).')';
        }

        foreach ($this->calls($node, $self, $method, $deferred) as [$target, $callee]) {
            /*
             * Every implementation, not any one (RM-760, B47-8): which one
             * the container binds is decided at run time, so one that audits
             * beside one that does not is a path to the log that may never be
             * taken. Counting it would be reporting too much audit.
             */
            $implementations = $this->concrete($target, $callee);
            $silent = array_filter($implementations, fn (string $implementation): bool => ! $this->reaches($implementation, $callee));

            if ($implementations !== [] && $silent === []) {
                return $implementations[0].'::'.$callee;
            }
        }

        return null;
    }

    /**
     * The token ranges of the closures in a method that run later ({@see self::DEFERRED}).
     *
     * @return list<array{int, int}>
     */
    private static function deferred(ClassMethod $node): array
    {
        $ranges = [];

        foreach ((new NodeFinder)->findInstanceOf($node->stmts ?? [], Expr\CallLike::class) as $call) {
            $name = $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall
                || $call instanceof Expr\StaticCall || $call instanceof Expr\FuncCall ? $call->name : null;

            if ((! $name instanceof Node\Identifier && ! $name instanceof Node\Name)
                || ! in_array($name->toString(), self::DEFERRED, true) || $call->isFirstClassCallable()) {
                continue;
            }

            foreach ($call->getArgs() as $argument) {
                if ($argument->value instanceof Expr\Closure || $argument->value instanceof Expr\ArrowFunction) {
                    $ranges[] = [$argument->value->getStartTokenPos(), $argument->value->getEndTokenPos()];
                }
            }
        }

        return $ranges;
    }

    /**
     * Whether a node lies inside one of the given token ranges.
     *
     * @param  list<array{int, int}>  $ranges
     */
    private static function within(Node $node, array $ranges): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($node->getStartTokenPos() >= $start && $node->getEndTokenPos() <= $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * The event name an `Audit::record()` call passes, as written.
     */
    private static function actionOf(Expr\StaticCall $call): string
    {
        foreach ($call->args as $position => $argument) {
            if (! $argument instanceof Node\Arg) {
                continue;
            }

            $named = $argument->name?->toString();

            if ($named === 'action' || ($named === null && $position === 0)) {
                return $argument->value instanceof Node\Scalar\String_ ? "'".$argument->value->value."'" : '…';
            }
        }

        return '…';
    }

    /**
     * Every call in a method body whose receiver's class can be named, except
     * the calls inside a closure that runs later.
     *
     * @param  list<array{int, int}>  $deferred
     * @return list<array{string, string}> [class, method]
     */
    private function calls(ClassMethod $node, string $self, string $method, array $deferred): array
    {
        $locals = $this->locals($node, $self);
        $calls = [];

        foreach ((new NodeFinder)->find($node->stmts ?? [], static fn (Node $n): bool => $n instanceof Expr\MethodCall
            || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\StaticCall) as $call) {
            /** @var Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call */
            if (! $call->name instanceof Node\Identifier || self::within($call, $deferred)) {
                continue;
            }

            $target = $call instanceof Expr\StaticCall
                ? $this->staticTarget($call->class, $self, $method)
                : $this->receiver($call->var, $self, $locals);

            if ($target !== null && str_starts_with($target, $this->namespace)) {
                $calls[] = [$target, $call->name->toString()];
            }
        }

        return $calls;
    }

    /**
     * The class a static call names, resolving `self`, `static` and `parent`.
     */
    private function staticTarget(Node $class, string $self, string $method): ?string
    {
        if (! $class instanceof Node\Name) {
            return null;
        }

        return match (strtolower($class->toString())) {
            'self', 'static' => $self,
            'parent' => $this->parentOf($self, $method),
            default => $class->toString(),
        };
    }

    /**
     * The class a method call's receiver holds, when that can be read from the code.
     *
     * @param  array<string, string>  $locals
     */
    private function receiver(Expr $receiver, string $self, array $locals): ?string
    {
        return match (true) {
            $receiver instanceof Expr\Variable && $receiver->name === 'this' => $self,
            $receiver instanceof Expr\Variable && is_string($receiver->name) => $locals[$receiver->name] ?? null,
            $receiver instanceof Expr\PropertyFetch => $this->propertyType($receiver, $self),
            $receiver instanceof Expr\New_ && $receiver->class instanceof Node\Name => $receiver->class->toString(),
            $receiver instanceof Expr\MethodCall, $receiver instanceof Expr\NullsafeMethodCall => $this->resolved($receiver)
                ?? $this->returnType($this->receiver($receiver->var, $self, $locals), $receiver->name),
            $receiver instanceof Expr\StaticCall => $this->returnType($this->staticTarget($receiver->class, $self, ''), $receiver->name),
            default => $this->resolved($receiver),
        };
    }

    /**
     * The class a call returns, read from the called method's declared return type.
     */
    private function returnType(?string $class, Node $name): ?string
    {
        if ($class === null || ! $name instanceof Node\Identifier) {
            return null;
        }

        try {
            $type = (new \ReflectionMethod($class, $name->toString()))->getReturnType();
        } catch (\ReflectionException) {
            return null;
        }

        if (! $type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        // `static` and `self` name the class the call was made on.
        return in_array($type->getName(), ['static', 'self'], true) ? $class : $type->getName();
    }

    /**
     * The declared class of `$this->property`, or null for anything else.
     */
    private function propertyType(Expr\PropertyFetch $fetch, string $self): ?string
    {
        if (! $fetch->var instanceof Expr\Variable || $fetch->var->name !== 'this' || ! $fetch->name instanceof Node\Identifier
            || (! class_exists($self) && ! trait_exists($self))) {
            return null;
        }

        try {
            $type = (new \ReflectionProperty($self, $fetch->name->toString()))->getType();
        } catch (\ReflectionException) {
            return null;
        }

        return $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;
    }

    /**
     * The class `app(X::class)`, `resolve(X::class)` or `->make(X::class)` returns.
     */
    private function resolved(Expr $expression): ?string
    {
        $argument = match (true) {
            $expression instanceof Expr\FuncCall && $expression->name instanceof Node\Name
                && in_array($expression->name->toString(), ['app', 'resolve'], true) => $expression->args[0] ?? null,
            $expression instanceof Expr\MethodCall && $expression->name instanceof Node\Identifier
                && $expression->name->toString() === 'make' => $expression->args[0] ?? null,
            default => null,
        };

        return $argument instanceof Node\Arg && $argument->value instanceof Expr\ClassConstFetch
            && $argument->value->class instanceof Node\Name ? $argument->value->class->toString() : null;
    }

    /**
     * What each variable in a method holds, where the code says: a typed
     * parameter, or a local assigned from `new`, `app()` or a typed property.
     *
     * @return array<string, string>
     */
    private function locals(ClassMethod $node, string $self): array
    {
        $locals = [];

        foreach ($node->params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name) && $param->type instanceof Node\Name) {
                $locals[$param->var->name] = $param->type->toString();
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($node->stmts ?? [], Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
                $class = $this->receiver($assign->expr, $self, []);

                if ($class !== null && $class !== $self) {
                    $locals[$assign->var->name] ??= $class;
                }
            }
        }

        return $locals;
    }

    /**
     * The classes a call on `$class` can run: the class itself, or every
     * concrete class the parsed code declares that extends or implements it.
     *
     * @return list<string>
     */
    private function concrete(string $class, string $method): array
    {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
            return [];
        }

        $reflected = new \ReflectionClass($class);

        if (! $reflected->isInterface() && ! $reflected->isAbstract()) {
            return [$class];
        }

        return array_values(array_filter(
            $this->declared,
            static fn (string $candidate): bool => (class_exists($candidate) || interface_exists($candidate))
                && is_subclass_of($candidate, $class)
                && ! (new \ReflectionClass($candidate))->isAbstract()
                && method_exists($candidate, $method),
        ));
    }

    /**
     * The parent of the class that declares `$method`, for a `parent::` call inside it.
     */
    private function parentOf(string $self, string $method): ?string
    {
        try {
            $parent = (new \ReflectionMethod($self, $method))->getDeclaringClass()->getParentClass();
        } catch (\ReflectionException) {
            return null;
        }

        return $parent === false ? null : $parent->getName();
    }
}
