<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Twice extends ResourceObject
{
    public function onPost(): static
    {
        $this->code = Code::SEE_OTHER;
        $this->headers['Location'] = '/redirecting';

        return $this;
    }
}
