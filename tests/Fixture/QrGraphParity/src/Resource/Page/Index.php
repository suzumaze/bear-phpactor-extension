<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\Page;

use Acme\Parity\Layout\ContentPage;
use Acme\Parity\Routes;
use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

#[CacheableResponse]
#[ContentPage]
class Index extends ResourceObject
{
    #[Embed(rel: 'product', src: 'app://self/product{?code}')]
    #[Embed(rel: 'stock', src: Routes::STOCK . '{?code}')]
    #[DependsOn(uri: 'app://self/products')]
    #[DependsOn(uri: Routes::STOCK)]
    public function onGet(): static
    {
        return $this;
    }
}
