<?php

declare(strict_types=1);

namespace Azera\Aop\Tests\Fixtures;

/**
 * Subclass that declares nothing of its own.
 *
 * `Advised` is an interface, so the engine inherits it and `AppContext::build()`
 * treats this class as advised. The proxy generator must agree, or the advice
 * on the inherited methods is silently dropped.
 */
class AdvisedServiceSubclass extends AdvisedService
{
}
