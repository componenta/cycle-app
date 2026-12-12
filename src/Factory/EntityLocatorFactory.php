<?php

declare(strict_types=1);

namespace Componenta\Cycle\App\Factory;

use Componenta\Config\ContainerValue;
use Componenta\Cycle\App\Locator\EntityLocator;

final class EntityLocatorFactory
{
    public function __invoke(ContainerValue $container): EntityLocator
    {
        return new EntityLocator();
    }
}