<?php

declare(strict_types=1);

namespace Acme\Links\Support;

use BEAR\Resource\ResourceObject;

final class ResponseWriter
{
    public function __invoke(ResourceObject $ro, int $code, string $location): void
    {
        $ro->code = $code;
        $ro->headers['Location'] = $location;
    }
}
