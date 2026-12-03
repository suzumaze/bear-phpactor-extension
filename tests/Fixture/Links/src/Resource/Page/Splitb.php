<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Splitb extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/splitb', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/splitb')]
    public function onPost(): static
    {
        $this->code = Code::SEE_OTHER;
        $this->to('/done');

        return $this;
    }

    private function to(string $path): void
    {
        $this->headers['Location'] = $path;
    }
}
