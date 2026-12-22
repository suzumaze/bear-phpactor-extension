<?php

namespace Vendor\App\Module;

use BEAR\Package\AbstractAppModule;
use BEAR\Resource\Module\ResourceClientModule;

class AppModule extends AbstractAppModule
{
    protected function configure(): void
    {
        $this->install(new ResourceClientModule());
    }
}
