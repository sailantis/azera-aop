<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\Throttle;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;
use Azera\Security\RateLimiter;

/**
 * Rate-limits methods marked with {@see Throttle}.
 *
 * Uses the framework's {@see RateLimiter} (PSR-16-backed) to enforce
 * the configured budget. The key's `{argName}` placeholders are
 * substituted with the invocation's named arguments, so limits can be
 * scoped per user/IP/tenant. Throws {@see ThrottleException} when the
 * limit is reached — the method is not invoked.
 *
 * Requires a {@see Throttle} advice on the invocation.
 */
class ThrottleInterceptor implements InterceptorInterface
{
    public function __construct(
        private RateLimiter $limiter,
    ) {
    }

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, Throttle::class);
        [$class, $method] = Support::targetMethod($invocation);
        $key    = Support::resolvePlaceholders($advice->key, $invocation);

        if (!$this->limiter->limit($key, $advice->max, $advice->per)) {
            throw new ThrottleException(sprintf(
                'Rate limit exceeded for %s::%s (key: %s, max: %d per %ds)',
                $class,
                $method,
                $key,
                $advice->max,
                $advice->per,
            ));
        }

        return $next($invocation);
    }
}
