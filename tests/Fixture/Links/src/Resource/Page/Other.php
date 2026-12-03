<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\ResourceObject;

class Other extends ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
