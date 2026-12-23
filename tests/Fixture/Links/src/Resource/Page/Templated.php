<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Templated extends ResourceObject
{
    #[Link(rel: 'goByQuery', href: 'page://self/item?itemId={id}')]
    #[Link(rel: 'goRelative', href: '/item?itemId={id}')]
    #[Link(rel: 'goByPath', href: 'page://self/{name}?itemId={id}')]
    public function onGet(): static
    {
        $this->body = ['id' => 1, 'name' => 'item'];

        return $this;
    }
}
