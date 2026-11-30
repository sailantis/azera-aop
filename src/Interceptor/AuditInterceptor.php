<?php

declare(strict_types=1);

namespace Azera\Aop\Interceptor;

use Azera\Aop\Advice\Audit;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\Invocation;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Writes structured audit records for methods marked with {@see Audit}.
 *
 * Logs a record on success and on failure (the exception is re-thrown
 * after logging). The record includes the action, class, method,
 * selected args, duration, and result (on success).
 *
 * Requires an {@see Audit} advice on the invocation. Explicit `Pipeline`
 * calls carry advice only when passed via `Pipeline::call(..., advice: [Audit::class => ...])`.
 */
class AuditInterceptor implements InterceptorInterface
{
    public function __construct(
        private LoggerInterface $logger,
        private string $level = LogLevel::INFO,
        private string $errorLevel = LogLevel::ERROR,
    ) {}

    public function intercept(Invocation $invocation, callable $next): mixed
    {
        $advice = Support::advice($invocation, Audit::class);
        [$class, $method] = Support::targetMethod($invocation);
        $start = hrtime(true);

        try {
            $result = $next($invocation);
            $this->logger->log($this->level, $advice->action, [
                'class'       => $class,
                'method'      => $method,
                'args'        => $this->filterArgs($advice, $invocation),
                'duration_ms' => round((hrtime(true) - $start) / 1e6, 2),
                'result'      => $this->normalizeResult($result),
            ]);
            return $result;
        } catch (Throwable $e) {
            $this->logger->log($this->errorLevel, $advice->action . ' failed', [
                'class'       => $class,
                'method'      => $method,
                'args'        => $this->filterArgs($advice, $invocation),
                'duration_ms' => round((hrtime(true) - $start) / 1e6, 2),
                'error'       => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function filterArgs(Audit $advice, Invocation $invocation): array
    {
        $named = Support::namedArgs($invocation);

        if ($advice->logArgs === null) {
            return $named;
        }

        $filtered = [];
        foreach ($advice->logArgs as $name) {
            if (array_key_exists($name, $named)) {
                $filtered[$name] = $named[$name];
            }
        }
        return $filtered;
    }

    private function normalizeResult(mixed $result): mixed
    {
        if (is_scalar($result) || $result === null || is_array($result)) {
            return $result;
        }
        if ($result instanceof \UnitEnum) {
            return $result->name;
        }
        return $result::class;
    }
}