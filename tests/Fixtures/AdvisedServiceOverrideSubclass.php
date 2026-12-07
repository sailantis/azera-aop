<?php

declare(strict_types=1);

namespace Azera\Aop\Tests\Fixtures;

/**
 * Subclass that overrides one advised method without carrying any advice.
 *
 * Pins the boundary of inherited-method collection: the override must NOT be
 * intercepted (it declares no advice), while a method it merely inherits must
 * still be.
 */
class AdvisedServiceOverrideSubclass extends AdvisedService
{
    public function doThing(int $x): int
    {
        return 999;
    }
}
