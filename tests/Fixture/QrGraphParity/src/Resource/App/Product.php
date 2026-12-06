<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\App;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

#[Cacheable(expirySecond: 30)]
class Product extends ResourceObject
{
    #[Embed(rel: 'stock', src: 'app://self/product/stock{?code}')]
    #[Embed(rel: 'list', src: '/products{?q}')]
    #[DependsOn(uri: 'app://self/product/stock')]
    public function onGet(string $code = ''): static
    {
        return $this;
    }

    #[Refresh(uri: 'app://self/product/stock{?code}')]
    public function onPut(string $code = ''): static
    {
        return $this;
    }
}
