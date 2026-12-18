<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\Page;

use BEAR\Resource\ResourceObject;

/**
 * Has no onGet(): qr-graph has nothing to invalidate on a write, so the dump leaves the class bare.
 */
class Contact extends ResourceObject
{
    public function onPost(): static
    {
        return $this;
    }
}
