<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Konst extends ResourceObject
{
    private const LOCATION = 'Location';

    #[Link(rel: 'do', href: 'page://self/konst', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/konst')]
    public function onPost(): static
    {
        $this->code = Code::CREATED;
        $this->headers[self::LOCATION] = '/done';

        return $this;
    }
}
