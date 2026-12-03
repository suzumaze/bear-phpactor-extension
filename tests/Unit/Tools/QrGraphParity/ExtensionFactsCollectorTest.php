<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Tools\QrGraphParity;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ExtensionFactsCollector;
use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;

use function Amp\Promise\wait;

final class ExtensionFactsCollectorTest extends TestCase
{
    private const APP = __DIR__ . '/../../../Fixture/QrGraphParity';

    public function testReportsTheAttributesTheExtensionReadsFromItsOwnList(): void
    {
        $supported = ExtensionFactsCollector::supportedAttributes();

        foreach (['Cacheable', 'CacheableResponse', 'DonutCache', 'Embed', 'Link', 'Purge', 'Refresh'] as $name) {
            self::assertContains($name, $supported);
        }
        self::assertNotContains('DependsOn', $supported, 'the check treats #[DependsOn] as not reported');
    }

    public function testCollectsEveryResourceWithItsMethodsAttributesAndRelations(): void
    {
        $root = (string) realpath(self::APP);
        $progress = [];
        $query = new ResourceFactsQuery();
        $facts = (new ExtensionFactsCollector(
            new SemanticQueryHandler($root, resourceFactsQuery: $query),
            $root,
            static function (int $done, int $total) use (&$progress): void {
                $progress[] = [$done, $total];
            },
            $query,
        ))->collect();

        self::assertSame([], $facts['errors']);
        self::assertSame([], $facts['duplicates']);
        self::assertCount(9, $facts['resources']);
        self::assertSame(
            [[1, 9], [2, 9], [3, 9], [4, 9], [5, 9], [6, 9], [7, 9], [8, 9], [9, 9]],
            $progress,
        );

        $byUri = array_column($facts['resources'], null, 'uri');
        $product = $byUri['app://self/product'];
        self::assertSame('Acme\\Parity\\Resource\\App\\Product', $product['fqn']);
        self::assertSame('src/Resource/App/Product.php', $product['path']);
        self::assertSame(['onGet', 'onPut'], $product['methods']);
        self::assertSame(
            ['Cacheable', 'Embed', 'Embed', 'Refresh'],
            array_column($product['attributes'], 'name'),
        );
        self::assertSame(['stock', 'list'], array_column($product['relations'], 'rel'));
        self::assertSame(
            ['app://self/product/stock', 'app://self/products'],
            array_column($product['relations'], 'targetUri'),
        );
        // the attributes are the ones `bear/resource/attributes` serialises, with the line added; an attribute and
        // the relation read from it share a byte offset
        $embed = $product['attributes'][1];
        self::assertSame($embed['byteRange']['start'], $product['relations'][0]['byteOffset']);
        self::assertSame('BEAR\\Resource\\Annotation\\Embed', $embed['fqn']);
        self::assertSame(15, $embed['line']);
        self::assertSame('src/Resource/App/BlogPosting.php', $byUri['app://self/blogPosting']['path']);
        // a class that declares nothing of its own has no methods here: the extension reads own-class methods
        self::assertSame([], $byUri['app://self/sale']['methods']);
    }

    public function testTheAttributesAreWhatTheHandlerSerialises(): void
    {
        $root = (string) realpath(self::APP);
        $query = new ResourceFactsQuery();
        $handler = new SemanticQueryHandler($root, resourceFactsQuery: $query);
        $served = wait($handler->describeResourceAttributes('app://self/product'))['data']['attributes'];

        $facts = (new ExtensionFactsCollector($handler, $root, null, $query))->collect();
        $product = array_column($facts['resources'], null, 'uri')['app://self/product'];

        self::assertSame(
            $served,
            array_map(static function (array $attribute): array {
                unset($attribute['line']);

                return $attribute;
            }, $product['attributes']),
        );
    }
}
