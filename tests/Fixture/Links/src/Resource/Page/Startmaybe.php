<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Startmaybe extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/maybeagain', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }
}
