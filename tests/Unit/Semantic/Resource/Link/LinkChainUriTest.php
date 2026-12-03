<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Link;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\InvalidLinkFragment;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\LinkChainUri;

final class LinkChainUriTest extends TestCase
{
    public function testHasNoLinksWithoutAFragment(): void
    {
        $uri = LinkChainUri::parse('page://self/product?code=1');

        self::assertSame('page://self/product?code=1', $uri->resourcePart);
        self::assertSame([], $uri->links);
        self::assertSame([], LinkChainUri::parse('page://self/#')->links);
    }

    public function testReadsLinksInOrderWithTheirTypeAndQuery(): void
    {
        $uri = LinkChainUri::parse(
            'page://self/cart#link=self:goList?name=a%20b&tags%5B0%5D=x,new:goTotal,crawl:everything',
        );

        self::assertSame('page://self/cart', $uri->resourcePart);
        self::assertSame(
            [
                ['self', 'goList', ['name' => 'a b', 'tags' => ['x']], []],
                ['new', 'goTotal', [], []],
                ['crawl', 'everything', [], []],
            ],
            array_map(
                static fn ($link): array => [$link->type, $link->rel, $link->query, $link->templateQuery],
                $uri->links,
            ),
        );
        self::assertSame('self:goList?name=a%20b&tags%5B0%5D=x', $uri->links[0]->text);
    }

    public function testReadsUriTemplateExpressionsInQueryPosition(): void
    {
        $uri = LinkChainUri::parse(
            'page://self/product{?productCode}#link=self:goX{?a,b*},self:doY{?form*},self:doZ?c=1{&d,e:3},self:goW',
        );

        self::assertSame('page://self/product{?productCode}', $uri->resourcePart);
        self::assertSame(
            [['goX', [], ['a', 'b']], ['doY', [], ['form']], ['doZ', ['c' => '1'], ['d', 'e']], ['goW', [], []]],
            array_map(
                static fn ($link): array => [$link->rel, $link->query, $link->templateQuery],
                $uri->links,
            ),
        );
    }

    public function testSplitsLinksOnlyOnCommasOutsideBraces(): void
    {
        $uri = LinkChainUri::parse('page://self/#link=self:a{?x,y,z},self:b{?w}');

        self::assertSame(['a', 'b'], array_map(static fn ($link): string => $link->rel, $uri->links));
        self::assertSame(['x', 'y', 'z'], $uri->links[0]->templateQuery);
    }

    public function testKeepsAFragmentTemplateOutOfTheLinkList(): void
    {
        // `{#frag}` はフラグメントの開始ではなく、リソース部分のテンプレート
        $uri = LinkChainUri::parse('page://self/x{#frag}#link=self:goX');

        self::assertSame('page://self/x{#frag}', $uri->resourcePart);
        self::assertSame(['goX'], array_map(static fn ($link): string => $link->rel, $uri->links));
    }

    public function testReplacesInvalidUtf8InTheLiteralQuery(): void
    {
        $uri = LinkChainUri::parse('page://self/#link=self:goX?name=%FF%41');

        self::assertSame(1, preg_match('//u', (string) $uri->links[0]->query['name']));
        self::assertNotFalse(json_encode($uri->links[0]->query));
    }

    /**
     * @return array<string,array{string,string}> フラグメント → 文法に合わなかった部分
     */
    public static function invalidFragments(): array
    {
        return [
            'only the prefix' => ['page://self/#link=', ''],
            'type without rel' => ['page://self/#link=self:', 'self:'],
            'trailing comma' => ['page://self/#link=self:a,', ''],
            'leading comma' => ['page://self/#link=,self:a', ''],
            'doubled comma' => ['page://self/#link=self:a,,self:b', ''],
            'dangling question mark' => ['page://self/#link=self:doX?', 'self:doX?'],
            'crawl with a query' => ['page://self/#link=crawl:all?a=1', 'crawl:all?a=1'],
            'crawl with a template query' => ['page://self/#link=crawl:all{?a}', 'crawl:all{?a}'],
            'unknown type' => ['page://self/#link=get:goX', 'get:goX'],
            'no link= prefix' => ['page://self/#foo', 'foo'],
            'upper case prefix' => ['page://self/#Link=self:goX', 'Link=self:goX'],
            'rel with a space' => ['page://self/#link=self:go X', 'self:go X'],
            'text after the template' => ['page://self/#link=self:goX{?a}b', 'self:goX{?a}b'],
            'simple expansion in query position' => ['page://self/#link=self:goX{a}', 'self:goX{a}'],
            'empty expression' => ['page://self/#link=self:goX{?}', 'self:goX{?}'],
            'second fragment' => ['page://self/#link=self:goX#y', 'self:goX#y'],
        ];
    }

    #[DataProvider('invalidFragments')]
    public function testRejectsAFragmentThatLinkTypeWouldNotRead(string $uri, string $segment): void
    {
        try {
            LinkChainUri::parse($uri);
            self::fail('The fragment must be rejected.');
        } catch (InvalidLinkFragment $exception) {
            self::assertSame($segment, $exception->segment(), $uri);
            self::assertNotSame('', $exception->getMessage());
        }
    }

    public function testRejectsUnbalancedBracesAsTheWholeFragment(): void
    {
        foreach (['link=self:goX{?a', 'link=self:goX?a}'] as $fragment) {
            try {
                LinkChainUri::parse('page://self/#' . $fragment);
                self::fail('The fragment must be rejected.');
            } catch (InvalidLinkFragment $exception) {
                self::assertSame($fragment, $exception->segment());
            }
        }
    }
}
