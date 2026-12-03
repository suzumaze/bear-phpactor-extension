<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\ResourceObject;

class Norel extends ResourceObject
{
    /**
     * @Link(rel="fromDoc", href="page://self/done")
     */
    public function onGet(): static
    {
        return $this;
    }
}
