<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\App;

use BEAR\RepositoryModule\Annotation\HttpCache;
use BEAR\Resource\ResourceObject;

#[HttpCache(maxAge: 60)]
class Products extends ResourceObject
{
    public function onGet(string $q = ''): static
    {
        return $this;
    }
}
