<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Link;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Resource\Model\Project;
use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\LinkExitsReader;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\MethodExits;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceClassChainReader;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

final class LinkExitsReaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/bear-link-exits-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root . '/src/Resource/Page', 0777, true));
        self::assertNotFalse(file_put_contents(
            $this->root . '/composer.json',
            '{"autoload":{"psr-4":{"Acme\\\\Probe\\\\":"src/"}}}',
        ));
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    /**
     * @return array<string,array{string,?string,string}> Location の式 → [読めたパス, 理由]
     */
    public static function locationExpressions(): array
    {
        return [
            'literal' => ["'/cart'", '/cart', 'literal'],
            'literal with a query' => ["'/x?y=1'", '/x', 'literal'],
            'concatenation after a literal with a query' => [
                "'/contact/complete?ticketId=' . \$id",
                '/contact/complete',
                'concat',
            ],
            'concatenation of literals' => ["'/a' . '/b'", '/a/b', 'concat'],
            'concatenation cut by a variable' => ["'/a/' . \$id", null, 'cut_by_placeholder'],
            'concatenation of a variable first' => ["\$base . '/a?x=1'", null, 'cut_by_placeholder'],
            'sprintf with the query before the placeholder' => [
                "sprintf('/admin/member?loginId=%s', \$id)",
                '/admin/member',
                'sprintf',
            ],
            'sprintf cut by a placeholder' => ["sprintf('/item/%s?x=1', \$id)", null, 'cut_by_placeholder'],
            'sprintf without a placeholder' => ["sprintf('/done')", '/done', 'sprintf'],
            'sprintf with a variable format' => ['sprintf($format, $id)', null, 'not_literal'],
            'variable' => ['$location', null, 'not_literal'],
            'helper call' => ['$this->safeReturnTo($to)', null, 'not_literal'],
            'interpolated string' => ['"/a/{$id}"', null, 'not_literal'],
            'absolute url' => ["'https://example.com/x'", null, 'not_a_path'],
            'protocol-relative' => ["'//example.com/x'", null, 'not_a_path'],
            'path with a fragment' => ["'/x#top'", '/x', 'literal'],
        ];
    }

    #[DataProvider('locationExpressions')]
    public function testReadsThePathOfALocationExpression(string $expression, ?string $path, string $reason): void
    {
        $exits = $this->exits($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = {$expression};",
        ]));

        self::assertCount(1, $exits->redirects);
        self::assertSame($path, $exits->redirects[0]->path);
        self::assertSame($reason, $exits->redirects[0]->reason);
        self::assertFalse($exits->redirects[0]->codeUnknown);
        self::assertFalse($exits->redirects[0]->conditional);
    }

    /**
     * @return array<string,array{string,int}> コードの代入 → リダイレクトの出口の数
     */
    public static function codes(): array
    {
        return [
            'see other constant' => ['Code::SEE_OTHER', 1],
            'created constant' => ['Code::CREATED', 1],
            'see other number' => ['303', 1],
            'created number' => ['201', 1],
            'ok' => ['Code::OK', 0],
            'ok number' => ['200', 0],
            'bad request' => ['Code::BAD_REQUEST', 0],
            'a ternary of redirects' => ['$a ? Code::SEE_OTHER : Code::CREATED', 1],
            'a ternary of non redirects' => ['$a ? Code::OK : 202', 0],
            'a ternary that mixes' => ['$a ? Code::SEE_OTHER : Code::OK', 1],
            'a variable' => ['$code', 1],
            'another class constant' => ['Status::MOVED', 1],
        ];
    }

    #[DataProvider('codes')]
    public function testCountsALocationAsAnExitOnlyForARedirectOrUnreadableCode(string $code, int $redirects): void
    {
        $exits = $this->exits($this->onPost([
            "\$this->code = {$code};",
            "\$this->headers['Location'] = '/x';",
        ], '$a = true, $code = 0'));

        self::assertCount($redirects, $exits->redirects);
    }

    public function testMarksARedirectWhoseCodeCannotBeReadAndOneWhoseCodeIsKnown(): void
    {
        $mixed = $this->exits($this->onPost([
            '$this->code = $a ? Code::SEE_OTHER : Code::OK;',
            "\$this->headers['Location'] = '/x';",
        ], '$a = true'));
        $known = $this->exits($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = '/x';",
        ]));

        self::assertTrue($mixed->redirects[0]->codeUnknown);
        self::assertFalse($known->redirects[0]->codeUnknown);
    }

    public function testWithoutACodeAssignmentALocationIsNotARedirect(): void
    {
        $exits = $this->exits($this->onPost(["\$this->headers['LOCATION'] = '/x';"]));

        self::assertSame([], $exits->redirects);
    }

    public function testExpandsTheBranchesOfATernaryLocation(): void
    {
        $exits = $this->exits($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = \$a ? '/one' : sprintf('/two?id=%s', 1);",
        ], '$a = true'));

        self::assertSame(['/one', '/two'], array_map(static fn ($exit): ?string => $exit->path, $exits->redirects));
        self::assertFalse($exits->redirects[0]->conditional);
    }

    public function testReadsThroughHelpersOfTheSameClassAndTheParent(): void
    {
        $this->write('Base', "abstract class Base extends ResourceObject\n{\n"
            . $this->indent($this->method('leave', [
                '$this->code = Code::SEE_OTHER;',
                "\$this->headers['Location'] = '/from-base';",
            ], 'protected')) . "\n}");
        $exits = $this->exits(
            $this->onPost(['$this->first();'], '', $this->method('first', ['$this->second();'])
                . "\n\n" . $this->method('second', ['$this->leave();'])),
            'Base',
        );

        self::assertSame(['/from-base'], array_map(static fn ($exit): ?string => $exit->path, $exits->redirects));
        self::assertSame('src/Resource/Page/Base.php', $exits->redirects[0]->file);
        self::assertSame([], $exits->opaque);
    }

    public function testReadsAParentCallOfTheSameMethod(): void
    {
        $this->write('Base', "abstract class Base extends ResourceObject\n{\n" . $this->indent($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = '/from-base';",
        ])) . "\n}");
        $exits = $this->exits($this->onPost(['parent::onPost();']), 'Base');

        self::assertSame(['/from-base'], array_map(static fn ($exit): ?string => $exit->path, $exits->redirects));
    }

    public function testStopsAtTheDepthLimitAndSaysSo(): void
    {
        $helpers = [];
        for ($i = 1; $i <= 6; ++$i) {
            $helpers[] = $this->method('h' . $i, $i < 6 ? ['$this->h' . ($i + 1) . '();'] : [
                '$this->code = Code::SEE_OTHER;',
                "\$this->headers['Location'] = '/deep';",
            ]);
        }
        $exits = $this->exits($this->onPost(['$this->h1();'], '', implode("\n\n", $helpers)));

        self::assertSame([], $exits->redirects);
        self::assertCount(1, $exits->opaque);
    }

    public function testReadsAHelperCalledFromTwoPlacesOnce(): void
    {
        $exits = $this->exits($this->onPost(
            ['if ($a) {', '    $this->go(\'/x\');', '} else {', '    $this->go(\'/y\');', '}'],
            '$a = true',
            $this->goHelper(),
        ));

        // 書き込みは go() の中の1か所。2か所から呼ばれても、出口の数は書き込みの数。呼び出しが条件の中にある。
        self::assertCount(1, $exits->redirects);
        self::assertTrue($exits->redirects[0]->conditional);
        self::assertSame('branch', $exits->redirects[0]->conditionalBecause);
    }

    /**
     * @return array<string,array{list<string>,bool}> 呼び出しの置き方 → 条件つきとみなすか
     */
    public static function branches(): array
    {
        return [
            'a single branch' => [['if ($a) {', '    $this->go(\'/x\');', '}'], true],
            // どの枝も go() を呼んでいても、最上位の文ではないので「必ず」とは数えない
            'both branches' => [
                ['if ($a) {', '    $this->go(\'/x\');', '} else {', '    $this->go(\'/y\');', '}'],
                true,
            ],
            'an if without else' => [
                ['if ($a) {', '    $this->go(\'/x\');', '} elseif ($b) {', '    $this->go(\'/y\');', '}'],
                true,
            ],
            'if, elseif and else' => [
                [
                    'if ($a) {',
                    '    $this->go(\'/x\');',
                    '} elseif ($b) {',
                    '    $this->go(\'/y\');',
                    '} else {',
                    '    $this->go(\'/z\');',
                    '}',
                ],
                true,
            ],
            'else branch without a location' => [
                ['if ($a) {', '    $this->go(\'/x\');', '} else {', '    $this->stay();', '}'],
                true,
            ],
            'a try block' => [['try {', '    $this->go(\'/x\');', '} catch (\\Throwable) {', '}'], true],
            'after an early return' => [['if ($a) {', '    return $this;', '}', '$this->go(\'/x\');'], true],
            'after an early throw' => [
                ['if ($a) {', '    throw new \\LogicException();', '}', '$this->go(\'/x\');'],
                true,
            ],
            'after a return inside a closure' => [
                ['$f = function () {', '    return 1;', '};', '$this->go(\'/x\');'],
                false,
            ],
            'a loop' => [['foreach ([1] as $i) {', '    $this->go(\'/x\');', '}'], true],
            'a switch' => [['switch ($a) {', '    case 1:', '        $this->go(\'/x\');', '        break;', '}'], true],
            'a logical operator' => [['$a && $this->go(\'/x\');'], true],
            'straight line' => [['$this->go(\'/x\');'], false],
        ];
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('branches')]
    public function testSaysWhetherALocationIsReachedOnEveryPath(array $statements, bool $conditional): void
    {
        $exits = $this->exits($this->onPost(
            $statements,
            '$a = true, $b = true',
            $this->goHelper() . "\n\n" . $this->method('stay', []),
        ));

        // go() は引数のパスを書く。ここで見るのは、呼び出し側の条件が出口に伝わるか
        self::assertNotSame([], $exits->redirects);
        self::assertSame($conditional, $exits->redirects[0]->conditional);
    }

    /**
     * @return array<string,array{string,bool}> 呼び出し → opaque になるか
     */
    public static function calls(): array
    {
        return [
            'the resource itself' => ['($this->writer)($this, Code::OK, \'/x\');', true],
            'a function given this' => ['handle($this);', true],
            'a method given this' => ['$helper->apply($this);', true],
            'a static call given this' => ['Helper::apply($this);', true],
            'a constructor given this' => ['new Helper($this);', true],
            'the code' => ['handle($this->code);', true],
            'the headers' => ['handle($this->headers);', true],
            'this inside an array' => ['handle([$this, \'onGet\']);', true],
            'the body' => ['handle($this->body);', false],
            'a plain call' => ['handle(\'/x\');', false],
            'a method of this that is not found, with the chain read' => ['$this->unknown();', false],
        ];
    }

    #[DataProvider('calls')]
    public function testFlagsACallThatReceivesThisOrTheCodeAsOpaque(string $call, bool $opaque): void
    {
        $exits = $this->exits($this->onPost([$call]));

        self::assertCount($opaque ? 1 : 0, $exits->opaque, $call);
        if ($opaque) {
            self::assertSame('src/Resource/Page/Probe.php', $exits->opaque[0]->file);
            self::assertSame(12, $exits->opaque[0]->line);
        }
    }

    public function testReadsThePathsGivenToAnOpaqueCall(): void
    {
        $exits = $this->exits($this->onPost([
            "(\$this->writer)(\$this, Code::OK, sprintf('/item?id=%s', 1), '/other?a=' . \$x, \$y);",
        ]));

        self::assertSame(['/item', '/other'], $exits->opaque[0]->paths);
    }

    public function testASuspectedHelperNobodyReadMakesTheExitsOpaque(): void
    {
        $this->write('WithTrait', "trait WithTrait\n{\n}");
        $exits = $this->exits("use WithTrait;\n\n" . $this->onPost(['$this->fromTrait();']));

        self::assertCount(1, $exits->opaque);
        self::assertSame('$this->fromTrait()', $exits->opaque[0]->call);
    }

    public function testAHelperThatATraitMayReplaceIsOpaque(): void
    {
        // 親の leave() を呼ぶが、子がトレイトを使う。トレイトの leave() が置き換えているかもしれない。
        $this->write('Base', "abstract class Base extends ResourceObject\n{\n"
            . $this->indent($this->method('leave', [
                '$this->code = Code::SEE_OTHER;',
                "\$this->headers['Location'] = '/from-base';",
            ], 'protected')) . "\n}");
        $this->write('Marker', "trait Marker\n{\n}");
        $exits = $this->exits("use Marker;\n\n" . $this->onPost(['$this->leave();']), 'Base');

        self::assertSame([], $exits->redirects);
        self::assertCount(1, $exits->opaque);
        self::assertSame('$this->leave()', $exits->opaque[0]->call);
    }

    public function testReadsHelpersThatCallEachOtherWithoutExploding(): void
    {
        // 14 個の helper が互いに全部を呼ぶ。深さ4まででも、経路ごとに数えると終わらない。
        $helpers = [];
        for ($i = 0; $i < 14; ++$i) {
            $calls = array_map(static fn (int $j): string => '$this->h' . $j . '();', range(0, 13));
            $helpers[] = $this->method('h' . $i, $calls);
        }
        $exits = $this->exits($this->onPost(['$this->h0();'], '', implode("\n\n", $helpers)));

        self::assertSame([], $exits->redirects);
        self::assertSame([], $exits->opaque);
    }

    public function testReadsTheUnreadableWritesOfTheHeaders(): void
    {
        $cases = [
            'a variable key' => '$this->headers[$name] = \'/x\';',
            'a concatenated key' => '$this->headers[\'Loc\' . \'ation\'] = \'/x\';',
            'a merged array' => '$this->headers = array_merge($this->headers, [\'Location\' => \'/x\']);',
            'a spread array' => '$this->headers = [...$more, \'Location\' => \'/x\'];',
            'an unset' => 'unset($this->headers[\'Location\']);',
            'an append assignment' => '$this->headers[\'Location\'] .= \'/x\';',
            'a reference' => '$headers = &$this->headers;',
        ];
        foreach ($cases as $name => $write) {
            $exits = $this->exits($this->onPost(['$this->code = Code::SEE_OTHER;', $write]));

            self::assertSame(
                ['unreadable_header_write'],
                array_map(static fn ($exit): string => $exit->reason, $exits->redirects),
                $name,
            );
            self::assertTrue($exits->redirects[0]->conditional, $name);
        }
        // 別の文字列キーなら関係ない
        $exits = $this->exits($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Content-Type'] = 'text/plain';",
            "\$this->headers['Location'] = '/x';",
        ]));
        self::assertCount(1, $exits->redirects);
        self::assertFalse($exits->redirects[0]->conditional);
    }

    public function testReadsAnyConstantNamedLocationAsTheHeaderName(): void
    {
        foreach (['self::LOCATION', 'ResponseHeader::LOCATION', 'static::Location'] as $key) {
            $exits = $this->exits($this->onPost([
                '$this->code = Code::SEE_OTHER;',
                "\$this->headers[{$key}] = '/x';",
            ]));

            self::assertSame(['/x'], array_map(static fn ($exit): ?string => $exit->path, $exits->redirects), $key);
        }
    }

    public function testReadsTheLocationOfAWholeHeadersArray(): void
    {
        $exits = $this->exits($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers = ['X-A' => 'b', 'location' => '/x'];",
        ]));

        self::assertSame(['/x'], array_map(static fn ($exit): ?string => $exit->path, $exits->redirects));
        self::assertFalse($exits->redirects[0]->conditional);
    }

    public function testASeeOtherWithoutAnyLocationIsCertainOnlyWhenItIsOnEveryPath(): void
    {
        $certain = $this->exits($this->onPost(['$this->code = Code::SEE_OTHER;']));
        self::assertNotNull($certain->redirectWithoutLocation);
        self::assertSame(12, $certain->redirectWithoutLocation['line']);

        $guarded = $this->exits($this->onPost(
            ['if ($a) {', '    return $this;', '}', '$this->code = Code::SEE_OTHER;'],
            '$a = true',
        ));
        self::assertNull($guarded->redirectWithoutLocation);
        self::assertSame(
            ['redirect_without_location'],
            array_map(static fn ($exit): string => $exit->reason, $guarded->redirects),
        );

        // 201 は Location が無ければリダイレクトではない
        $created = $this->exits($this->onPost(['$this->code = Code::CREATED;']));
        self::assertNull($created->redirectWithoutLocation);
        self::assertSame([], $created->redirects);
    }

    public function testACodeAndALocationInTheSameBodyAreCertainOnlyWhenNothingElseWritesThem(): void
    {
        $other = $this->exits($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = '/x';",
            'if ($a) {',
            '    $this->code = Code::BAD_REQUEST;',
            '}',
        ], '$a = true'));
        self::assertTrue($other->redirects[0]->conditional);
        self::assertSame('other_writes', $other->redirects[0]->conditionalBecause);

        $overwritten = $this->exits($this->onPost([
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = '/x';",
            '$this->code = Code::OK;',
        ]));
        self::assertSame([], $overwritten->redirects);

        $earlier = $this->exits($this->onPost([
            '$this->code = Code::OK;',
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = '/x';",
        ]));
        self::assertFalse($earlier->redirects[0]->conditional);
    }

    public function testCollectsTheErrorCodesAMethodMayAnswer(): void
    {
        $exits = $this->exits($this->onPost([
            'if ($a) {',
            '    $this->code = Code::NOT_FOUND;',
            '} else {',
            '    $this->code = $a ? 422 : Code::OK;',
            '}',
            '$this->code = Code::OK;',
        ], '$a = true'));

        self::assertSame([404, 422], array_column($exits->errorCodes, 'code'));
        self::assertSame('Code::NOT_FOUND', $exits->errorCodes[0]['expression']);
    }

    /** `$this->go(string $path)`: 引数のパスを Location に書く、リダイレクトのヘルパー */
    private function goHelper(): string
    {
        return $this->method('go', [
            '$this->code = Code::SEE_OTHER;',
            "\$this->headers['Location'] = \$path;",
        ], 'private', 'string $path');
    }

    /** @param list<string> $statements */
    private function onPost(array $statements, string $parameters = '', string $members = ''): string
    {
        $body = implode("\n", array_map(static fn (string $line): string => '    ' . $line, $statements));

        return "public function onPost({$parameters}): static\n{\n{$body}\n\n    return \$this;\n}"
            . ($members === '' ? '' : "\n\n" . $members);
    }

    /** @param list<string> $statements */
    private function method(
        string $name,
        array $statements,
        string $visibility = 'private',
        string $parameters = '',
    ): string {
        $body = implode("\n", array_map(static fn (string $line): string => '    ' . $line, $statements));

        return "{$visibility} function {$name}({$parameters}): void\n{\n{$body}\n}";
    }

    private function exits(string $members, string $extends = 'ResourceObject'): MethodExits
    {
        $this->write('Probe', "class Probe extends {$extends}\n{\n" . $this->indent($members) . "\n}");
        $workspace = WorkspaceContext::fromRoot($this->root)->value;
        self::assertNotNull($workspace);
        $project = Project::fromRoot($workspace->root());
        self::assertNotNull($project);
        $uri = ResourceUri::fromString('page://self/probe');
        self::assertNotNull($uri);
        $file = $workspace->root() . '/src/Resource/Page/Probe.php';
        $chain = (new ResourceClassChainReader($workspace, $project))->chain(
            new ResourceResolution($uri, $file, 'Acme\Probe\Resource\Page\Probe'),
        );
        $method = $chain->method('onPost');
        self::assertNotNull($method);

        return (new LinkExitsReader())->read($chain, $method);
    }

    private function write(string $class, string $declaration): void
    {
        $header = "<?php\n\nnamespace Acme\\Probe\\Resource\\Page;\n\n"
            . "use BEAR\\Resource\\Code;\nuse BEAR\\Resource\\ResourceObject;\n\n";
        self::assertNotFalse(file_put_contents(
            $this->root . '/src/Resource/Page/' . $class . '.php',
            $header . $declaration . "\n",
        ));
    }

    private function indent(string $members): string
    {
        return implode("\n", array_map(
            static fn (string $line): string => $line === '' ? '' : '    ' . $line,
            explode("\n", $members),
        ));
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
