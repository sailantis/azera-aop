# azera-aop

AOP companion for the [Azera framework](../azera-framework).

The framework ships the AOP engine (`ProxyFactory`, `Pipeline`, `Advice`, `InterceptorInterface`, `Advised`) plus 4 built-in advices (`Transactional`, `Cache`, `Retry`, `Log`). This package provides the long-tail cross-cutting concerns that don't belong in core:

- `Azera\Aop\Advice\Audit` + `AuditInterceptor` — structured audit records to a PSR-3 logger.
- `Azera\Aop\Advice\Throttle` + `ThrottleInterceptor` — method-level rate limiting via `RateLimiter` + PSR-16.
- `Azera\Aop\Advice\Authorize` + `AuthorizeInterceptor` — role/ability checks via `azera-auth`'s `Gate`.
- `Azera\Aop\Advice\Validate` + `ValidateInterceptor` — run a validation rule set against method args.
- `Azera\Aop\Advice\CircuitBreaker` + `CircuitBreakerInterceptor` — open/half-open/closed via PSR-16.
- `Azera\Aop\Advice\Idempotent` + `IdempotentInterceptor` — request-id → result caching (payments).
- `Azera\Aop\Advice\Bulkhead` + `BulkheadInterceptor` — concurrency limit via counting cache key.
- `Azera\Aop\Advice\Trace` + `TraceInterceptor` — span start/end/duration around the method.

## Installation

```bash
composer require sailantis/azera-aop
```

Optional companions, needed only by the interceptors that delegate to them:

| Interceptor | Requires |
|---|---|
| `AuthorizeInterceptor` | `sailantis/azera-auth` (provides `Gate`) |
| `ThrottleInterceptor`, `IdempotentInterceptor`, `BulkheadInterceptor`, `CircuitBreakerInterceptor` | a PSR-16 cache; `sailantis/azera-cache` provides the backends |

Each is an independent attribute + interceptor pair. Register with `AppContext::registerInterceptor($adviceClass, $interceptor)` and mark services with the `Azera\Aop\Advised` interface:

```php
use Azera\Aop\Advised;
use Azera\Aop\Advice\Throttle;

class BillingService implements Advised
{
    #[Throttle(key: 'charge:{orderId}', max: 10, per: 60)]
    public function charge(string $orderId, int $amount): array { /* … */ }
}
```

`Advised` is a marker **interface**, not a class attribute: the engine inherits it, so a subclass of an advised service keeps its advice without re-declaring anything. An overridden method without an advice attribute is not intercepted; methods it merely inherits still are.

These interceptors require matching advice on each invocation; constructor defaults are
not used. If advice is missing (for example, `Pipeline::call()` without `advice:`), they
throw a `LogicException` naming the required attribute.

For an explicit `Pipeline::call()`, pass the advice map and provide arguments as
**named keys** matching the wrapped callable's parameter names. These names also resolve
placeholders such as `{userId}`:

```php
use Azera\Aop\Pipeline;
use Azera\Aop\Advice\Throttle;
use Azera\Aop\Interceptor\ThrottleInterceptor;

$result = (new Pipeline([new ThrottleInterceptor($limiter)]))
    ->call(
        fn(int $userId) => $service->callApi($userId),
        ['userId' => 5],          // spread as named argument $userId
        identity: 'api.call',
        advice: [Throttle::class => new Throttle(key: 'api:{userId}', max: 100, per: 60)],
    );
```

A placeholder without a matching argument (such as one used with positional arguments)
throws a `LogicException` naming the missing parameter instead of sharing one bucket across
callers.

The proxy path (`Advised` and `registerInterceptor()`) needs no explicit advice map;
parameter names are embedded in the generated class.

Notes:

- Throttle, idempotent, and bulkhead placeholders use invocation parameter names. Generated
  proxies embed them; explicit calls must provide matching named arguments.
- Arguments retain reference semantics, so in-place changes to `$invocation->args` reach
  the wrapped call.

## License

MIT.