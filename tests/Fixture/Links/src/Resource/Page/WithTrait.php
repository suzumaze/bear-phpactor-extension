<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use Acme\Links\Support\Footer;
use BEAR\Resource\ResourceObject;

class WithTrait extends ResourceObject
{
    use Footer;

    public function onPost(): static
    {
        return $this;
    }
}
