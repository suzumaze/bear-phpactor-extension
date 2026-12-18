<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Util;

use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\TraitUseClause;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Util\ClassNameResolution;
use Suzumaze\BearPhpactor\Util\PhpClassDeclaration;

final class ClassNameResolutionTest extends TestCase
{
    public function testAnAliasIsFoundWithoutRegardToCase(): void
    {
        $class = PhpClassDeclaration::findInSource(
            "<?php\nnamespace Acme\\App\\Resource;\n\nuse Acme\\Traits\\SetPath;\nuse Acme\\Lib\\Base as Root;\n\n"
            . "class Child extends root\n{\n    use setPath;\n}\n",
        );
        self::assertNotNull($class);

        self::assertSame('Acme\\Lib\\Base', ClassNameResolution::resolve($class->classBaseClause->baseClass));
        self::assertSame(['Acme\\Traits\\SetPath'], $this->traitNames($class));
    }

    public function testAQualifiedNameStartingWithAnAliasInAnotherCase(): void
    {
        $class = PhpClassDeclaration::findInSource(
            "<?php\nnamespace Acme\\App;\n\nuse Acme\\Lib as Library;\n\nclass Child extends library\\Base {}\n",
        );
        self::assertNotNull($class);

        self::assertSame('Acme\\Lib\\Base', ClassNameResolution::resolve($class->classBaseClause->baseClass));
    }

    public function testWithoutAnAliasTheNameIsInTheCurrentNamespaceAndAFullyQualifiedNameIsKept(): void
    {
        $class = PhpClassDeclaration::findInSource(
            "<?php\nnamespace Acme\\App;\n\nclass Child extends Base\n{\n    use \\Acme\\T\\Own;\n    use Local;\n}\n",
        );
        self::assertNotNull($class);

        self::assertSame('Acme\\App\\Base', ClassNameResolution::resolve($class->classBaseClause->baseClass));
        self::assertSame(['Acme\\T\\Own', 'Acme\\App\\Local'], $this->traitNames($class));
    }

    public function testAnAliasThatOnlyDiffersInCaseIsNotConfusedWithAnotherImport(): void
    {
        $class = PhpClassDeclaration::findInSource(
            "<?php\nnamespace Acme\\App;\n\nuse Acme\\A\\Thing;\nuse Acme\\B\\Other;\n\nclass Child extends Thing {}\n",
        );
        self::assertNotNull($class);

        self::assertSame('Acme\\A\\Thing', ClassNameResolution::resolve($class->classBaseClause->baseClass));
    }

    /** @return list<string> */
    private function traitNames(ClassDeclaration $class): array
    {
        $names = [];
        foreach ($class->classMembers->classMemberDeclarations as $member) {
            if (!$member instanceof TraitUseClause) {
                continue;
            }
            foreach ($member->traitNameList->getElements() as $name) {
                if ($name instanceof QualifiedName) {
                    $names[] = (string) ClassNameResolution::resolve($name);
                }
            }
        }

        return $names;
    }
}
