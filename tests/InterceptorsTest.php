<?php

declare(strict_types=1);

namespace Azera\Aop\Tests;

use Azera\Aop\Advice\Audit;
use Azera\Aop\Advice\Authorize;
use Azera\Aop\Advice\Bulkhead;
use Azera\Aop\Advice\CircuitBreaker;
use Azera\Aop\Advice\Idempotent;
use Azera\Aop\Advice\Throttle;
use Azera\Aop\Advice\Trace;
use Azera\Aop\Advice\Validate;
use Azera\Aop\Invocation;
use Azera\Aop\Interceptor\AuditInterceptor;
use Azera\Aop\Interceptor\AuthorizeInterceptor;
use Azera\Aop\Interceptor\BulkheadInterceptor;
use Azera\Aop\Interceptor\CircuitBreakerInterceptor;
use Azera\Aop\Interceptor\CircuitBreakerOpenException;
use Azera\Aop\Interceptor\IdempotentInterceptor;
use Azera\Aop\Interceptor\ThrottleException;
use Azera\Aop\Interceptor\ThrottleInterceptor;
use Azera\Aop\Interceptor\TraceInterceptor;
use Azera\Aop\Interceptor\ValidateInterceptor;
use Azera\Aop\Interceptor\ValidationException;
use Azera\Aop\Pipeline;
use Azera\Cache\ArrayCache;
use Azera\Security\RateLimiter;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class InterceptorsTest extends TestCase
{
    /**
     * Build the invocation the proxy (or Pipeline::call with an advice map)
     * would hand to the interceptor.
     *
     * @param array<int, mixed>       $args
     * @param array<class-string, object> $advice
     * @param list<string>            $parameterNames
     */
    private function invocation(
        object $target,
        string $method,
        array $advice,
        array $args = [],
        array $parameterNames = [],
    ): Invocation {
        return new Invocation(
            target: $target,
            method: $method,
            identity: $target::class . '::' . $method,
            args: $args,
            advice: $advice,
            parameterNames: $parameterNames,
        );
    }

    public function test_audit_logs_on_success(): void
    {
        $logger = new class extends AbstractLogger
        {
            public array $records = [];
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = compact('level', 'message', 'context');
            }
        };

        $service     = new Fixtures\AdvisedService();
        $interceptor = new AuditInterceptor($logger);

        $invocation = $this->invocation(
            $service,
            'doThing',
            [Audit::class => new Audit(action: 'do_thing', logArgs: ['x'])],
            [21],
            ['x'],
        );

        $result = $interceptor->intercept($invocation, fn(Invocation $i) => $service->doThing($i->args[0]));

        self::assertSame(42, $result);
        self::assertCount(1, $logger->records);
        self::assertSame('do_thing', $logger->records[0]['message']);
        self::assertSame(['x' => 21], $logger->records[0]['context']['args']);
    }

    public function test_audit_requires_the_advice(): void
    {
        $logger = new class extends AbstractLogger
        {
            public function log($level, $message, array $context = []): void
            {
            }
        };

        $service     = new Fixtures\AdvisedService();
        $interceptor = new AuditInterceptor($logger);

        $this->expectException(\LogicException::class);
        $interceptor->intercept(
            $this->invocation($service, 'doThing', [], [21], ['x']),
            fn(Invocation $i) => 42,
        );
    }

    public function test_throttle_allows_then_denies(): void
    {
        $limiter     = new RateLimiter(new ArrayCache());
        $interceptor = new ThrottleInterceptor($limiter);
        $service     = new Fixtures\AdvisedService();
        $advice      = new Throttle(key: 'api:{userId}', max: 2, per: 60);

        $call = fn() => $interceptor->intercept(
            $this->invocation($service, 'callApi', [Throttle::class => $advice], [5], ['userId']),
            fn(Invocation $i) => $service->callApi($i->args[0]),
        );

        self::assertSame('ok-5', $call());
        self::assertSame('ok-5', $call());

        $this->expectException(ThrottleException::class);
        $call();
    }

    /**
     * Without parameter names there is no way to fill {userId}; silently emitting the
     * literal template would put every user in one shared bucket.
     */
    public function test_throttle_placeholder_without_names_fails_loudly(): void
    {
        $limiter     = new RateLimiter(new ArrayCache());
        $interceptor = new ThrottleInterceptor($limiter);
        $service     = new Fixtures\AdvisedService();
        $advice      = new Throttle(key: 'api:{userId}', max: 2, per: 60);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/userId/');

        $interceptor->intercept(
            $this->invocation($service, 'callApi', [Throttle::class => $advice], [5]),
            fn(Invocation $i) => 'ok-1',
        );
    }

    public function test_throttle_placeholder_from_string_keyed_args(): void
    {
        $limiter     = new RateLimiter(new ArrayCache());
        $interceptor = new ThrottleInterceptor($limiter);
        $service     = new Fixtures\AdvisedService();
        $advice      = new Throttle(key: 'api:{userId}', max: 1, per: 60);

        $call = fn(int $userId) => $interceptor->intercept(
            $this->invocation($service, 'callApi', [Throttle::class => $advice], ['userId' => $userId]),
            fn(Invocation $i) => 'ok-' . $userId,
        );

        $this->assertSame('ok-1', $call(1));
        $this->expectException(ThrottleException::class);
        $call(1);
    }

    public function test_circuit_breaker_opens_after_failures(): void
    {
        $cache       = new ArrayCache();
        $interceptor = new CircuitBreakerInterceptor($cache);
        $service     = new Fixtures\AdvisedService();
        $advice      = new CircuitBreaker(failThreshold: 2, resetTimeout: 30);

        $call = fn(bool $fail) => $interceptor->intercept(
            $this->invocation($service, 'flaky', [CircuitBreaker::class => $advice], [$fail], ['fail']),
            fn(Invocation $i) => $service->flaky($i->args[0]),
        );

        // Two failures open the circuit.
        try {
            $call(true);
        } catch (\Throwable) {
        }
        try {
            $call(true);
        } catch (\Throwable) {
        }

        // Third call is short-circuited (circuit open).
        $this->expectException(CircuitBreakerOpenException::class);
        $call(false);
    }

    public function test_circuit_breaker_resets_on_success(): void
    {
        $cache       = new ArrayCache();
        $interceptor = new CircuitBreakerInterceptor($cache);
        $service     = new Fixtures\AdvisedService();
        $advice      = new CircuitBreaker(failThreshold: 2, resetTimeout: 30);

        $call = fn(bool $fail) => $interceptor->intercept(
            $this->invocation($service, 'flaky', [CircuitBreaker::class => $advice], [$fail], ['fail']),
            fn(Invocation $i) => $service->flaky($i->args[0]),
        );

        // One failure (below threshold).
        try {
            $call(true);
        } catch (\Throwable) {
        }

        // Success resets the breaker.
        self::assertSame('ok', $call(false));

        // State should be closed with 0 failures.
        $state = $cache->get('circuit.Azera.Aop.Tests.Fixtures.AdvisedService.flaky');
        self::assertSame('closed', $state['state']);
        self::assertSame(0, $state['failures']);
    }

    public function test_idempotent_caches_result(): void
    {
        $cache       = new ArrayCache();
        $interceptor = new IdempotentInterceptor($cache);
        $service     = new Fixtures\AdvisedService();
        $advice      = new Idempotent(key: 'charge_{requestId}', ttl: 60);

        $call = fn() => $interceptor->intercept(
            $this->invocation(
                $service,
                'charge',
                [Idempotent::class => $advice],
                ['r1', 100],
                ['requestId', 'amount'],
            ),
            fn(Invocation $i) => $service->charge(...$i->args),
        );

        $r1 = $call();
        $r2 = $call();

        // The method was only invoked once.
        self::assertSame(1, $service->calls);
        self::assertSame($r1, $r2);
    }

    /**
     * Different placeholder values must not share one entry. Checking only the call
     * count hides this: an empty substitution still yields a single stable key.
     */
    public function test_idempotent_keys_differ_per_placeholder_value(): void
    {
        $cache       = new ArrayCache();
        $interceptor = new IdempotentInterceptor($cache);
        $service     = new Fixtures\AdvisedService();
        $advice      = new Idempotent(key: 'charge_{requestId}', ttl: 60);

        $run = fn(string $id) => $interceptor->intercept(
            $this->invocation(
                $service,
                'charge',
                [Idempotent::class => $advice],
                ['requestId' => $id, 'amount' => 1],
            ),
            fn(Invocation $i) => $service->charge($i->args['requestId'], $i->args['amount']),
        );

        self::assertSame(['charged', 1], $run('r1'));
        self::assertSame(['charged', 1], $run('r1'));
        self::assertSame(['charged', 1], $run('r2'), 'a different request id must execute again');
        self::assertSame(2, $service->calls);
    }

    public function test_bulkhead_rejects_over_capacity(): void
    {
        $cache       = new ArrayCache();
        $interceptor = new BulkheadInterceptor($cache);
        $service     = new Fixtures\AdvisedService();
        $advice      = new Bulkhead(max: 1, ttl: 5);

        $key = 'bulkhead.Azera.Aop.Tests.Fixtures.AdvisedService.heavy';
        $cache->set($key, 1, 5); // simulate one in-flight call

        $this->expectException(\Azera\Aop\Interceptor\BulkheadException::class);

        $interceptor->intercept(
            $this->invocation($service, 'heavy', [Bulkhead::class => $advice]),
            fn(Invocation $i) => $service->heavy(),
        );
    }

    public function test_trace_logs_span_start_and_end(): void
    {
        $logger = new class extends AbstractLogger
        {
            public array $records = [];
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = compact('level', 'message', 'context');
            }
        };

        $interceptor = new TraceInterceptor($logger);
        $service     = new Fixtures\AdvisedService();

        $interceptor->intercept(
            $this->invocation($service, 'traced', [Trace::class => new Trace(name: 'span.test')]),
            fn(Invocation $i) => $service->traced(),
        );

        self::assertCount(2, $logger->records);
        self::assertSame('span.start', $logger->records[0]['message']);
        self::assertSame('span.end', $logger->records[1]['message']);
        self::assertSame('span.test', $logger->records[1]['context']['span']);
        self::assertFalse($logger->records[1]['context']['errored']);
    }

    public function test_validate_passes_and_fails(): void
    {
        $interceptor = new ValidateInterceptor();
        $service     = new Fixtures\AdvisedService();
        $advice      = new Validate(validator: Fixtures\AdvisedService::class . '::validator');

        $ok = $interceptor->intercept(
            $this->invocation(
                $service,
                'createOrder',
                [Validate::class => $advice],
                [['name' => 'widget']],
                ['data'],
            ),
            fn(Invocation $i) => $service->createOrder(...$i->args),
        );
        self::assertSame('order-widget', $ok);

        try {
            $interceptor->intercept(
                $this->invocation(
                    $service,
                    'createOrder',
                    [Validate::class => $advice],
                    [[]],
                    ['data'],
                ),
                fn(Invocation $i) => $service->createOrder(...$i->args),
            );
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(['name' => 'Name is required.'], $e->errors());
        }
    }

    public function test_authorize_denies_when_gate_denies(): void
    {
        $gate = new class {
            public function allows(string $ability, mixed $user, mixed ...$args): bool
            {
                return false;
            }
        };

        $service     = new Fixtures\AdvisedService();
        $interceptor = new AuthorizeInterceptor($gate, fn() => ['id' => 7]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/billing\.manage/');

        $interceptor->intercept(
            $this->invocation(
                $service,
                'doThing',
                [Authorize::class => new Authorize(ability: 'billing.manage')],
                [1],
                ['x'],
            ),
            fn(Invocation $i) => $service->doThing($i->args[0]),
        );
    }

    public function test_authorize_allows_when_gate_allows(): void
    {
        $gate = new class {
            public function allows(string $ability, mixed $user, mixed ...$args): bool
            {
                return true;
            }
        };

        $service     = new Fixtures\AdvisedService();
        $interceptor = new AuthorizeInterceptor($gate, fn() => ['id' => 7]);

        $result = $interceptor->intercept(
            $this->invocation(
                $service,
                'doThing',
                [Authorize::class => new Authorize(ability: 'billing.manage')],
                [21],
                ['x'],
            ),
            fn(Invocation $i) => $service->doThing($i->args[0]),
        );

        self::assertSame(42, $result);
    }

    /**
     * End-to-end through the framework Pipeline: an advice map passed to
     * `Pipeline::call`, the same shape the generated proxy produces.
     */
    public function test_end_to_end_through_pipeline(): void
    {
        $cache       = new ArrayCache();
        $interceptor = new IdempotentInterceptor($cache);
        $service     = new Fixtures\AdvisedService();
        $advice      = new Idempotent(key: 'charge_{requestId}', ttl: 60);

        $pipeline = new Pipeline([$interceptor]);

        // Named string keys double as parameter names, so the {requestId}
        // placeholder can be resolved by the interceptor (explicit pipeline
        // calls carry no reflection-derived parameter names).
        $call = fn() => $pipeline->call(
            [$service, 'charge'],
            ['requestId' => 'r9', 'amount' => 777],
            identity: 'Azera.Aop.Tests.Fixtures.AdvisedService::charge',
            advice: [Idempotent::class => $advice],
        );

        self::assertSame(['charged', 777], $call());
        self::assertSame(['charged', 777], $call());
        self::assertSame(1, $service->calls);
    }
}
