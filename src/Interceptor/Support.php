<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice;
use Azera\Aop\Invocation;
use LogicException;

/**
 * Shared helpers for the interceptors in this package.
 *
 * @internal
 */
final class Support
{
    /**
     * Fetch the advice instance baked into the invocation, or fail loudly.
     *
     * These interceptors have no meaningful constructor defaults — the advice
     * attribute IS the configuration — so an invocation without it is a wiring
     * error, not a supported mode. Fail fast with instructions instead of
     * silently skipping the advice.
     *
     * @template T of Advice
     * @param class-string<T> $class
     * @return T
     */
    public static function advice(Invocation $invocation, string $class): Advice
    {
        $advice = $invocation->advice($class);

        if ($advice === null) {
            $short = substr($class, (int) strrpos($class, '\\') + 1);

            throw new LogicException(sprintf(
                'No %s advice on %s. Add #[%s(...)] to the method, or pass it via Pipeline::call(..., advice: [%s::class => new %s(...)]).',
                $short,
                $invocation->identity,
                $short,
                $class,
                $short,
            ));
        }

        return $advice;
    }

    /**
     * `[class, method]` labels for logs and exceptions.
     *
     * @return array{0: string, 1: string}
     */
    public static function targetMethod(Invocation $invocation): array
    {
        $class  = is_object($invocation->target)
            ? $invocation->target::class
            : (is_string($invocation->target) ? $invocation->target : 'callable');
        $method = $invocation->method ?? '__invoke';

        return [$class, $method];
    }

    /**
     * The invocation arguments keyed by parameter name, when known.
     *
     * Generated proxies bake the parameter names in, so a proxied call yields
     * `name => value`. Explicit calls without parameter names keep their
     * positional `int => value` shape (or whatever string keys were passed).
     *
     * @return array<string|int, mixed>
     */
    public static function namedArgs(Invocation $invocation): array
    {
        $out   = [];
        $names = $invocation->parameterNames;

        foreach ($invocation->args as $i => $value) {
            $out[$names[$i] ?? $i] = $value;
        }

        return $out;
    }

    /**
     * Substitute `{argName}` placeholders with the values of the named arguments.
     *
     * If a placeholder survives substitution it was meant to name an argument that
     * is not available (explicit positional calls carry no parameter names).
     * Leaving it in place would produce a constant key — e.g. every user sharing
     * one rate-limit bucket — so fail loudly instead. Literal braces that are not
     * argument placeholders (e.g. `{"a":1}`) are left untouched.
     */
    public static function resolvePlaceholders(string $template, Invocation $invocation): string
    {
        $replace = [];
        foreach (self::namedArgs($invocation) as $name => $value) {
            if (is_string($name) && (is_scalar($value) || $value === null)) {
                $replace['{' . $name . '}'] = (string) $value;
            }
        }

        $resolved = strtr($template, $replace);

        if (preg_match('/\{[A-Za-z_]\w*\}/', $resolved, $m) === 1) {
            throw new LogicException(sprintf(
                'Cache/key template placeholder %s cannot be resolved: the invocation carries no parameter named "%s". '
                . 'Proxied calls bake parameter names in; explicit Pipeline::call() resolves them only from string-keyed args.',
                $m[0],
                substr($m[0], 1, -1),
            ));
        }

        return $resolved;
    }
}
