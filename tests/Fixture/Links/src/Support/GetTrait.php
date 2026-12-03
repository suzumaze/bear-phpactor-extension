<?php

declare(strict_types=1);

namespace Acme\Links\Support;

use BEAR\Resource\Annotation\Link;

trait GetTrait
{
    #[Link(rel: 'fromTrait', href: 'page://self/done')]
    public function onGet(): static
    {
        return $this;
    }
}
