<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Split extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/split', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/split')]
    public function onPost(): static
    {
        $this->headers['Location'] = '/done';
        $this->seeOther();

        return $this;
    }

    private function seeOther(): void
    {
        $this->code = Code::SEE_OTHER;
    }
}
