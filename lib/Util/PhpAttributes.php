<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

use Microsoft\PhpParser\Node\Attribute;
use Microsoft\PhpParser\Node\DelimitedList;
use Microsoft\PhpParser\Node\MethodDeclaration;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;

/** The attributes written on a class or a method, in source order */
final class PhpAttributes
{
    private function __construct()
    {
    }

    /** @return iterable<Attribute> */
    public static function of(ClassDeclaration|MethodDeclaration $declaration): iterable
    {
        foreach (is_array($declaration->attributes) ? $declaration->attributes : [] as $group) {
            foreach ($group->getChildNodes() as $list) {
                if (!$list instanceof DelimitedList) {
                    continue;
                }
                foreach ($list->getElements() as $attribute) {
                    if ($attribute instanceof Attribute) {
                        yield $attribute;
                    }
                }
            }
        }
    }
}
