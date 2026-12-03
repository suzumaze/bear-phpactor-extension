<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Crawled extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/crawled', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/crawled')]
    #[Link(rel: 'items', crawl: 'all', href: 'page://self/done')]
    public function onPost(bool $leave = false): static
    {
        if ($leave) {
            $this->code = Code::SEE_OTHER;
            $this->headers['Location'] = '/done';
        }

        return $this;
    }
}
