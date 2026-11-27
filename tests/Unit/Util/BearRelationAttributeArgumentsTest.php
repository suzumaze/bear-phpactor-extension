<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Util;

use Microsoft\PhpParser\Node\Attribute;
use Microsoft\PhpParser\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Util\BearRelationAttributeArguments;

final class BearRelationAttributeArgumentsTest extends TestCase
{
    /**
     * Expected values: a string for a literal, null for an argument that is present but not a literal,
     * false for an argument that is missing.
     *
     * @return iterable<string,array{string,bool,array<string,string|false|null>}>
     */
    public static function embeds(): iterable
    {
        yield 'positional, 1.36 layout' => [
            "#[Embed('author', 'app://self/author')]",
            false,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'named only' => [
            "#[Embed(rel: 'author', src: 'app://self/author')]",
            false,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'positional rel with named src' => [
            "#[Embed('author', src: 'app://self/author')]",
            false,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'rel only' => [
            "#[Embed('author')]",
            false,
            ['rel' => 'author', 'src' => false],
        ];
        yield 'no argument list' => [
            '#[Embed]',
            false,
            ['rel' => false, 'src' => false],
        ];
        yield 'empty argument list' => [
            '#[Embed()]',
            false,
            ['rel' => false, 'src' => false],
        ];
        yield 'constant first argument reads as 1.36 layout' => [
            "#[Embed(self::REL, 'app://self/author')]",
            false,
            ['rel' => null, 'src' => 'app://self/author'],
        ];
        yield 'non literal src' => [
            "#[Embed('author', self::BASE . '/author')]",
            false,
            ['rel' => 'author', 'src' => null],
        ];
        yield 'empty values array, pre-1.36 positional' => [
            "#[Embed([], 'author', 'app://self/author')]",
            true,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'array() syntax' => [
            "#[Embed(array(), 'author', 'app://self/author')]",
            true,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'three unnamed arguments is the pre-1.36 layout' => [
            "#[Embed(\$values, 'author', 'app://self/author')]",
            true,
            ['rel' => null, 'src' => null],
        ];
        yield 'values array keys' => [
            "#[Embed(['rel' => 'author', 'src' => 'app://self/author'])]",
            true,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'values array key wins over positional' => [
            "#[Embed(['rel' => 'array'], 'positional', 'app://self/positional')]",
            true,
            ['rel' => 'array', 'src' => 'app://self/positional'],
        ];
        yield 'values array key wins over named' => [
            "#[Embed(['src' => 'app://self/array'], src: 'app://self/named')]",
            true,
            ['rel' => false, 'src' => 'app://self/array'],
        ];
        yield 'last duplicate key wins' => [
            "#[Embed(['rel' => 'first', 'rel' => 'last'])]",
            true,
            ['rel' => 'last', 'src' => false],
        ];
        yield 'null entry falls through like ??' => [
            "#[Embed(['rel' => null], 'positional', 'app://self/positional')]",
            true,
            ['rel' => 'positional', 'src' => 'app://self/positional'],
        ];
        yield 'values array entry that is not a literal' => [
            "#[Embed(['src' => self::BASE . '/author'], 'author')]",
            true,
            ['rel' => 'author', 'src' => null],
        ];
        yield 'values named' => [
            "#[Embed(values: [], rel: 'author', src: 'app://self/author')]",
            true,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'values named with array keys' => [
            "#[Embed(values: ['rel' => 'author'], src: 'app://self/author')]",
            true,
            ['rel' => 'author', 'src' => 'app://self/author'],
        ];
        yield 'values array with a spread hides what it supplies' => [
            "#[Embed([...self::BASE], 'author', 'app://self/author')]",
            true,
            ['rel' => null, 'src' => null],
        ];
        yield 'values array with a constant key hides what it supplies' => [
            "#[Embed([self::KEY => 'x', 'rel' => 'array'], 'positional', 'app://self/positional')]",
            true,
            ['rel' => 'array', 'src' => null],
        ];
        yield 'values array with an integer key supplies nothing' => [
            "#[Embed([0 => 'x'], 'positional', 'app://self/positional')]",
            true,
            ['rel' => 'positional', 'src' => 'app://self/positional'],
        ];
        yield 'values that is not an array literal hides what it supplies' => [
            "#[Embed(values: self::VALUES, rel: 'author', src: 'app://self/author')]",
            true,
            ['rel' => null, 'src' => null],
        ];
    }

    /** @param array<string,string|false|null> $expected */
    #[DataProvider('embeds')]
    public function testReadsEmbedArguments(string $attribute, bool $legacy, array $expected): void
    {
        [$node, $source] = self::parse($attribute);

        $arguments = BearRelationAttributeArguments::forEmbed($node, $source);

        self::assertSame($legacy, $arguments->isLegacyLayout());
        self::assertSame($expected, self::values($arguments, array_keys($expected)));
    }

    /**
     * @return iterable<string,array{string,bool,array<string,string|false|null>}>
     */
    public static function links(): iterable
    {
        yield 'positional, 1.36 layout' => [
            "#[Link('next', '/x', 'post')]",
            false,
            ['rel' => 'next', 'href' => '/x', 'method' => 'post'],
        ];
        yield 'positional with every parameter' => [
            "#[Link('next', '/x', 'post', 'Next', 'crawl', 'Loader')]",
            false,
            ['rel' => 'next', 'href' => '/x', 'method' => 'post'],
        ];
        yield 'positional without a method' => [
            "#[Link('next', '/x')]",
            false,
            ['rel' => 'next', 'href' => '/x', 'method' => false],
        ];
        yield 'positional rel with named href' => [
            "#[Link('next', href: '/x')]",
            false,
            ['rel' => 'next', 'href' => '/x', 'method' => false],
        ];
        yield 'named only' => [
            "#[Link(rel: 'next', href: '/x', method: 'post')]",
            false,
            ['rel' => 'next', 'href' => '/x', 'method' => 'post'],
        ];
        yield 'constant method is present but not a literal' => [
            "#[Link('next', '/x', self::METHOD)]",
            false,
            ['rel' => 'next', 'href' => '/x', 'method' => null],
        ];
        yield 'constant first argument reads as 1.36 layout' => [
            "#[Link(self::REL, '/x', 'post')]",
            false,
            ['rel' => null, 'href' => '/x', 'method' => 'post'],
        ];
        yield 'empty values array, pre-1.36 positional' => [
            "#[Link([], 'next', '/x', 'patch')]",
            true,
            ['rel' => 'next', 'href' => '/x', 'method' => 'patch'],
        ];
        yield 'values array keys' => [
            "#[Link(['rel' => 'next', 'href' => '/x', 'method' => 'put'])]",
            true,
            ['rel' => 'next', 'href' => '/x', 'method' => 'put'],
        ];
        yield 'values array key wins over positional' => [
            "#[Link(['method' => 'delete'], 'next', '/x', 'post')]",
            true,
            ['rel' => 'next', 'href' => '/x', 'method' => 'delete'],
        ];
        yield 'values array entry that is not a literal' => [
            "#[Link(['method' => self::METHOD], 'next', '/x', 'post')]",
            true,
            ['rel' => 'next', 'href' => '/x', 'method' => null],
        ];
        yield 'values named' => [
            "#[Link(values: ['rel' => 'next'], href: '/x', method: 'post')]",
            true,
            ['rel' => 'next', 'href' => '/x', 'method' => 'post'],
        ];
    }

    /** @param array<string,string|false|null> $expected */
    #[DataProvider('links')]
    public function testReadsLinkArguments(string $attribute, bool $legacy, array $expected): void
    {
        [$node, $source] = self::parse($attribute);

        $arguments = BearRelationAttributeArguments::forLink($node, $source);

        self::assertSame($legacy, $arguments->isLegacyLayout());
        self::assertSame($expected, self::values($arguments, array_keys($expected)));
    }

    public function testReturnsTheExpressionOfAnArrayEntryThatIsNotALiteral(): void
    {
        [$node, $source] = self::parse("#[Embed(['src' => self::BASE . '/author'], 'author')]");

        $expression = BearRelationAttributeArguments::forEmbed($node, $source)->expression('src');

        self::assertSame("self::BASE . '/author'", $expression?->getText());
    }

    public function testReturnsTheValuesExpressionWhenItCannotBeReadCompletely(): void
    {
        [$node, $source] = self::parse("#[Embed([...self::BASE], 'author', 'app://self/author')]");

        $expression = BearRelationAttributeArguments::forEmbed($node, $source)->expression('src');

        self::assertSame('[...self::BASE]', $expression?->getText());
    }

    /**
     * @param list<string> $names
     * @return array<string,string|false|null>
     */
    private static function values(BearRelationAttributeArguments $arguments, array $names): array
    {
        $values = [];
        foreach ($names as $name) {
            $values[$name] = $arguments->has($name) ? $arguments->stringValue($name) : false;
        }

        return $values;
    }

    /** @return array{Attribute,string} */
    private static function parse(string $attribute): array
    {
        $source = "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
            . "use BEAR\\Resource\\Annotation\\Embed;\nuse BEAR\\Resource\\Annotation\\Link;\n\n"
            . $attribute . "\nclass Example {}\n";
        foreach ((new Parser())->parseSourceFile($source)->getDescendantNodes() as $node) {
            if ($node instanceof Attribute) {
                return [$node, $source];
            }
        }

        self::fail('No attribute found in the fixture source');
    }
}
