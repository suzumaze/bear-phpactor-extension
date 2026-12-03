<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Tried extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/tried', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/tried')]
    public function onPost(): static
    {
        try {
            $this->check();
            $this->code = Code::SEE_OTHER;
            $this->headers['Location'] = '/done';
        } catch (\RuntimeException) {
            $this->body = ['error' => 1];
        }

        return $this;
    }

    private function check(): void
    {
        throw new \RuntimeException('x');
    }
}
