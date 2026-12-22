<?php

namespace Vendor\App\Module;

use BEAR\Package\Module\ImportAppModule;
use BEAR\Resource\SchemeCollectionInterface;
use Ray\Di\AbstractModule;
use Vendor\App\Provider\PrefixedSchemeCollectionProvider;

class TenantModule extends AbstractModule
{
    protected function configure(): void
    {
        $this->bind(SchemeCollectionInterface::class)->annotatedWith('original')
            ->toProvider(PrefixedSchemeCollectionProvider::class);
        $this->install(new ImportAppModule());
    }
}
