<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\Page;

use BEAR\RepositoryModule\Annotation\CacheableResponse;
use BEAR\Resource\ResourceObject;

class Feed extends ResourceObject
{
    #[CacheableResponse]
    public function onGet(): static
    {
        return $this;
    }

    public function onPost(): static
    {
        return $this;
    }
}
