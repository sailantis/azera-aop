<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\Trace;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Emits span-style timing records for methods marked with {@see Trace}.
 *
 * Logs a structured record on span start and end, with the duration in
 * ms. On exception, the span is marked as errored and the exception is
 * re-thrown. Designed for consumption by tracing instrumentation or
 * simple log-based profiling.
 *
 * Requires a {@see Trace} advice on the invocation.
 */
class TraceInterceptor implements InterceptorInterface
{
    public function __construct(
        private LoggerInterface $logger,
        private string $level = LogLevel::DEBUG,
        private string $errorLevel = LogLevel::ERROR,
    ) {
    }

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, Trace::class);
        [$class, $method] = Support::targetMethod($invocation);
        $name  = $advice->name ?? ($class . '::' . $method);
        $start = hrtime(true);

        $this->logger->log($this->level, 'span.start', ['span' => $name]);

        try {
            $result = $next($invocation);
            $this->logger->log($this->level, 'span.end', [
                'span'        => $name,
                'duration_ms' => round((hrtime(true) - $start) / 1e6, 2),
                'errored'     => false,
            ]);
            return $result;
        } catch (Throwable $e) {
            $this->logger->log($this->errorLevel, 'span.end', [
                'span'        => $name,
                'duration_ms' => round((hrtime(true) - $start) / 1e6, 2),
                'errored'     => true,
                'error'       => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
