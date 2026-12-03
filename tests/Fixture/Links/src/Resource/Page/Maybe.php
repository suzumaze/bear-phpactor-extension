<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Maybe extends ResourceObject
{
    #[Link(rel: 'goMaybeAgain', href: 'page://self/maybe')]
    public function onPost(bool $leave = false): static
    {
        if ($leave) {
            $this->code = Code::SEE_OTHER;
            $this->headers['Location'] = '/items';
        }

        return $this;
    }

    #[Link(rel: 'doMaybe', href: 'page://self/maybe', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }
}
