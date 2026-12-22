<?php

namespace BEAR\Package\Module;

use BEAR\Resource\Module\SchemeCollectionProvider;
use BEAR\Resource\SchemeCollectionInterface;
use Ray\Di\AbstractModule;

class ImportAppModule extends AbstractModule
{
    protected function configure(): void
    {
        $this->bind(SchemeCollectionInterface::class)->annotatedWith('original')
            ->toProvider(SchemeCollectionProvider::class);
        $this->bind(SchemeCollectionInterface::class)->toProvider(ImportSchemeCollectionProvider::class);
    }
}
