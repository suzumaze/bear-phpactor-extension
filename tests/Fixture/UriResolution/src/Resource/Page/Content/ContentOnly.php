<?php

namespace Vendor\App\Resource\Page\Content;

use BEAR\Resource\ResourceObject;

class ContentOnly extends ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
