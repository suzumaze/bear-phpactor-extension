<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\App;

use BEAR\RepositoryModule\Annotation\DependsOn;

/**
 * Overrides onGet() without the #[Embed] attributes: Product's do not apply. Its #[DependsOn] still does, because
 * PHP (and the cache) reads it on every onGet() up the chain. onPut() is Product's.
 */
class Offer extends Product
{
    #[DependsOn(uri: 'app://self/products')]
    public function onGet(string $code = ''): static
    {
        return $this;
    }
}
