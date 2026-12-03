<?php

declare(strict_types=1);

namespace Acme\Links\Resource\Page;

use BEAR\Resource\Annotation\Link;
use BEAR\Resource\Code;
use BEAR\Resource\ResourceObject;

class Contact extends ResourceObject
{
    #[Link(rel: 'doSubmit', href: 'page://self/contact', method: 'post')]
    public function onGet(): static
    {
        return $this;
    }

    #[Link(rel: 'goContactAgain', href: 'page://self/contact')]
    public function onPost(string $email = ''): static
    {
        if ($email === '') {
            return $this->reject();
        }

        $this->code = Code::SEE_OTHER;
        $this->headers['Location'] = '/contact/complete?ticketId=' . rawurlencode($email);

        return $this;
    }

    private function reject(): static
    {
        $this->code = Code::BAD_REQUEST;

        return $this;
    }
}
