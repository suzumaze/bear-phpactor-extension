<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Items extends ResourceObject
{
    #[Link(rel: 'goItem', href: 'page://self/item{?itemId}')]
    #[Link(rel: 'goTop', href: 'page://self/')]
    public function onGet(): static
    {
        return $this;
    }
}
