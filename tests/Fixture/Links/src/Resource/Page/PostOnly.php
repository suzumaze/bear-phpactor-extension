<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class PostOnly extends ResourceObject
{
    #[Link(rel: 'goTop', href: 'page://self/')]
    public function onPost(): static
    {
        return $this;
    }
}
