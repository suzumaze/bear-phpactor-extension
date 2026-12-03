<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\App\Product;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\Resource\ResourceObject;

#[Cacheable('short')]
class Stock extends ResourceObject
{
    public function onGet(string $code = ''): static
    {
        return $this;
    }
}
