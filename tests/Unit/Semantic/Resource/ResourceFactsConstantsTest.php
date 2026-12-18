<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceAttributeFact;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFacts;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceRelationFact;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

use function Amp\Promise\wait;

/**
 * `src`, `href` and `uri` written as an expression of constants are evaluated, and say where they were not.
 * The expressions themselves are covered by StaticConstantExpressionTest; this is the facts layer around it.
 */
final class ResourceFactsConstantsTest extends TestCase
{
    private const ENDPOINTS = <<<'PHP'
<?php
namespace Acme\App\Resource;

final class Endpoints
{
    public const STOCK = 'app://self/stock';
    public const QUERY = '{?code}';
    public const AUTHOR = 'app://self/authors/1';
}
PHP;

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            $this->removeTree($this->root);
        }
    }

    public function testAnEmbedWhoseSrcIsAnExpressionOfConstantsIsARelationWithItsTemplate(): void
    {
        $workspace = $this->project([
            'src/Resource/Endpoints.php' => self::ENDPOINTS,
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Acme\App\Resource\Endpoints as Api;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    private const PAGE = 'app://self/page';

    #[Embed(rel: 'stock', src: Api::STOCK . Api::QUERY)]
    #[Embed(rel: 'author', src: Api::AUTHOR)]
    #[Embed(rel: 'self', src: self::PAGE . '{?id}')]
    #[Embed(rel: 'written', src: 'app://self/written{?id}')]
    #[Link(rel: 'next', href: self::PAGE)]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/item');

        self::assertSame([], $facts->unresolvedRelations);
        $rows = array_map(static fn (ResourceRelationFact $relation): array => [
            $relation->kind,
            $relation->rel,
            $relation->targetUri->uri(),
            $relation->resolvedFrom,
            $relation->template,
            $relation->declaringClass,
        ], $facts->outgoingRelations);
        sort($rows);
        $class = 'Acme\\App\\Resource\\App\\Item';
        self::assertSame(
            [
                ['embed', 'author', 'app://self/authors/1', 'constant_expression', 'app://self/authors/1', $class],
                ['embed', 'self', 'app://self/page', 'constant_expression', 'app://self/page{?id}', $class],
                ['embed', 'stock', 'app://self/stock', 'constant_expression', 'app://self/stock{?code}', $class],
                ['embed', 'written', 'app://self/written', null, null, $class],
                ['link', 'next', 'app://self/page', 'constant_expression', 'app://self/page', $class],
            ],
            $rows,
        );
        // the relation is written where the attribute is, a line the file's own text confirms
        foreach ($facts->outgoingRelations as $relation) {
            self::assertSame(
                substr_count((string) file_get_contents($relation->sourceFile), "\n", 0, $relation->byteOffset) + 1,
                $relation->line,
            );
        }
        // the file a constant was read from is among the evidence
        self::assertContains('src/Resource/Endpoints.php', array_map(
            static fn ($provenance): string => (string) $provenance->path,
            $this->provenance($workspace, 'app://self/item'),
        ));
    }

    public function testTheArgumentKeepsWhatIsWrittenAndSaysWhatItEvaluatesTo(): void
    {
        $workspace = $this->project([
            'src/Resource/Endpoints.php' => self::ENDPOINTS,
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Acme\App\Resource\Endpoints;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[Embed(rel: 'stock', src: Endpoints::STOCK . Endpoints::QUERY)]
    #[Embed(rel: 'plain', src: 'app://self/plain')]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/item');

        $arguments = [];
        foreach ($facts->attributes as $attribute) {
            foreach ($attribute->arguments as $argument) {
                if ($argument->name === 'src') {
                    $arguments[] = $argument;
                }
            }
        }
        self::assertCount(2, $arguments);
        // a literal is what it always was
        $plain = array_values(array_filter($arguments, static fn ($a): bool => $a->valueType === 'string'));
        self::assertCount(1, $plain);
        self::assertSame('app://self/plain', $plain[0]->value);
        self::assertNull($plain[0]->evaluated);
        self::assertNull($plain[0]->detail);
        // an expression stays `dynamic`, with the evaluated string and the text it was read from
        $dynamic = array_values(array_filter($arguments, static fn ($a): bool => $a->valueType === 'dynamic'));
        self::assertCount(1, $dynamic);
        self::assertNull($dynamic[0]->value);
        self::assertSame('app://self/stock{?code}', $dynamic[0]->evaluated);
        self::assertNull($dynamic[0]->detail);
        self::assertSame('Endpoints::STOCK . Endpoints::QUERY', $dynamic[0]->expression);
    }

    public function testAnInheritedAttributeReadsSelfInTheClassThatWritesItNotTheOneThatRedeclares(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

abstract class Base extends ResourceObject
{
    protected const SRC = 'app://self/from-base';

    #[Embed(rel: 'one', src: self::SRC)]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/App/Child.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

class Child extends Base
{
    protected const SRC = 'app://self/from-child';
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        // `self::` is Base: PHP resolves it where the attribute is written, so the redeclaration does not apply
        self::assertSame(['app://self/from-base'], array_map(
            static fn (ResourceRelationFact $relation): string => $relation->targetUri->uri(),
            $facts->outgoingRelations,
        ));
        self::assertSame('Acme\\App\\Resource\\App\\Base', $facts->outgoingRelations[0]->declaringClass);
        self::assertSame('app://self/child', $facts->outgoingRelations[0]->sourceUri->uri());
    }

    public function testDependsOnRefreshAndPurgeEvaluateTheirUriAndStayDynamic(): void
    {
        $workspace = $this->project([
            'src/Resource/Endpoints.php' => self::ENDPOINTS,
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Acme\App\Resource\Endpoints;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[DependsOn(uri: Endpoints::STOCK . Endpoints::QUERY)]
    #[DependsOn(Endpoints::AUTHOR)]
    public function onGet(): static
    {
        return $this;
    }

    #[Refresh(uri: self::STOCK)]
    #[Purge(uri: Endpoints::AUTHOR)]
    public function onPut(): static
    {
        return $this;
    }

    private const STOCK = 'app://self/own-stock';
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/item');

        $rows = array_map(static function (ResourceAttributeFact $attribute): array {
            $argument = $attribute->arguments[0];

            return [$attribute->name, $argument->valueType, $argument->value, $argument->evaluated, $argument->detail];
        }, $facts->attributes);
        sort($rows);
        self::assertSame(
            [
                ['DependsOn', 'dynamic', null, 'app://self/authors/1', null],
                ['DependsOn', 'dynamic', null, 'app://self/stock{?code}', null],
                ['Purge', 'dynamic', null, 'app://self/authors/1', null],
                ['Refresh', 'dynamic', null, 'app://self/own-stock', null],
            ],
            $rows,
        );
    }

    public function testAnExpressionThatCannotBeEvaluatedSaysWhyInsteadOfDisappearing(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

enum Kind: string
{
    case Stock = 'app://self/stock';
}

class Item extends ResourceObject
{
    #[Embed(rel: 'enum', src: Kind::Stock)]
    #[Embed(rel: 'global', src: SOME_GLOBAL)]
    #[Embed(rel: 'interpolated', src: "app://self/{$x}")]
    #[Embed(rel: 'call', src: strtolower('APP://SELF/X'))]
    #[Embed(rel: 'missing', src: self::NOT_DECLARED)]
    #[Embed(rel: 'unread', src: \Vendor\Lib\Routes::STOCK)]
    #[Embed(rel: 'late', src: static::SRC)]
    #[Link(rel: 'array', href: self::ROUTES)]
    #[Embed(rel: 'notUri', src: self::TEXT)]
    public function onGet(): static
    {
        return $this;
    }

    private const ROUTES = ['a' => 'app://self/a'];
    private const TEXT = 'not a uri';
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/item');

        self::assertSame([], $facts->outgoingRelations);
        $details = [];
        foreach ($facts->unresolvedRelations as $unresolved) {
            $details[$unresolved->rel] = [$unresolved->reason, $unresolved->detail];
        }
        ksort($details);
        self::assertSame(
            [
                'array' => ['not_literal', 'not_a_string'],
                'call' => ['not_literal', 'unsupported_expression: function_call'],
                'enum' => ['not_literal', 'constant_not_read: Acme\\App\\Resource\\App\\Kind::Stock'],
                'global' => ['not_literal', 'unsupported_expression: global_constant'],
                'interpolated' => ['invalid_uri', 'unsupported_string: interpolated_or_heredoc'],
                'late' => ['not_literal', 'unsupported_expression: late_static_binding'],
                'missing' => [
                    'not_literal',
                    'constant_not_read: Acme\\App\\Resource\\App\\Item::NOT_DECLARED'
                    . ' (class BEAR\\Resource\\ResourceObject not read)',
                ],
                'notUri' => ['invalid_uri', 'evaluated_not_a_resource_uri: not a uri'],
                'unread' => ['not_literal', 'constant_not_read: Vendor\\Lib\\Routes::STOCK'],
            ],
            $details,
        );
    }

    public function testARelWrittenAsConstantsIsEvaluatedAndIsNotAnEmptyRel(): void
    {
        $workspace = $this->project([
            'src/Resource/Rels.php' => "<?php\nnamespace Acme\\App\\Resource;\n\nfinal class Rels\n{\n"
                . "    public const NEXT = 'next';\n}\n",
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Acme\App\Resource\Rels;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    private const REL = 'foot';

    #[Embed(rel: self::REL, src: 'app://self/a')]
    #[Embed(self::REL . 'er', 'app://self/b')]
    #[Embed(rel: 'plain', src: 'app://self/c')]
    #[Link(rel: Rels::NEXT, href: 'app://self/d')]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/item');

        self::assertSame([], $facts->unresolvedRelations);
        $rows = array_map(static fn (ResourceRelationFact $relation): array => [
            $relation->kind,
            $relation->rel,
            $relation->targetUri->uri(),
        ], $facts->outgoingRelations);
        sort($rows);
        self::assertSame(
            [
                ['embed', 'foot', 'app://self/a'],
                ['embed', 'footer', 'app://self/b'],
                ['embed', 'plain', 'app://self/c'],
                ['link', 'next', 'app://self/d'],
            ],
            $rows,
        );
    }

    public function testARelThatCannotBeReadIsUnresolvedForRelNotAnEmptyRel(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[Embed(rel: \Vendor\Lib\Rels::HEADER, src: 'app://self/a')]
    #[Embed(rel: SOME_GLOBAL, src: self::NOT_DECLARED)]
    #[Embed(rel: self::NUMBER, src: 'app://self/c')]
    #[Link(rel: strtolower('NEXT'), href: 'app://self/d')]
    #[Embed(rel: 'plain', src: 'app://self/e')]
    public function onGet(): static
    {
        return $this;
    }

    private const NUMBER = 5;
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/item');

        // an embed or link whose rel is not known is not a relation with rel ''
        self::assertSame(['plain'], array_map(
            static fn (ResourceRelationFact $relation): string => $relation->rel,
            $facts->outgoingRelations,
        ));
        $rows = array_map(static fn ($unresolved): array => [
            $unresolved->kind,
            $unresolved->rel,
            $unresolved->argument,
            $unresolved->reason,
            $unresolved->expression,
            $unresolved->detail,
        ], $facts->unresolvedRelations);
        sort($rows);
        self::assertSame(
            [
                ['embed', '', 'rel', 'not_literal', 'SOME_GLOBAL', 'unsupported_expression: global_constant'],
                [
                    'embed',
                    '',
                    'rel',
                    'not_literal',
                    '\\Vendor\\Lib\\Rels::HEADER',
                    'constant_not_read: Vendor\\Lib\\Rels::HEADER',
                ],
                ['embed', '', 'rel', 'not_literal', 'self::NUMBER', 'not_a_string'],
                ['link', '', 'rel', 'not_literal', "strtolower('NEXT')", 'unsupported_expression: function_call'],
            ],
            $rows,
        );
        // the attribute is still said to be where it is written
        foreach ($facts->unresolvedRelations as $unresolved) {
            self::assertSame(
                substr_count((string) file_get_contents($unresolved->sourceFile), "\n", 0, $unresolved->byteOffset) + 1,
                $unresolved->line,
            );
        }
    }

    public function testAnEmbedWhoseRelCannotBeReadStillCountsWhereTheBodyIsReplacedButNamesNoRel(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[Embed(rel: \Vendor\Lib\Rels::HEADER, src: 'app://self/a')]
    public function onGet(): static
    {
        $this->body = ['id' => 1];

        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/item');

        self::assertCount(1, $facts->methods[0]->embedReplacements);
        self::assertSame([], $facts->methods[0]->embedReplacements[0]['rels']);
    }

    public function testAConstantOfTheResourceItselfIsReadFromItsOwnFileNotFromAClassOfTheSameName(): void
    {
        // autoload-dev maps the same namespace to a directory of fakes, and both directories declare the class
        $workspace = $this->project([
            'composer.json' => '{"autoload":{"psr-4":{"Acme\\\\App\\\\":"src/"}},'
                . '"autoload-dev":{"psr-4":{"Acme\\\\App\\\\Resource\\\\Page\\\\":"tests/Fake/Resource/Page"}}}',
            'src/Resource/Page/Shadowed.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

class Shadowed extends ResourceObject
{
    public const SRC = 'page://self/header';

    #[Embed(rel: 'self', src: self::SRC)]
    #[Embed(rel: 'named', src: Shadowed::SRC . '{?id}')]
    #[Embed(rel: 'qualified', src: \Acme\App\Resource\Page\Shadowed::SRC)]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
            'tests/Fake/Resource/Page/Shadowed.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use BEAR\Resource\ResourceObject;

class Shadowed extends ResourceObject
{
    public const SRC = 'page://self/footer';

    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $result = (new ResourceFactsQuery())->describeInWorkspace($workspace, 'page://self/shadowed');
        $facts = $result->value;

        self::assertInstanceOf(ResourceFacts::class, $facts);
        self::assertSame('src/Resource/Page/Shadowed.php', substr($facts->resource->file, strlen($this->root) + 1));
        self::assertSame([], $facts->unresolvedRelations);
        $rows = array_map(static fn (ResourceRelationFact $relation): array => [
            $relation->rel,
            $relation->targetUri->uri(),
        ], $facts->outgoingRelations);
        sort($rows);
        self::assertSame(
            [
                ['named', 'page://self/header'],
                ['qualified', 'page://self/header'],
                ['self', 'page://self/header'],
            ],
            $rows,
        );
        // the fake's file was not read for the Resource's own constant
        self::assertNotContains('tests/Fake/Resource/Page/Shadowed.php', array_map(
            static fn ($provenance): string => (string) $provenance->path,
            $result->provenance,
        ));
    }

    public function testEditingTheFileThatHoldsAConstantChangesTheTarget(): void
    {
        $workspace = $this->project([
            'src/Resource/Endpoints.php' => self::ENDPOINTS,
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Acme\App\Resource\Endpoints;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[Embed(rel: 'stock', src: Endpoints::STOCK)]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);
        $query = new ResourceFactsQuery();

        $before = $this->factsWith($query, $workspace, 'app://self/item');
        self::assertSame('app://self/stock', $before->outgoingRelations[0]->targetUri->uri());

        // a longer value, so the file's size differs even when the timestamp does not
        file_put_contents(
            $this->root . '/src/Resource/Endpoints.php',
            str_replace('app://self/stock', 'app://self/inventory', self::ENDPOINTS),
        );
        clearstatcache();
        $after = $this->factsWith($query, $workspace, 'app://self/item');

        self::assertSame('app://self/inventory', $after->outgoingRelations[0]->targetUri->uri());
    }

    public function testAClassThatAppearsLaterIsReadWhenItDidNotExistBefore(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Acme\App\Resource\Endpoints;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[Embed(rel: 'stock', src: Endpoints::STOCK)]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);
        $query = new ResourceFactsQuery();

        $before = $this->factsWith($query, $workspace, 'app://self/item');
        self::assertSame([], $before->outgoingRelations);
        self::assertSame(
            'constant_not_read: Acme\\App\\Resource\\Endpoints::STOCK',
            $before->unresolvedRelations[0]->detail,
        );

        file_put_contents($this->root . '/src/Resource/Endpoints.php', self::ENDPOINTS);
        $after = $this->factsWith($query, $workspace, 'app://self/item');

        self::assertSame('app://self/stock', $after->outgoingRelations[0]->targetUri->uri());
        self::assertSame([], $after->unresolvedRelations);
    }

    public function testTheHandlerSaysWhatWasEvaluatedAndWhatWasNot(): void
    {
        $workspace = $this->project([
            'src/Resource/Endpoints.php' => self::ENDPOINTS,
            'src/Resource/App/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Acme\App\Resource\Endpoints;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

class Item extends ResourceObject
{
    #[Embed(rel: 'stock', src: Endpoints::STOCK . Endpoints::QUERY)]
    #[Embed(rel: 'global', src: SOME_GLOBAL)]
    #[Embed(rel: 'plain', src: 'app://self/plain')]
    #[DependsOn(uri: Endpoints::AUTHOR)]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);
        $handler = new SemanticQueryHandler($workspace->root());

        $described = wait($handler->describeResource('app://self/item'))['data'];
        $attributes = wait($handler->describeResourceAttributes('app://self/item'))['data']['attributes'];

        $relations = [];
        foreach ($described['relationsOut'] as $relation) {
            $relations[$relation['rel']] = $relation;
        }
        self::assertSame('constant_expression', $relations['stock']['resolvedFrom']);
        self::assertSame('app://self/stock{?code}', $relations['stock']['template']);
        // a relation written as a literal carries neither: they are absent, not null
        self::assertArrayNotHasKey('resolvedFrom', $relations['plain']);
        self::assertArrayNotHasKey('template', $relations['plain']);
        self::assertArrayNotHasKey('origin', $relations['plain']);

        $unresolved = $described['relationsOutCoverage']['unresolved'][0];
        self::assertSame('global', $unresolved['rel']);
        self::assertSame('unsupported_expression: global_constant', $unresolved['detail']);

        $arguments = [];
        foreach ($attributes as $attribute) {
            foreach ($attribute['arguments'] as $argument) {
                if (in_array($argument['name'] ?? null, ['src', 'uri'], true)) {
                    $arguments[] = $argument;
                }
            }
        }
        $evaluated = array_values(array_filter($arguments, static fn (array $a): bool => isset($a['evaluated'])));
        self::assertSame(
            [
                ['value' => 'app://self/authors/1', 'resolvedFrom' => 'constant_expression'],
                ['value' => 'app://self/stock{?code}', 'resolvedFrom' => 'constant_expression'],
            ],
            $this->sorted(array_column($evaluated, 'evaluated')),
        );
        $refused = array_values(array_filter($arguments, static fn (array $a): bool => isset($a['detail'])));
        self::assertCount(1, $refused);
        self::assertSame('SOME_GLOBAL', $refused[0]['expression']);
        self::assertArrayNotHasKey('evaluated', $refused[0]);
    }

    /** @param array<string,string> $files */
    private function project(array $files): WorkspaceContext
    {
        $this->root = sys_get_temp_dir() . '/bear-facts-constants-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root, 0777, true));
        $this->root = (string) realpath($this->root);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Acme\\\\App\\\\":"src/"}}}');
        foreach ($files as $path => $source) {
            $file = $this->root . '/' . $path;
            self::assertTrue(is_dir(dirname($file)) || mkdir(dirname($file), 0777, true));
            file_put_contents($file, $source);
        }
        $workspace = WorkspaceContext::fromRoot($this->root)->value;
        self::assertInstanceOf(WorkspaceContext::class, $workspace);

        return $workspace;
    }

    private function facts(WorkspaceContext $workspace, string $uri): ResourceFacts
    {
        return $this->factsWith(new ResourceFactsQuery(), $workspace, $uri);
    }

    private function factsWith(ResourceFactsQuery $query, WorkspaceContext $workspace, string $uri): ResourceFacts
    {
        $result = $query->describeInWorkspace($workspace, $uri);

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);

        return $result->value;
    }

    /** @return list<\Suzumaze\BearPhpactor\Semantic\Result\Provenance> */
    private function provenance(WorkspaceContext $workspace, string $uri): array
    {
        return (new ResourceFactsQuery())->describeInWorkspace($workspace, $uri)->provenance;
    }

    /**
     * @param list<mixed> $values
     * @return list<mixed>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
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
