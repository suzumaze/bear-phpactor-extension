<?php

declare(strict_types=1);

namespace Acme\Links\Support;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

abstract class AbstractUpload extends ResourceObject
{
    abstract protected function title(): string;

    #[Link(rel: 'goItems', href: 'page://self/items')]
    public function onGet(): static
    {
        return $this;
    }
}
