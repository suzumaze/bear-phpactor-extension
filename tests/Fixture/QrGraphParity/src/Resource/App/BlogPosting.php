<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\App;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

#[Cacheable(expirySecond: 60)]
class BlogPosting extends ResourceObject
{
    #[Link(rel: 'collection', href: 'app://self/products')]
    public function onGet(): static
    {
        return $this;
    }

    public function onPost(): static
    {
        return $this;
    }

    #[Purge(uri: 'app://self/products')]
    public function onDelete(): static
    {
        return $this;
    }
}
