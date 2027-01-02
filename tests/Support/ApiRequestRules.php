<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Api\OpenApi;
use App\Api\Requests;
use Illuminate\Routing\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * 🛑 RM-831: what each `api/v3` action accepts, read from its own validation
 * rules (§8.19.1).
 *
 * {@see Requests} is what the OpenAPI document publishes, and this
 * is what holds it to the code: `OpenApiRequestsTest` extracts the rules
 * again and fails on any difference, so a field added to a controller's
 * `validate()` and not to the document fails CI rather than a generated
 * client.
 *
 * Read from the source, not by calling the route: most actions find their
 * resource before they validate, so a call would answer 404 before any rule
 * ran. The rules are `$request->validate([...])` calls, in the action or in a
 * method of the same class it calls, with `...self::CONSTANT` spreads read
 * from the class. A rule this cannot evaluate, such as a closure, is skipped:
 * it constrains a value, and the field is still declared by its other rules.
 */
final class ApiRequestRules
{
    /** Laravel's type rules, and the JSON type each declares; `file` makes the body `multipart/form-data`. */
    private const array TYPES = [
        'file' => 'file',
        'boolean' => 'boolean',
        'integer' => 'integer',
        'numeric' => 'number',
        'array' => 'array',
        'list' => 'array',
    ];

    /** The request's own readers, and the rule each implies for the field it reads. */
    private const array READS = ['string' => 'string', 'str' => 'string', 'input' => 'sometimes', 'query' => 'sometimes', 'boolean' => 'boolean', 'integer' => 'integer', 'float' => 'numeric', 'date' => 'date'];

    /** String rules that say something about the form, in OpenAPI's words. */
    private const array FORMATS = ['uuid' => 'uuid', 'email' => 'email', 'url' => 'uri', 'date' => 'date', 'ip' => 'ip'];

    /** @var array<string, array<int, Node\Stmt\ClassMethod>> file => parsed methods */
    private array $parsed = [];

    /**
     * Every api/v3 route's declared input, keyed by route name.
     *
     * @return array<string, array<string, array<string, mixed>>> name => field => spec
     */
    public function all(): array
    {
        $requests = [];

        foreach (OpenApi::routes() as $route) {
            $name = $route->getName();

            if (! is_string($name)) {
                continue;
            }

            $fields = $this->fieldsOf($route);

            if ($fields !== []) {
                ksort($fields);
                $requests[$name] = $fields;
            }
        }

        ksort($requests);

        return $requests;
    }

    /**
     * The route's fields, from every `validate()` its action reaches.
     *
     * @return array<string, array<string, mixed>>
     */
    private function fieldsOf(Route $route): array
    {
        $action = $route->getActionName();

        // An invokable controller's action is its class alone.
        [$class, $method] = str_contains($action, '@') ? explode('@', $action, 2) : [$action, '__invoke'];

        if (! class_exists($class) || ! method_exists($class, $method)) {
            return [];
        }

        $rules = [];

        foreach ($this->validationArrays($class, $method, []) as $array) {
            foreach ($this->evaluate($array, $class) ?? [] as $field => $rule) {
                // The first rule for a field wins: a `validate()` says more than a later read of the same field.
                if (is_string($field)) {
                    $rules[$field] ??= $rule;
                }
            }
        }

        return self::fields($rules);
    }

    /**
     * The rule arrays of every `validate()` call in the method and in the
     * methods of the same class it calls.
     *
     * @param  class-string  $class
     * @param  list<string>  $seen
     * @return list<Expr>
     */
    private function validationArrays(string $class, string $method, array $seen): array
    {
        if (in_array($method, $seen, true)) {
            return [];
        }

        $node = $this->method($class, $method);

        if ($node === null) {
            return [];
        }

        $arrays = [];
        $finder = new NodeFinder;

        foreach ($finder->find((array) $node->stmts, static fn (Node $n): bool => $n instanceof Expr\MethodCall || $n instanceof Expr\StaticCall) as $call) {
            if (! $call instanceof Expr\MethodCall && ! $call instanceof Expr\StaticCall) {
                continue;
            }

            $name = $call->name instanceof Node\Identifier ? $call->name->toString() : null;

            if ($name === 'validate' && isset($call->args[0]) && $call->args[0] instanceof Node\Arg) {
                $arrays[] = $call->args[0]->value;
            } elseif ($name !== null && isset(self::READS[$name]) && $call instanceof Expr\MethodCall && $call->var instanceof Expr\Variable && $call->var->name === 'request'
                && isset($call->args[0]) && $call->args[0] instanceof Node\Arg && $call->args[0]->value instanceof Node\Scalar\String_) {
                // A value read without a rule, such as `$request->string('reason')`, is still one the route takes.
                $arrays[] = new Expr\Array_([new Node\ArrayItem(new Node\Scalar\String_(self::READS[$name]), $call->args[0]->value)]);
            } elseif ($name === 'make' && $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->class->getLast() === 'Validator' && isset($call->args[1]) && $call->args[1] instanceof Node\Arg) {
                $arrays[] = $call->args[1]->value;
            } elseif ($name !== null && self::callsOwnMethod($call)) {
                array_push($arrays, ...$this->validationArrays($class, $name, [...$seen, $method]));
            }
        }

        return $arrays;
    }

    private static function callsOwnMethod(Expr\MethodCall|Expr\StaticCall $call): bool
    {
        return ($call instanceof Expr\MethodCall && $call->var instanceof Expr\Variable && $call->var->name === 'this')
            || ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name && in_array($call->class->toLowerString(), ['self', 'static'], true));
    }

    /** @param  class-string  $class */
    private function method(string $class, string $method): ?Node\Stmt\ClassMethod
    {
        $reflection = new \ReflectionMethod($class, $method);
        $file = $reflection->getFileName();

        if ($file === false) {
            return null;
        }

        if (! isset($this->parsed[$file])) {
            // Names resolved, so `Rule::enum(AccessLevel::class)` names the enum by its full name.
            $traverser = new NodeTraverser;
            $traverser->addVisitor(new NameResolver);
            $ast = $traverser->traverse((new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($file)) ?? []);
            $this->parsed[$file] = [];

            foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $found) {
                $this->parsed[$file][$found->getStartLine()] = $found;
            }
        }

        return $this->parsed[$file][$reflection->getStartLine()] ?? null;
    }

    /**
     * A rule expression's value, or null where it is not a constant one.
     *
     * @param  class-string  $class
     */
    private function evaluate(Expr $expr, string $class): mixed
    {
        return match (true) {
            $expr instanceof Node\Scalar\String_ => $expr->value,
            $expr instanceof Node\Scalar\Int_ => $expr->value,
            $expr instanceof Expr\BinaryOp\Concat => self::concat($this->evaluate($expr->left, $class), $this->evaluate($expr->right, $class)),
            $expr instanceof Expr\Array_ => $this->arrayOf($expr, $class),
            $expr instanceof Expr\ClassConstFetch => $this->constant($expr, $class),
            $expr instanceof Expr\StaticCall => $this->ruleCall($expr, $class),
            $expr instanceof Expr\New_ => $this->newRule($expr, $class),
            // `Rule::enum(X::class)->only(...)`: the enum, less nothing this needs to know.
            $expr instanceof Expr\MethodCall => $this->evaluate($expr->var, $class),
            default => null,
        };
    }

    private static function concat(mixed $left, mixed $right): ?string
    {
        return (is_string($left) || is_int($left)) && (is_string($right) || is_int($right)) ? $left.$right : null;
    }

    /**
     * @param  class-string  $class
     * @return array<int|string, mixed>
     */
    private function arrayOf(Expr\Array_ $array, string $class): array
    {
        $values = [];

        foreach ($array->items as $item) {
            $value = $this->evaluate($item->value, $class);

            if ($item->unpack) {
                if (is_array($value)) {
                    $values = [...$values, ...$value];
                }

                continue;
            }

            if ($item->key === null) {
                $values[] = $value;
            } else {
                $key = $this->evaluate($item->key, $class);

                if (is_string($key) || is_int($key)) {
                    $values[$key] = $value;
                }
            }
        }

        return $values;
    }

    /** @param  class-string  $class */
    private function constant(Expr\ClassConstFetch $fetch, string $class): mixed
    {
        if (! $fetch->class instanceof Node\Name || ! $fetch->name instanceof Node\Identifier) {
            return null;
        }

        $owner = in_array($fetch->class->toLowerString(), ['self', 'static'], true) ? $class : $fetch->class->toString();
        $owner = ltrim($owner, '\\');

        if ($fetch->name->toString() === 'class') {
            return $owner;
        }

        if (! class_exists($owner) && ! interface_exists($owner) && ! enum_exists($owner)) {
            return null;
        }

        $value = (new \ReflectionClass($owner))->getConstant($fetch->name->toString());

        return $value instanceof \BackedEnum ? $value->value : $value;
    }

    /** @param  class-string  $class */
    private function ruleCall(Expr\StaticCall $call, string $class): mixed
    {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            return null;
        }

        if ($call->class->getLast() !== 'Rule') {
            return self::rulesFrom($call->class->toString(), $call->name->toString(), $class);
        }

        $argument = isset($call->args[0]) && $call->args[0] instanceof Node\Arg ? $this->evaluate($call->args[0]->value, $class) : null;

        return match ($call->name->toString()) {
            'enum' => is_string($argument) ? ['enum' => self::cases($argument)] : null,
            'in' => is_array($argument) ? ['enum' => array_values($argument)] : null,
            default => null,
        };
    }

    /**
     * The rules a public static method with no arguments returns, such as
     * `SourceAccounts::rules()`: called, because it is how the action itself
     * gets them, with objects read as {@see self::ruleObject()} reads them.
     */
    private static function rulesFrom(string $owner, string $method, string $class): mixed
    {
        $owner = in_array(strtolower($owner), ['self', 'static'], true) ? $class : ltrim($owner, '\\');

        if (! class_exists($owner) || ! method_exists($owner, $method)) {
            return null;
        }

        $reflection = new \ReflectionMethod($owner, $method);

        if (! $reflection->isPublic() || ! $reflection->isStatic() || $reflection->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        $value = $reflection->invoke(null);

        return is_array($value) ? self::readObjects($value) : null;
    }

    /**
     * @param  array<int|string, mixed>  $rules
     * @return array<int|string, mixed>
     */
    private static function readObjects(array $rules): array
    {
        foreach ($rules as $key => $rule) {
            $rules[$key] = is_array($rule) ? self::readObjects($rule) : (is_object($rule) ? self::ruleObject($rule) : $rule);
        }

        return $rules;
    }

    /** Laravel's `In` and `Enum` rule objects as the values they allow; any other object says nothing. */
    private static function ruleObject(object $rule): mixed
    {
        $read = static function (object $object, string $property): mixed {
            $reflection = new \ReflectionObject($object);

            return $reflection->hasProperty($property) ? $reflection->getProperty($property)->getValue($object) : null;
        };

        if ($rule instanceof In) {
            $values = $read($rule, 'values');

            return is_array($values) ? ['enum' => array_values($values)] : null;
        }

        if ($rule instanceof Enum) {
            $type = $read($rule, 'type');

            return is_string($type) ? ['enum' => self::cases($type)] : null;
        }

        return null;
    }

    /** @param  class-string  $class */
    private function newRule(Expr\New_ $new, string $class): mixed
    {
        if (! $new->class instanceof Node\Name || $new->class->getLast() !== 'Enum' || ! isset($new->args[0]) || ! $new->args[0] instanceof Node\Arg) {
            return null;
        }

        $argument = $this->evaluate($new->args[0]->value, $class);

        return is_string($argument) ? ['enum' => self::cases($argument)] : null;
    }

    /** @return list<int|string> */
    private static function cases(string $enum): array
    {
        if (! enum_exists($enum) || ! is_subclass_of($enum, \BackedEnum::class)) {
            return [];
        }

        return array_map(static fn (\BackedEnum $case): int|string => $case->value, $enum::cases());
    }

    /**
     * Rules, field by field, as the declarations {@see Requests} holds.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, array<string, mixed>>
     */
    private static function fields(array $rules): array
    {
        $fields = [];

        // Parents before their `.*` and `.name` children, so a child always finds its parent.
        uksort($rules, static fn (string $a, string $b): int => substr_count($a, '.') <=> substr_count($b, '.') ?: strcmp($a, $b));

        foreach ($rules as $path => $rule) {
            $spec = self::spec(is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : []));
            $parts = explode('.', $path);
            $leaf = array_pop($parts);
            $node = &$fields;
            $into = null;

            foreach ($parts as $at => $part) {
                // A container is a list when what follows it is `*`, an object otherwise.
                $shape = ['type' => ($parts[$at + 1] ?? $leaf) === '*' ? 'array' : 'object'];

                if ($into === null) {
                    $node[$part] ??= $shape;
                    $into = &$node[$part];
                } elseif ($part === '*') {
                    $into['items'] ??= $shape;
                    $into = &$into['items'];
                } else {
                    $into['properties'][$part] ??= $shape;
                    $into = &$into['properties'][$part];
                }
            }

            if ($into === null) {
                $node[$leaf] = $spec + ($node[$leaf] ?? []);
            } elseif ($leaf === '*') {
                $into['items'] = $spec + ($into['items'] ?? []);
            } else {
                $into['properties'][$leaf] = $spec;
            }

            unset($node, $into);
        }

        return $fields;
    }

    /**
     * One field's rules as a declaration: its type, whether it must be sent,
     * whether null is a value, and the values it may take.
     *
     * @param  array<int|string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function spec(array $rules): array
    {
        $spec = ['type' => 'string'];
        $typed = false;

        foreach ($rules as $rule) {
            if (is_array($rule) && isset($rule['enum']) && is_array($rule['enum'])) {
                $spec['enum'] = $rule['enum'];

                continue;
            }

            if (! is_string($rule)) {
                continue;
            }

            [$name, $argument] = array_pad(explode(':', $rule, 2), 2, null);

            if (isset(self::TYPES[$name])) {
                $spec['type'] = self::TYPES[$name];
                $typed = true;
            } elseif (isset(self::FORMATS[$name])) {
                $spec['format'] = self::FORMATS[$name];
            } elseif ($name === 'string') {
                $typed = true;
            } elseif ($name === 'required' || $name === 'present') {
                $spec['required'] = true;
            } elseif ($name === 'nullable') {
                $spec['nullable'] = true;
            } elseif ($name === 'date_format') {
                $typed = true;
                $spec['format'] = $argument === 'Y-m-d' ? 'date' : 'date-time';
            } elseif ($name === 'in' && is_string($argument)) {
                $spec['enum'] = explode(',', $argument);
            }
        }

        if (! $typed && ! isset($spec['enum'])) {
            // A field with no type rule takes whatever the JSON holds: stated, not guessed.
            unset($spec['type']);
        }

        ksort($spec);

        return $spec;
    }
}
