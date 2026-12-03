<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[Link(rel: 'goItems', href: 'page://self/items')]
    #[Link(rel: 'doDelete', href: 'page://self/item{?itemId}', method: 'delete')]
    public function onGet(string $itemId = ''): static
    {
        return $this;
    }

    public function onDelete(string $itemId): static
    {
        $this->backToItems();

        return $this;
    }

    private function backToItems(): void
    {
        $this->code = Code::SEE_OTHER;
        $this->headers['Location'] = '/items';
    }
}
