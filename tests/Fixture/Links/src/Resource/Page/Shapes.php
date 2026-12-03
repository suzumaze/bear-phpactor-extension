<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Shapes extends ResourceObject
{
    #[Link(rel: 'pos', href: 'page://self/shapes', method: 'post')]
    #[Link(rel: 'fq', href: 'page://self/done'), Link(rel: 'grouped', href: 'page://self/done')]
    #[Link(href: 'page://self/done')]
    #[Link(['rel' => 'legacy', 'href' => 'page://self/done', 'method' => 'get'])]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'afterPost', href: 'page://self/done')]
    public function onPost(): static
    {
        return $this;
    }
}
