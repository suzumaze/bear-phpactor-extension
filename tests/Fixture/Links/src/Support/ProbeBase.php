<?php

declare(strict_types=1);

namespace Acme\Links\Support;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

abstract class ProbeBase extends ResourceObject
{
    #[Link(rel: 'fromBase', href: 'page://self/done')]
    public function onGet(): static
    {
        return $this;
    }
}
