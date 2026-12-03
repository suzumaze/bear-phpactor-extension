<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Done extends ResourceObject
{
    #[Link(rel: 'goHome', href: 'page://self/')]
    public function onGet(): static
    {
        return $this;
    }
}
