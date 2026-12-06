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

        foreach (
            ['Cacheable', 'CacheableResponse', 'DependsOn', 'DonutCache', 'Embed', 'Link', 'Purge', 'Refresh'] as $name
        ) {
            self::assertContains($name, $supported);
        }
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
        self::assertCount(10, $facts['resources']);
        self::assertSame(
            [[1, 10], [2, 10], [3, 10], [4, 10], [5, 10], [6, 10], [7, 10], [8, 10], [9, 10], [10, 10]],
            $progress,
        );

        $byUri = array_column($facts['resources'], null, 'uri');
        $product = $byUri['app://self/product'];
        self::assertSame('Acme\\Parity\\Resource\\App\\Product', $product['fqn']);
        self::assertSame('src/Resource/App/Product.php', $product['path']);
        self::assertSame(['onGet', 'onPut'], $product['methods']);
        self::assertSame(
            ['Cacheable', 'DependsOn', 'Embed', 'Embed', 'Refresh'],
            array_column($product['attributes'], 'name'),
        );
        self::assertSame(['stock', 'list'], array_column($product['relations'], 'rel'));
        self::assertSame(
            ['app://self/product/stock', 'app://self/products'],
            array_column($product['relations'], 'targetUri'),
        );
        // the attributes are the ones `bear/resource/attributes` serialises; an attribute and the relation read from
        // it share the file and the byte offset
        $embed = $product['attributes'][2];
        self::assertSame($embed['byteRange']['start'], $product['relations'][0]['byteOffset']);
        self::assertSame($embed['file'], $product['relations'][0]['file']);
        self::assertSame('src/Resource/App/Product.php', $embed['file']);
        self::assertSame('Acme\\Parity\\Resource\\App\\Product', $embed['declaringClass']);
        self::assertSame('BEAR\\Resource\\Annotation\\Embed', $embed['fqn']);
        self::assertSame(16, $embed['line']);
        self::assertSame('src/Resource/App/BlogPosting.php', $byUri['app://self/blogPosting']['path']);
        // a class that declares nothing of its own has its parent's methods, declared in the parent's file
        $sale = $byUri['app://self/sale'];
        self::assertSame(['onGet', 'onPut'], $sale['methods']);
        self::assertSame(['stock', 'list'], array_column($sale['relations'], 'rel'));
        self::assertSame(['src/Resource/App/Product.php'], array_values(array_unique(array_column(
            $sale['relations'],
            'file',
        ))));
        self::assertSame(
            ['src/Resource/App/Product.php'],
            array_values(array_unique(array_column($sale['attributes'], 'file'))),
        );
        self::assertSame(
            ['Acme\\Parity\\Resource\\App\\Product'],
            array_values(array_unique(array_column($sale['attributes'], 'declaringClass'))),
        );
    }

    public function testTheAttributesAreWhatTheHandlerSerialises(): void
    {
        $root = (string) realpath(self::APP);
        $query = new ResourceFactsQuery();
        $handler = new SemanticQueryHandler($root, resourceFactsQuery: $query);
        $served = wait($handler->describeResourceAttributes('app://self/product'))['data']['attributes'];

        $facts = (new ExtensionFactsCollector($handler, $root, null, $query))->collect();
        $product = array_column($facts['resources'], null, 'uri')['app://self/product'];

        self::assertSame($served, $product['attributes']);
    }
}
