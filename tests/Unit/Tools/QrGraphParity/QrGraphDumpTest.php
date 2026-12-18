<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Tools\QrGraphParity;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\QrGraphDump;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\UnsupportedDump;

final class QrGraphDumpTest extends TestCase
{
    private const META = '{"meta":{"version":7,"namespaces":{"self":"Acme\\\\Parity"},"dir":"src/Resource"}}';

    public function testReadsTheResourceLinesKeyedByUri(): void
    {
        $dump = QrGraphDump::fromJsonl(self::META . "\n"
            . '{"uri":"app://self/a","source":"src/Resource/App/A.php:5"}' . "\n"
            . '{"uri":"page://self/b","source":"src/Resource/Page/B.php:5","cacheableResponse":true}' . "\n");

        self::assertSame(7, $dump->meta['version']);
        self::assertSame(['app://self/a', 'page://self/b'], array_keys($dump->resources));
        self::assertTrue($dump->resources['page://self/b']['cacheableResponse']);
    }

    public function testReadsTheFixtureDump(): void
    {
        $dump = QrGraphDump::fromFile(__DIR__ . '/../../../Fixture/QrGraphParity/dump.jsonl');

        self::assertCount(10, $dump->resources);
    }

    /** @dataProvider unusableDumps */
    public function testRefusesADumpItCannotRead(string $jsonl, string $message): void
    {
        $this->expectException(UnsupportedDump::class);
        $this->expectExceptionMessage($message);

        QrGraphDump::fromJsonl($jsonl);
    }

    /** @return iterable<string,array{string,string}> */
    public static function unusableDumps(): iterable
    {
        $resource = '{"uri":"app://self/a","source":"src/Resource/App/A.php:5"}';
        yield 'version 6' => ['{"meta":{"version":6}}' . "\n" . $resource, 'meta.version is 6: only version 7'];
        yield 'a newer version' => ['{"meta":{"version":8}}' . "\n" . $resource, 'meta.version is 8'];
        yield 'a version that is not a number' => [
            '{"meta":{"version":"7"}}' . "\n" . $resource,
            'meta.version is "7"',
        ];
        yield 'no version' => ['{"meta":{}}' . "\n" . $resource, 'meta.version is null'];
        yield 'the first line is a resource' => [$resource . "\n" . self::META, 'first line of the dump is not `meta`'];
        yield 'empty' => ['', 'the dump is empty'];
        yield 'not JSON' => ["not json\n", 'dump line 1 is not a JSON object'];
        yield 'a line that is not JSON' => [
            self::META . "\n" . $resource . "\n{oops\n",
            'dump line 3 is not a JSON object',
        ];
        yield 'a resource without a source' => [
            self::META . "\n" . '{"uri":"app://self/a"}',
            'dump line 2 has no `uri` and `source`',
        ];
        yield 'a repeated resource' => [
            self::META . "\n" . $resource . "\n" . $resource,
            'repeats the resource app://self/a',
        ];
    }

    public function testRefusesAFileItCannotOpen(): void
    {
        $this->expectException(UnsupportedDump::class);
        $this->expectExceptionMessage('cannot read the dump');

        QrGraphDump::fromFile(__DIR__ . '/missing.jsonl');
    }
}
