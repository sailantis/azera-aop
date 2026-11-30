<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\Idempotent;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;
use Psr\SimpleCache\CacheInterface;

/**
 * Caches method results keyed by a request id, so repeated calls with
 * the same id return the cached result without re-invoking the method.
 *
 * The key's `{argName}` placeholders are substituted with the invocation's
 * named arguments (baked in by the proxy, or passed explicitly).
 * Results are stored in a PSR-16 cache for the configured TTL.
 *
 * Requires an {@see Idempotent} advice on the invocation.
 */
class IdempotentInterceptor implements InterceptorInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, Idempotent::class);
        $key    = Support::resolvePlaceholders($advice->key, $invocation);

        $sentinel = new \stdClass();
        $cached   = $this->cache->get($key, $sentinel);

        if ($cached !== $sentinel) {
            return $cached;
        }

        $result = $next($invocation);
        $this->cache->set($key, $result, $advice->ttl);

        return $result;
    }
}
