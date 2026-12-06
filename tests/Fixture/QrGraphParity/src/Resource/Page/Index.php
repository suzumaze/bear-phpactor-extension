<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\Page;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

#[CacheableResponse]
class Index extends ResourceObject
{
    #[Embed(rel: 'product', src: 'app://self/product{?code}')]
    #[DependsOn(uri: 'app://self/products')]
    public function onGet(): static
    {
        return $this;
    }
}
