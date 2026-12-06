<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\Statement\TraitDeclaration;

/**
 * Where {@see StaticConstantExpression} finds the classes and traits that hold the constants it reads.
 *
 * Whatever implements this decides which files may be read, and keeps track of the ones that were, so that
 * a result built from them can be refreshed when one changes. A null answer means "not read": the class or
 * trait does not exist, is not a class (an interface, an enum), or lies outside what may be read.
 */
interface ConstantHolders
{
    public function classNamed(string $fqn): ?ClassDeclaration;

    public function traitNamed(string $fqn): ?TraitDeclaration;
}
