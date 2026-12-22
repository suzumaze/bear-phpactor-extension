<?php

namespace Vendor\App\Module;

use BEAR\Resource\SchemeCollectionInterface;
use Ray\Di\AbstractModule;
use Vendor\App\Provider\PrefixedSchemeCollectionProvider;

class AdminModule extends AbstractModule
{
    protected function configure(): void
    {
        $this->bind(SchemeCollectionInterface::class)->toProvider(PrefixedSchemeCollectionProvider::class);
    }
}
