<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Arr extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/arr', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/arr')]
    public function onPost(): static
    {
        $this->code = Code::SEE_OTHER;
        $this->headers = ['Location' => '/done'];

        return $this;
    }
}
