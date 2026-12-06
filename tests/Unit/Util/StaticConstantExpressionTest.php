<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Util;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\Statement\TraitDeclaration;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Util\ConstantEvaluation;
use Suzumaze\BearPhpactor\Util\ConstantHolders;
use Suzumaze\BearPhpactor\Util\PhpClassDeclaration;
use Suzumaze\BearPhpactor\Util\StaticConstantExpression;

/**
 * Expressions of constants are read from their syntax. What is not on the list is refused with a reason, never
 * evaluated differently from PHP.
 */
final class StaticConstantExpressionTest extends TestCase
{
    private const HOLDERS = [
        'Acme\\Base' => <<<'PHP'
<?php
namespace Acme;

class Base
{
    public const HOST = 'app://self';
    public const PATH = self::HOST . '/items?type=';
    public const TYPE = 'main';
    public const EMBED = ['dup' => 'base-dup', 'first' => 'base-first'];
    private const SECRET = 'secret';
    protected const HIDDEN = 'hidden';
    public const WITH_PRIVATE = self::SECRET . '!';
}
PHP,
        'Acme\\Child' => <<<'PHP'
<?php
namespace Acme;

use Acme\Lib\Kinds as K;

class Child extends Base
{
    public const TYPE = 'child';
    public const DAYS = 45;
    public const TYPED = 'x';
    public const FROM_PARENT = parent::PATH . self::TYPE;
    public const NEGATIVE = -3;
    public const EMBED = ['own' => 'child-own'] + parent::EMBED;
    public const VIA_ALIAS = K::LABEL . '/' . k::LABEL;
    public const SECRET = 'child-secret';
}
PHP,
        'Acme\\Lib\\Kinds' => <<<'PHP'
<?php
namespace Acme\Lib;

final class Kinds
{
    public const string LABEL = 'kind';
}
PHP,
        'Acme\\Cycle' => <<<'PHP'
<?php
namespace Acme;

class Cycle
{
    public const A = self::B;
    public const B = self::A;
    public const SELF = self::SELF;
    public const EXTENDS_UP = Cycle::A;
}
PHP,
        'Acme\\WithTrait' => <<<'PHP'
<?php
namespace Acme;

class WithTrait
{
    use Shared;
    use Missing;

    public const OWN = 'own';
}
PHP,
        'Acme\\WithReadableTrait' => <<<'PHP'
<?php
namespace Acme;

class WithReadableTrait
{
    use Shared;

    public const OWN = 'own';
}
PHP,
        'Acme\\Chain' => <<<'PHP'
<?php
namespace Acme;

class Chain
{
    public const C0 = 'x';
    public const C1 = self::C0;
    public const C2 = self::C1;
    public const C3 = self::C2;
    public const C4 = self::C3;
    public const C5 = self::C4;
    public const C6 = self::C5;
    public const C7 = self::C6;
    public const C8 = self::C7;
    public const C9 = self::C8;
    public const C10 = self::C9;
    public const C11 = self::C10;
    public const C12 = self::C11;
    public const C13 = self::C12;
    public const C14 = self::C13;
    public const C15 = self::C14;
    public const C16 = self::C15;
    public const C17 = self::C16;
}
PHP,
        'Acme\\Union' => <<<'PHP'
<?php
namespace Acme;

class Union
{
    public const LEFT = ['dup' => 'left-dup', 'first' => 'left-first'];
    public const RIGHT = ['new' => 'right-new', 'dup' => 'right-dup'];
}
PHP,
    ];

    private const TRAITS = [
        'Acme\\Shared' => "<?php\nnamespace Acme;\n\ntrait Shared\n{\n    public const FROM_TRAIT = 'trait';\n}\n",
    ];

    public function testConcatenatesLiteralsIntsAndConstantsOfTheClassAndItsParent(): void
    {
        self::assertSame(
            'app://self/items?type=child',
            $this->evaluate('self::PATH . self::TYPE', 'Acme\\Child')->value,
        );
        self::assertSame('app://self/items?type=', $this->constant('Acme\\Base', 'PATH')->value);
        self::assertSame('app://self/items?type=child', $this->constant('Acme\\Child', 'FROM_PARENT')->value);
        self::assertSame(
            'days=45&n=-3',
            $this->evaluate("'days=' . self::DAYS . '&n=' . self::NEGATIVE", 'Acme\\Child')->value,
        );
        self::assertSame(
            'kind/kind',
            $this->constant('Acme\\Child', 'VIA_ALIAS')->value,
            'typed constant, alias in any case',
        );
        self::assertSame('ab', $this->evaluate("('a' . ('b'))", 'Acme\\Base')->value);
        self::assertSame('a7', $this->evaluate("'a' . 7", 'Acme\\Base')->value);
    }

    public function testSelfInsideAConstantMeansTheClassThatDeclaresIt(): void
    {
        // PATH is declared in Base and reads Base's HOST; read through Child it is the same string
        self::assertSame('app://self/items?type=', $this->constant('Acme\\Child', 'PATH')->value);
        // Base::WITH_PRIVATE reads its own private constant, though Child declares another SECRET
        self::assertSame('secret!', $this->constant('Acme\\Child', 'WITH_PRIVATE')->value);
    }

    public function testAnExpressionWrittenInTheParentBindsSelfToTheParentEvenForAChild(): void
    {
        // the expression is written in Base (an inherited method's attribute): self is Base, Child's TYPE is not seen
        self::assertSame(
            'app://self/items?type=main',
            $this->evaluate('self::PATH . self::TYPE', 'Acme\\Base')->value,
        );
    }

    public function testSingleQuotedStringsAreUnescapedAsPhpDoes(): void
    {
        self::assertSame("it's", $this->evaluate("'it\\'s'", 'Acme\\Base')->value);
        self::assertSame('a\\b', $this->evaluate("'a\\\\b'", 'Acme\\Base')->value);
        self::assertSame('a\\nb', $this->evaluate("'a\\nb'", 'Acme\\Base')->value, 'other backslashes stay');
        self::assertSame('plain', $this->evaluate('"plain"', 'Acme\\Base')->value);
    }

    /** @dataProvider refusals */
    public function testRefusesWhatIsNotOnTheList(string $expression, string $reason): void
    {
        $result = $this->evaluate($expression, 'Acme\\Child');

        self::assertFalse($result->resolved(), $expression);
        self::assertStringStartsWith($reason, (string) $result->refusal, $expression);
    }

    /** @return iterable<string,array{string,string}> */
    public static function refusals(): iterable
    {
        yield 'interpolated string' => ['"a$b"', 'unsupported_string'];
        yield 'escaped double-quoted string' => ['"a\\nb"', 'unsupported_string'];
        yield 'interpolated in braces' => ['"a{$b}"', 'unsupported_string'];
        yield 'heredoc' => ["<<<EOT\nx\nEOT", 'unsupported_string'];
        yield 'float' => ['1.5', 'unsupported_number'];
        yield 'hex' => ['0x1F', 'unsupported_number'];
        yield 'octal' => ['017', 'unsupported_number'];
        yield 'underscored' => ['1_000', 'unsupported_number'];
        yield 'overflow' => ['9223372036854775808', 'unsupported_number'];
        yield 'exponent' => ['1e3', 'unsupported_number'];
        yield 'true' => ['true', 'unsupported_expression: keyword_constant'];
        yield 'null' => ['null', 'unsupported_expression: keyword_constant'];
        yield 'class name' => ['self::class', 'unsupported_expression: class_name'];
        yield 'late static binding' => ['static::TYPE', 'unsupported_expression: late_static_binding'];
        yield 'function call' => ["strtolower('A')", 'unsupported_expression: function_call'];
        yield 'global constant' => ["'a' . PHP_EOL", 'unsupported_expression: global_constant'];
        yield 'variable' => ['$x', 'unsupported_expression: variable'];
        yield 'ternary' => ["true ? 'a' : 'b'", 'unsupported_expression'];
        yield 'arithmetic' => ['1 + 2', 'unsupported_expression: arithmetic'];
        yield 'other operator' => ['1 * 2', 'unsupported_operator'];
        yield 'array in a concatenation' => ["'a' . ['b' => 'c']", 'unsupported_expression: array_in_concatenation'];
        yield 'spread' => ["['a' => 'x', ...Base::EMBED]", 'unsupported_expression: spread'];
        yield 'keyless entry' => ["['x', 'y']", 'unsupported_array_key: implicit'];
        yield 'int key' => ["[5 => 'x']", 'unsupported_array_key'];
        yield 'numeric string key' => ["['5' => 'x']", 'unsupported_array_key: 5'];
        yield 'private constant of the parent' => ['parent::SECRET', 'constant_not_visible'];
        yield 'protected constant from outside' => ['Base::HIDDEN', 'constant_not_visible'];
        yield 'unknown constant' => ['self::MISSING', 'constant_not_found'];
        yield 'unreadable class' => ['Elsewhere::X', 'constant_not_read: Acme\\Elsewhere::X'];
        yield 'enum case' => ['Kind::Active', 'constant_not_read: Acme\\Kind::Active'];
        yield 'trait that is not read' => ['WithTrait::ABSENT', 'trait_not_read: Acme\\Missing'];
        yield 'dynamic class' => ['$class::X', 'unsupported_expression'];
        yield 'static property' => ['Base::$x', 'unsupported_expression: static_property'];
    }

    public function testAConstantTheClassTakesFromATraitIsRefused(): void
    {
        $result = $this->constant('Acme\\WithReadableTrait', 'FROM_TRAIT');

        self::assertSame('constant_in_trait: Acme\\Shared::FROM_TRAIT', $result->refusal);
        self::assertSame(
            'own',
            $this->constant('Acme\\WithReadableTrait', 'OWN')->value,
            'a trait that lacks it is read past',
        );
    }

    public function testACycleIsRefusedNotFollowedForever(): void
    {
        self::assertStringStartsWith('constant_cycle: ', (string) $this->constant('Acme\\Cycle', 'A')->refusal);
        self::assertStringStartsWith('constant_cycle: ', (string) $this->constant('Acme\\Cycle', 'SELF')->refusal);
        self::assertStringStartsWith(
            'constant_cycle: ',
            (string) $this->constant('Acme\\Cycle', 'EXTENDS_UP')->refusal,
        );
    }

    public function testNestedConstantsStopAtTheDepthLimit(): void
    {
        self::assertSame('x', $this->constant('Acme\\Chain', 'C10')->value);
        $deep = $this->constant('Acme\\Chain', 'C17');

        self::assertStringStartsWith('depth_limit: ', (string) $deep->refusal);
    }

    public function testAUnionKeepsTheLeftValuesAndTheLeftOrder(): void
    {
        $result = $this->evaluate('Union::LEFT + Union::RIGHT', 'Acme\\Base');

        self::assertSame(
            ['dup' => 'left-dup', 'first' => 'left-first', 'new' => 'right-new'],
            $result->value,
        );
        self::assertSame(['dup', 'first', 'new'], array_keys((array) $result->value));
        // where each key is written: `dup` and `first` in LEFT, `new` in RIGHT, both in the one class
        self::assertSame(['dup', 'first', 'new'], array_keys($result->origins ?? []));
        self::assertGreaterThan($result->origins['dup']['line'], $result->origins['new']['line']);
    }

    public function testALiteralOnTheRightOfAConstantUnionKeepsTheConstantsValue(): void
    {
        $result = $this->constant('Acme\\Child', 'EMBED');

        self::assertSame(
            ['own' => 'child-own', 'dup' => 'base-dup', 'first' => 'base-first'],
            $result->value,
        );
        self::assertSame('Acme\\Child', $result->origins['own']['class'] ?? null);
        self::assertSame('Acme\\Base', $result->origins['dup']['class'] ?? null);
        self::assertSame('Acme\\Child', $result->declaredIn);
    }

    public function testConstantOfStopsAtTheClassWhoseConstantsAreNotWanted(): void
    {
        $result = (new StaticConstantExpression($this->holders()))->constantOf('Acme\\Base', 'EMBED', 'Acme\\Base');

        self::assertTrue($result->notFound);
        self::assertFalse($result->resolved());
    }

    public function testAnUnreadableParentIsNotTheSameAsAConstantThatIsNotDeclared(): void
    {
        $holders = new class implements ConstantHolders {
            public function classNamed(string $fqn): ?ClassDeclaration
            {
                return $fqn === 'Acme\\Orphan'
                    ? PhpClassDeclaration::findInSource("<?php\nnamespace Acme;\nclass Orphan extends Gone {}\n")
                    : null;
            }

            public function traitNamed(string $fqn): ?TraitDeclaration
            {
                return null;
            }
        };

        $result = (new StaticConstantExpression($holders))->constantOf('Acme\\Orphan', 'X');

        self::assertFalse($result->notFound);
        self::assertSame('constant_not_read: Acme\\Orphan::X (class Acme\\Gone not read)', $result->refusal);
    }

    private function evaluate(string $expression, string $inClass): ConstantEvaluation
    {
        $class = self::HOLDERS[$inClass] ?? null;
        self::assertNotNull($class);
        // an attribute argument written in a method of the class
        $source = preg_replace('/\}\s*$/', "    #[Attr({$expression})]\n    public function onGet() {}\n}\n", $class);
        $declaration = PhpClassDeclaration::findInSource((string) $source);
        self::assertInstanceOf(ClassDeclaration::class, $declaration);
        $node = $this->firstArgument($declaration);

        return (new StaticConstantExpression($this->holders()))->evaluate($node, $inClass);
    }

    private function constant(string $class, string $name): ConstantEvaluation
    {
        return (new StaticConstantExpression($this->holders()))->constantOf($class, $name);
    }

    private function firstArgument(ClassDeclaration $class): Node
    {
        $method = null;
        foreach ($class->classMembers->classMemberDeclarations as $member) {
            $method = $member instanceof Node\MethodDeclaration ? $member : $method;
        }
        self::assertNotNull($method);
        $attribute = $method->attributes[0]->attributes->getElements()->current();
        self::assertInstanceOf(Node\Attribute::class, $attribute);
        $argument = $attribute->argumentExpressionList->getElements()->current();
        self::assertInstanceOf(Node\Expression\ArgumentExpression::class, $argument);
        self::assertInstanceOf(Node::class, $argument->expression);

        return $argument->expression;
    }

    private function holders(): ConstantHolders
    {
        return new class (self::HOLDERS, self::TRAITS) implements ConstantHolders {
            /** @param array<string,string> $classes @param array<string,string> $traits */
            public function __construct(private array $classes, private array $traits)
            {
            }

            public function classNamed(string $fqn): ?ClassDeclaration
            {
                return isset($this->classes[$fqn]) ? PhpClassDeclaration::findInSource($this->classes[$fqn]) : null;
            }

            public function traitNamed(string $fqn): ?TraitDeclaration
            {
                return isset($this->traits[$fqn])
                    ? PhpClassDeclaration::findTraitInSource($this->traits[$fqn])
                    : null;
            }
        };
    }
}
