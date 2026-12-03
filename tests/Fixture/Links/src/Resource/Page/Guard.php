<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Guard extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/guard', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/guard')]
    public function onPost(string $ok = ''): static
    {
        if ($ok === '') {
            return $this;
        }

        $this->code = Code::SEE_OTHER;
        $this->headers['Location'] = '/done';

        return $this;
    }
}
