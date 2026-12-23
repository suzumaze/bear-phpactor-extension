<?php

namespace Vendor\App\Module;

use BEAR\Package\Module\ImportAppModule;
use Ray\Di\AbstractModule;

class ImportModule extends AbstractModule
{
    protected function configure(): void
    {
        $this->override(new ImportAppModule());
    }
}
