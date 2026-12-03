<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Twicecalled extends ResourceObject
{
    #[Link(rel: 'do', href: 'page://self/twicecalled', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goRetry', href: 'page://self/twicecalled')]
    public function onPost(bool $a = false): static
    {
        if ($a) {
            $this->go('/done');
        } else {
            $this->go('/other');
        }

        return $this;
    }

    private function go(string $path): void
    {
        $this->code = Code::SEE_OTHER;
        $this->headers['Location'] = $path;
    }
}
