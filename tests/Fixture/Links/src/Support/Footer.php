<?php

declare(strict_types=1);

namespace Acme\Links\Support;

trait Footer
{
    public function onGet(): static
    {
        return $this;
    }
}
