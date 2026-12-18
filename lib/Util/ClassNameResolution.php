<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

use Microsoft\PhpParser\Node\QualifiedName;

/**
 * The fully qualified name of a class-like name as PHP resolves it.
 *
 * `QualifiedName::getResolvedName()` looks an import alias up with its exact case, but PHP compares class names and
 * the aliases of `use` declarations without regard to case: after `use Acme\Traits\SetPath;`, `use setPath;` in a
 * class names `Acme\Traits\SetPath`, while the parser resolves it into the current namespace. This asks the parser
 * first and, when that fell back to the namespace, looks the alias up again without regard to case.
 */
final class ClassNameResolution
{
    private function __construct()
    {
    }

    /** The name without a leading backslash, or null when it does not name a class (a `use` clause, for one) */
    public static function resolve(QualifiedName $name): ?string
    {
        $resolved = $name->getResolvedName();
        if ($resolved === null) {
            return null;
        }
        $text = ltrim((string) $resolved, '\\');
        if (
            $name->isFullyQualifiedName()
            || $name->isRelativeName()
            || in_array(strtolower($text), ['self', 'static', 'parent'], true)
        ) {
            return $text;
        }

        $contents = $name->getFileContents();
        $parts = $name->getNameParts();
        $first = $parts[0]->getText($contents);
        [$imports] = $name->getImportTablesForCurrentScope();
        if (isset($imports[$first])) {
            return $text;
        }
        foreach ($imports as $alias => $target) {
            if (strcasecmp((string) $alias, (string) $first) === 0) {
                $target->addNameParts(array_slice($parts, 1), $contents);

                return ltrim((string) $target, '\\');
            }
        }

        return $text;
    }
}
