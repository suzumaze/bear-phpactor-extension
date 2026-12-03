<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use Acme\Links\Support\ResponseWriter;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Opaque extends ResourceObject
{
    public function __construct(private ResponseWriter $writer)
    {
    }

    #[Link(rel: 'goOpaqueNext', href: 'page://self/items')]
    public function onPost(): static
    {
        ($this->writer)($this, Code::OK, '/items');

        return $this;
    }
}
