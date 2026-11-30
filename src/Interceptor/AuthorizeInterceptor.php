<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\Authorize;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;

/**
 * Enforces authorization via a `Gate` (from `azera-auth`).
 *
 * The interceptor is decoupled from `Azera\Auth\Authorization\Gate` by
 * duck-typing: any object exposing `authorize(string, mixed, ...$args)`
 * or `allows(string, mixed, ...$args)` works. This avoids a hard
 * dependency on `azera-auth` (the package is a `suggest`).
 *
 * The user is resolved from a callable supplied at construction (e.g.
 * `fn() => $ctx->get(AuthManagerInterface::class)->user()`).
 *
 * Requires an {@see Authorize} advice on the invocation.
 */
class AuthorizeInterceptor implements InterceptorInterface
{
    /**
     * @param object   $gate     A Gate-like object (authorize()/allows()).
     * @param callable $resolveUser fn(): mixed  resolves the current user.
     */
    public function __construct(
        private object $gate,
        private $resolveUser,
    ) {
    }

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, Authorize::class);
        [$class, $method] = Support::targetMethod($invocation);
        $user   = ($this->resolveUser)();
        $args   = array_values($invocation->args);

        if ($advice->roles !== null) {
            foreach ($advice->roles as $role) {
                if (!$this->checkAbility('role:' . $role, $user, $args)) {
                    throw $this->denied($class, $method, $role);
                }
            }
        }

        if ($advice->ability !== null) {
            if (!$this->checkAbility($advice->ability, $user, $args)) {
                throw $this->denied($class, $method, $advice->ability);
            }
        }

        return $next($invocation);
    }

    private function checkAbility(string $ability, mixed $user, array $args): bool
    {
        if (method_exists($this->gate, 'allows')) {
            return (bool) $this->gate->allows($ability, $user, ...$args);
        }
        if (method_exists($this->gate, 'authorize')) {
            try {
                $this->gate->authorize($ability, $user, ...$args);
                return true;
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    private function denied(string $class, string $method, string $ability): \Throwable
    {
        $message = sprintf('Authorization denied for %s::%s (ability: %s)', $class, $method, $ability);

        // Use the azera-auth exception when available, else a generic one.
        if (class_exists(\Azera\Auth\Authorization\AuthorizationException::class)) {
            return new \Azera\Auth\Authorization\AuthorizationException($message);
        }

        return new \RuntimeException($message);
    }
}
