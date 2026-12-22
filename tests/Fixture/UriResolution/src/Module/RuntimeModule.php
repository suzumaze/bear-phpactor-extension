<?php

namespace Vendor\App\Module;

use BEAR\Resource\SchemeCollectionInterface;
use Ray\Di\AbstractModule;

class RuntimeModule extends AbstractModule
{
    protected function configure(): void
    {
        $this->bind(SchemeCollectionInterface::class)->toInstance(unserialize((string) getenv('SCHEMES')));
    }
}
