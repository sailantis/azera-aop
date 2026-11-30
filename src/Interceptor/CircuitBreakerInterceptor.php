<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\CircuitBreaker;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;
use Throwable;

/**
 * Circuit breaker interceptor backed by a PSR-16 cache.
 *
 * State machine per method (keyed by class::method):
 *  - **closed**: calls pass through; failures increment a counter.
 *    After `$failThreshold` failures, the circuit opens.
 *  - **open**: calls fail immediately with {@see CircuitBreakerOpenException}.
 *    After `$resetTimeout` seconds, the circuit enters half-open.
 *  - **half-open**: one trial call is permitted. On success the
 *    circuit closes (counters reset). On failure it re-opens.
 *
 * The counters and state are stored in the PSR-16 cache so the breaker
 * works across processes (PHP-FPM) when the cache is persistent.
 *
 * Requires a {@see CircuitBreaker} advice on the invocation.
 */
class CircuitBreakerInterceptor implements InterceptorInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, CircuitBreaker::class);
        [$class, $method] = Support::targetMethod($invocation);
        $key    = $this->cacheKey($class, $method);
        $state  = $this->readState($key);

        if ($state['state'] === 'open') {
            $elapsed = time() - $state['opened_at'];
            if ($elapsed >= $advice->resetTimeout) {
                // Half-open: allow one trial.
                $state['state'] = 'half-open';
                $this->writeState($key, $state);
            } else {
                throw new CircuitBreakerOpenException(sprintf(
                    'Circuit open for %s::%s (retry in %ds)',
                    $class,
                    $method,
                    $advice->resetTimeout - $elapsed,
                ));
            }
        }

        try {
            $result = $next($invocation);

            // Success resets the breaker.
            $this->writeState($key, ['state' => 'closed', 'failures' => 0, 'opened_at' => 0]);

            return $result;
        } catch (Throwable $e) {
            $state['failures']++;

            if ($state['state'] === 'half-open' || $state['failures'] >= $advice->failThreshold) {
                $state['state']     = 'open';
                $state['opened_at'] = time();
            }

            $this->writeState($key, $state);

            throw $e;
        }
    }

    /** @return array{state: string, failures: int, opened_at: int} */
    private function readState(string $key): array
    {
        try {
            $state = $this->cache->get($key, null);
            if (is_array($state) && isset($state['state'])) {
                return $state;
            }
        } catch (InvalidArgumentException) {
            // fall through to a fresh state
        }

        return ['state' => 'closed', 'failures' => 0, 'opened_at' => 0];
    }

    private function writeState(string $key, array $state): void
    {
        try {
            $this->cache->set($key, $state);
        } catch (InvalidArgumentException) {
            // best-effort: the breaker degrades to always-closed on cache failure
        }
    }

    private function cacheKey(string $class, string $method): string
    {
        return 'circuit.' . str_replace('\\', '.', $class) . '.' . $method;
    }
}
