<?php

namespace BEAR\Resource\Module;

use BEAR\Resource\SchemeCollectionInterface;
use Ray\Di\AbstractModule;

class ResourceClientModule extends AbstractModule
{
    protected function configure(): void
    {
        $this->bind(SchemeCollectionInterface::class)->toProvider(SchemeCollectionProvider::class);
    }
}
