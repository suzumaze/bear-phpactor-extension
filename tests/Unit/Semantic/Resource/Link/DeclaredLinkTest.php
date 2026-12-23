<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Link;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\DeclaredLink;

final class DeclaredLinkTest extends TestCase
{
    #[DataProvider('hrefs')]
    public function testTellsATemplateInThePathFromOneInTheQuery(?string $href, bool $dynamic): void
    {
        $link = new DeclaredLink('rel', $href, null, 'get', null, null, 'Index.php', 1);

        self::assertSame($dynamic, $link->hrefPathIsDynamic());
    }

    /** @return iterable<string,array{?string,bool}> */
    public static function hrefs(): iterable
    {
        yield 'not a literal' => [null, false];
        yield 'no template' => ['app://self/author?id=1', false];
        yield 'query value' => ['app://self/author?id={authorId}', false];
        yield 'two query values' => ['app://self/author?id={id}&lang={lang}', false];
        yield 'reserved expansion in the query' => ['app://self/author?next={+next}', false];
        yield 'form query' => ['app://self/author{?id}', false];
        yield 'query continuation' => ['app://self/author?id={id}{&lang}', false];
        yield 'fragment' => ['app://self/author#{part}', false];
        yield 'path segment' => ['app://self/author/{id}', true];
        yield 'path segment and query value' => ['app://self/{type}?id={id}', true];
        yield 'path operator' => ['app://self/author{/id}', true];
        yield 'reserved expansion' => ['app://self/{+path}', true];
        yield 'host' => ['app://{host}/author?id={id}', true];
        // a が無ければ {?a} は消え、{b} はパスに続く
        yield 'after a form query' => ['app://self/author{?a}{b}', true];
    }
}
