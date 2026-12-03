<?php

declare(strict_types=1);

namespace Acme\Parity\Resource\App;

/**
 * Declares nothing of its own: onGet() and onPut() are Product's. qr-graph reads methods by reflection, so an
 * inherited method that declares something is listed under this resource; the extension reads own-class methods.
 */
class Sale extends Product
{
}
