<?php

namespace Vendor\App\Resource\Page\Admin;

use BEAR\Resource\ResourceObject;

class AdminOnly extends ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
