<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Dynamic extends ResourceObject
{
    public function onPost(string $returnTo = '/'): static
    {
        $this->code = Code::SEE_OTHER;
        $this->headers['Location'] = $this->safeReturnTo($returnTo);

        return $this;
    }

    private function safeReturnTo(string $returnTo): string
    {
        return str_starts_with($returnTo, '/') ? $returnTo : '/';
    }
}
