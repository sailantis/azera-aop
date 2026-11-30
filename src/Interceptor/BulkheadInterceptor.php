<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\Bulkhead;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;
use Psr\SimpleCache\CacheInterface;

/**
 * Limits concurrent invocations via a counting semaphore in PSR-16.
 *
 * Each call increments a counter (with TTL = `$ttl` to prevent leaks
 * if a process dies mid-call); after the call completes (success or
 * failure) the counter is decremented. When the counter is at `$max`,
 * new calls throw {@see BulkheadException} immediately.
 *
 * Note: this is best-effort for single-process or low-concurrency
 * scenarios. For true distributed bulkheads, use an atomic increment
 * (Redis `INCR`).
 *
 * Requires a {@see Bulkhead} advice on the invocation.
 */
class BulkheadInterceptor implements InterceptorInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, Bulkhead::class);
        [$class, $method] = Support::targetMethod($invocation);
        $key    = $this->cacheKey($class, $method);

        $current = $this->cache->get($key, 0);
        $current = is_int($current) ? $current : 0;

        if ($current >= $advice->max) {
            throw new BulkheadException(sprintf(
                'Concurrency limit reached for %s::%s (max: %d)',
                $class,
                $method,
                $advice->max,
            ));
        }

        $this->cache->set($key, $current + 1, $advice->ttl);

        try {
            return $next($invocation);
        } finally {
            $after = $this->cache->get($key, 1);
            $after = is_int($after) ? $after : 1;
            $this->cache->set($key, max(0, $after - 1), $advice->ttl);
        }
    }

    private function cacheKey(string $class, string $method): string
    {
        return 'bulkhead.' . str_replace('\\', '.', $class) . '.' . $method;
    }
}
