<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Relhref extends ResourceObject
{
    #[Link(rel: 'goRel', href: '/done')]
    public function onGet(): static
    {
        return $this;
    }
}
