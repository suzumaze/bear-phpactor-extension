<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Account extends ResourceObject
{
    #[Link(rel: 'goAccountDone', href: 'page://self/items')]
    public function onPost(): static
    {
        // 200 のまま Location を書く応答は、リンクを追うクライアントには追われない
        $this->code = Code::OK;
        $this->headers['Location'] = '/items';

        return $this;
    }
}
