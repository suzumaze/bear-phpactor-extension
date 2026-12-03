<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Choice extends ResourceObject
{
    public function onPost(bool $browser = false): static
    {
        $this->code = $browser ? Code::SEE_OTHER : Code::CREATED;
        $this->headers['Location'] = $browser ? '/items' : '/item?itemId=1';

        return $this;
    }
}
