<?php

declare(strict_types=1);

namespace Acme\Parity\Layout;

use Attribute;
use BEAR\Resource\Annotation\AbstractResourceLayout;

#[Attribute(Attribute::TARGET_CLASS)]
final class ContentPage extends AbstractResourceLayout
{
    private const SHOP = 'app://self/';

    public const EMBED = [
        'products' => self::SHOP . 'products{?q}',
        'contact' => '/contact',
    ];
}
