<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Index extends ResourceObject
{
    private const TARGET = 'page://self/items';

    #[Link(rel: 'goContact', href: 'page://self/contact')]
    #[Link(rel: 'goItems', href: 'page://self/items')]
    #[Link(rel: 'goItem', href: 'page://self/item{?itemId}')]
    #[Link(rel: 'goCsv', href: 'page://self/upload/csv')]
    #[Link(rel: 'goNowhere', href: 'page://self/nowhere')]
    #[Link(rel: 'goDynamic', href: self::TARGET)]
    #[Link(rel: 'goWrite', href: 'page://self/write')]
    #[Link(rel: 'doWrite', href: 'page://self/write', method: 'put')]
    #[Link(rel: 'goPostOnly', href: 'page://self/post-only')]
    #[Link(rel: 'goTraits', href: 'page://self/with-trait')]
    #[Link(rel: 'doAccount', href: 'page://self/account', method: 'post')]
    #[Link(rel: 'doCreate', href: 'page://self/created', method: 'post')]
    #[Link(rel: 'doMaybe', href: 'page://self/maybe', method: 'post')]
    #[Link(rel: 'doChoice', href: 'page://self/choice', method: 'post')]
    #[Link(rel: 'doTwice', href: 'page://self/twice', method: 'post')]
    #[Link(rel: 'doOpaque', href: 'page://self/opaque', method: 'post')]
    #[Link(rel: 'doDynamic', href: 'page://self/dynamic', method: 'post')]
    #[Link(rel: 'doDelete', href: 'page://self/item{?itemId}', method: 'delete')]
    #[Link(rel: 'products', crawl: 'everything', href: 'page://self/items')]
    public function onGet(): static
    {
        return $this;
    }
}
