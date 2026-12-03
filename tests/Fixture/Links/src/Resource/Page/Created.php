<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Created extends ResourceObject
{
    public function onPost(string $itemId = '1'): static
    {
        $this->code = Code::CREATED;
        $this->headers['location'] = sprintf('/item?itemId=%s', $itemId);

        return $this;
    }
}
