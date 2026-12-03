<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page\Contact;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Complete extends ResourceObject
{
    #[Link(rel: 'goTop', href: 'page://self/')]
    public function onGet(string $ticketId = ''): static
    {
        return $this;
    }
}
