<?php

declare(strict_types=1);

namespace Azera\Aop\Tests;

use Azera\Aop\Advice\Audit;
use Azera\Aop\Advice\Throttle;
use Azera\Aop\Interceptor\AuditInterceptor;
use Azera\Aop\Interceptor\ThrottleException;
use Azera\Aop\Interceptor\ThrottleInterceptor;
use Azera\AppContext;
use Azera\Cache\ArrayCache;
use Azera\Security\RateLimiter;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Proxy-path tests: the package's advices applied to a real service through
 * `AppContext::get()`, not through a hand-built `Invocation`.
 *
 * `InterceptorsTest` constructs `Invocation` objects itself, which proves each
 * interceptor in isolation but would pass even if no proxy were ever generated.
 * These tests exercise reflection, proxy generation, and the embedded advice
 * arguments, which is the only place a subclass regression shows up.
 */
final class AdvisedServiceProxyTest extends TestCase
{
    protected function setUp(): void
    {
        AppContext::reset();
    }

    protected function tearDown(): void
    {
        AppContext::reset();
    }

    /**
     * @param array<class-string, callable> $interceptors
     */
    private function context(array $interceptors): AppContext
    {
        $ctx = AppContext::instance();
        $ctx->setAopCacheDir(sys_get_temp_dir() . '/azera_aop_pkg_' . getmypid());
        $ctx->registerInterceptors($interceptors);

        return $ctx;
    }

    /**
     * `Advised` is an interface, so the engine inherits it. The proxy generator
     * must agree, or a subclass of an advised service silently loses its advice.
     */
    public function testSubclassOfAdvisedClassIsProxied(): void
    {
        $ctx = $this->context([
            Audit::class => fn() => new AuditInterceptor($this->logger()),
        ]);

        $base     = $ctx->get(Fixtures\AdvisedService::class);
        $subclass = $ctx->get(Fixtures\AdvisedServiceSubclass::class);

        self::assertTrue(is_subclass_of($base, Fixtures\AdvisedService::class));
        self::assertTrue(
            is_subclass_of($subclass, Fixtures\AdvisedServiceSubclass::class),
            'a subclass inherits `Advised`, so it must still be proxied',
        );
    }

    /**
     * An override without advice is left alone; an inherited method keeps its
     * advice. Both are served by the same generated proxy, so this pins the
     * boundary that including inherited methods could otherwise blur.
     */
    public function testInheritedMethodKeepsItsAdviceButAnOverrideWithoutAdviceDoesNot(): void
    {
        $logger = $this->logger();
        $ctx    = $this->context([
            Audit::class    => fn() => new AuditInterceptor($logger),
            Throttle::class => fn() => new ThrottleInterceptor(new RateLimiter(new ArrayCache())),
        ]);

        $service = $ctx->get(Fixtures\AdvisedServiceOverrideSubclass::class);

        // `doThing` is overridden in the subclass without the #[Audit] attribute.
        self::assertSame(999, $service->doThing(2));
        self::assertSame([], $logger->records, 'an override without advice must not be intercepted');

        // `callApi` is inherited, with #[Throttle(max: 2)] still on it.
        $service->callApi(7);
        $service->callApi(7);

        $this->expectException(ThrottleException::class);
        $service->callApi(7);
    }

    /**
     * The advice arguments live in the generated source, so a bad bake shows up
     * only on the proxy path. Throttle's `{userId}` placeholder additionally
     * proves the parameter names are embedded correctly.
     */
    public function testThrottlePlaceholderResolvesOnTheProxyPath(): void
    {
        $ctx = $this->context([
            Throttle::class => fn() => new ThrottleInterceptor(new RateLimiter(new ArrayCache())),
        ]);

        $service = $ctx->get(Fixtures\AdvisedService::class);

        $service->callApi(5);
        $service->callApi(5);

        $this->expectException(ThrottleException::class);
        $service->callApi(5);
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger
        {
            /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}
