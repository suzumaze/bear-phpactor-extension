<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Both extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/both', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/both')]
    public function onPost(string $a = ''): static
    {
        if ($a !== '') {
            $this->code = Code::SEE_OTHER;
            $this->headers['Location'] = '/done';
        } else {
            $this->headers['Location'] = '/other';
        }

        return $this;
    }
}
