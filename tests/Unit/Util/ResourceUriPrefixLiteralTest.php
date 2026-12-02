<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Util;

use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\Parser;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Util\ResourceUriPrefixLiteral;

final class ResourceUriPrefixLiteralTest extends TestCase
{
    public function testConcatenatedHeadEndingWithSlashIsPrefix(): void
    {
        self::assertSame([true], $this->judge('<?php $r->get(\'page://self/\' . $name);'));
        self::assertSame([true], $this->judge('<?php $r->get(\'page://self/blog/\' . $name);'));
    }

    public function testStartsWithArgumentIsPrefix(): void
    {
        self::assertSame([true], $this->judge('<?php str_starts_with($uri, \'page://self/\');'));
        self::assertSame([true], $this->judge('<?php \\str_starts_with($uri, \'page://self/blog/\');'));
        self::assertSame([false], $this->judge('<?php in_array(\'page://self/\', $uris);'));
    }

    public function testWholeUriIsNotPrefix(): void
    {
        self::assertSame([false], $this->judge('<?php $r->get(\'page://self/\');'));
        self::assertSame([false], $this->judge('<?php $r->get(\'app://self/user?id=\' . $id);'));
        self::assertSame([false], $this->judge('<?php $r->get($base . \'app://self/\');'));
    }

    /** @return list<bool> */
    private function judge(string $code): array
    {
        $result = [];
        foreach ((new Parser())->parseSourceFile($code)->getDescendantNodes() as $node) {
            if ($node instanceof StringLiteral) {
                $result[] = ResourceUriPrefixLiteral::is($node);
            }
        }

        return $result;
    }
}
