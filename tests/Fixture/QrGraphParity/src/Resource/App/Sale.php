<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\App;

/**
 * Declares nothing of its own: onGet() and onPut() are Product's, and so are their attributes. Product's class
 * attribute #[Cacheable] is not: PHP reflection does not return a parent's class attributes.
 */
class Sale extends Product
{
}
