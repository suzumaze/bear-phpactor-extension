<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\Page;

use BEAR\RepositoryModule\Annotation\DonutCache;
use BEAR\Resource\ResourceObject;

#[DonutCache]
class Donut extends ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
