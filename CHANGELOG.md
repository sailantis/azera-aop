# Changelog

All notable changes to `sailantis/azera-aop` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.7.0] - 2026-12-02

Install with `composer require`. This **minor** release follows
`sailantis/azera-framework` 0.7.0, whose AOP engine replaced the interception model
with a single invocation object.

**Every interceptor in this package changed signature.** They now implement
`intercept(Invocation $invocation, callable $next): mixed` instead of receiving
`(object $target, ReflectionMethod $method, array $args, callable $next)`, and they
read their advice from the invocation rather than by instantiating attributes. The
advice attributes themselves are unchanged, so templates and `#[...]` annotations
need no edits — only code that calls an interceptor directly, or implements a custom
one, needs migrating. See `azera-framework`'s [UPGRADING guide](https://github.com/sailantis/azera-framework/blob/main/docs/UPGRADING.md).

### Changed

- **Interceptors implement `intercept(Invocation $invocation, callable $next): mixed`.**
  Advice is taken from `$invocation->advice(...)`, parameters from
  `$invocation->parameterNames`, and rate-limit, idempotency and bulkhead keys use
  invocation parameter names rather than reflection.
- **Arguments retain reference semantics.** In-place changes to `$invocation->args`
  reach the called method.
- **A missing advice attribute is a wiring error.** Each interceptor throws a
  `LogicException` naming the attribute and the method instead of silently skipping.
- Requires `sailantis/azera-framework` **0.7.0**.

## [0.4.2] - 2026-11-16

First tagged release. Version numbers follow `sailantis/azera-framework`, because
these interceptors extend the framework's AOP engine and may need to track its
minor releases.

### Added

- `Azera\Aop\Advice\Audit` + `AuditInterceptor` — structured audit records to a PSR-3 logger.
- `Azera\Aop\Advice\Throttle` + `ThrottleInterceptor` — method-level rate limiting via `RateLimiter` and PSR-16.
- `Azera\Aop\Advice\Authorize` + `AuthorizeInterceptor` — role/ability checks via `azera-auth`'s `Gate`.
- `Azera\Aop\Advice\Validate` + `ValidateInterceptor` — runs a validation rule set against method arguments.
- `Azera\Aop\Advice\CircuitBreaker` + `CircuitBreakerInterceptor` — open/half-open/closed state via PSR-16.
- `Azera\Aop\Advice\Idempotent` + `IdempotentInterceptor` — request-id → result caching.
- `Azera\Aop\Advice\Bulkhead` + `BulkheadInterceptor` — concurrency limit via a counting cache key.
- `Azera\Aop\Advice\Trace` + `TraceInterceptor` — span start/end/duration around the method.

[Unreleased]: https://github.com/sailantis/azera-aop/compare/v0.7.0...HEAD
[0.7.0]: https://github.com/sailantis/azera-aop/releases/tag/v0.7.0
[0.4.2]: https://github.com/sailantis/azera-aop/releases/tag/v0.4.2
