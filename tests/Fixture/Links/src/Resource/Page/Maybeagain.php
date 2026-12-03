<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Maybeagain extends ResourceObject
{
    public function onGet(bool $leave = false): static
    {
        if ($leave) {
            $this->code = Code::SEE_OTHER;
            $this->headers['Location'] = '/done';
        }

        return $this;
    }

    public function onPost(): static
    {
        $this->code = Code::SEE_OTHER;
        $this->headers['Location'] = '/maybeagain';

        return $this;
    }
}
