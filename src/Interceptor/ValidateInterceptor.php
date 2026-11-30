<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\Validate;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;
use RuntimeException;

/**
 * Validates method arguments before invocation.
 *
 * The validator is resolved from the attribute's `validator` string:
 * a class name implementing `__invoke(array $args): array` (returning
 * a map of field => error message, empty = valid), or a callable. The
 * interceptor throws a {@see ValidationException} when the validator
 * returns any errors.
 *
 * The arguments passed to the validator are keyed by parameter name when
 * the invocation carries them (always the case for proxied calls), otherwise
 * positional.
 *
 * Requires a {@see Validate} advice on the invocation.
 */
class ValidateInterceptor implements InterceptorInterface
{
    /** @var array<string, callable> */
    private array $resolved = [];

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, Validate::class);
        [$class, $method] = Support::targetMethod($invocation);
        $validator = $this->resolve($advice->validator);

        $errors = $validator(Support::namedArgs($invocation));

        if (!empty($errors)) {
            throw new ValidationException(
                sprintf('Validation failed for %s::%s', $class, $method),
                is_array($errors) ? $errors : [],
            );
        }

        return $next($invocation);
    }

    private function resolve(string $validator): callable
    {
        if (isset($this->resolved[$validator])) {
            return $this->resolved[$validator];
        }

        if (is_callable($validator)) {
            $resolved = $validator(...);
        } elseif (class_exists($validator)) {
            $instance = new $validator();
            $resolved = $instance(...);
        } else {
            throw new RuntimeException(sprintf('Validator "%s" is not callable.', $validator));
        }

        return $this->resolved[$validator] = $resolved;
    }
}
