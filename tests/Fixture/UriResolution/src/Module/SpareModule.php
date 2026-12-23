<?php

namespace Vendor\App\Module;

use BEAR\Resource\SchemeCollectionInterface;
use Ray\Di\AbstractModule;
use Vendor\App\Provider\PrefixedSchemeCollectionProvider;

class SpareModule extends AbstractModule
{
    protected function configure(): void
    {
        // Nothing asks for this name, so it does not change how a URI is resolved.
        $this->bind(SchemeCollectionInterface::class)->annotatedWith('spare')
            ->toProvider(PrefixedSchemeCollectionProvider::class);
    }
}
