<?php

namespace Vendor\App\Module;

use BEAR\Resource\FactoryInterface;
use Ray\Di\AbstractModule;
use Vendor\App\Provider\TenantFactory;

class FactoryModule extends AbstractModule
{
    protected function configure(): void
    {
        $this->bind(FactoryInterface::class)->to(TenantFactory::class);
    }
}
