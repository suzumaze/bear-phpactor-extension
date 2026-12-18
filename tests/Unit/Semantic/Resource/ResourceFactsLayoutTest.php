<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Project\ProjectDiagnostics;
use Suzumaze\BearPhpactor\Semantic\Project\ProjectDiagnosticsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFacts;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceIncomingRelations;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceIncomingRelationsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceRelationFact;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

use function Amp\Promise\wait;

/**
 * A layout is a class attribute extending AbstractResourceLayout; each entry of its EMBED is embedded by onGet().
 * What BEAR.Resource rejects is reported as a problem, and what cannot be read is said, never taken for "no layout".
 */
final class ResourceFactsLayoutTest extends TestCase
{
    private const LAYOUT = <<<'PHP'
<?php
namespace Acme\App\Layout;

use Attribute;
use BEAR\Resource\Annotation\AbstractResourceLayout;

#[Attribute(Attribute::TARGET_CLASS)]
final class ContentPage extends AbstractResourceLayout
{
    public const EMBED = [
        'header' => 'page://self/header',
        'footer' => '/footer{?id}',
    ];
}
PHP;

    private const PAGE = <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\ContentPage;
use BEAR\Resource\ResourceObject;

#[ContentPage]
class Item extends ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP;

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            $this->removeTree($this->root);
        }
    }

    public function testEachEntryOfTheLayoutsEmbedIsARelationOfOnGetWrittenInTheLayoutsFile(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Item.php' => self::PAGE,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');

        $layout = $facts->layout;
        self::assertNotNull($layout);
        self::assertSame('ContentPage', $layout->name);
        self::assertSame('Acme\\App\\Layout\\ContentPage', $layout->class);
        self::assertSame('src/Layout/ContentPage.php', $layout->file);
        self::assertSame(8, $layout->line);
        self::assertSame('src/Resource/Page/Item.php', $layout->attributeFile);
        self::assertSame(7, $layout->attributeLine);
        self::assertTrue($layout->appliesToOnGet);
        self::assertSame([], $layout->problems);
        self::assertSame('Acme\\App\\Layout\\ContentPage', $layout->embedDeclaredIn);
        self::assertSame(
            [
                ['header', 'page://self/header', 'page://self/header', 'src/Layout/ContentPage.php', 11],
                ['footer', 'page://self/footer', '/footer{?id}', 'src/Layout/ContentPage.php', 12],
            ],
            array_map(static fn ($part): array => [
                $part->rel,
                $part->targetUri?->uri(),
                $part->template,
                $part->file,
                $part->line,
            ], $layout->parts),
        );
        $source = (string) file_get_contents($this->root . '/src/Layout/ContentPage.php');
        self::assertSame("'header' => 'page://self/header'", substr(
            $source,
            $layout->parts[0]->byteStart,
            $layout->parts[0]->byteEnd - $layout->parts[0]->byteStart,
        ));

        self::assertSame(
            [
                ['embed', 'footer', 'page://self/footer', '/footer{?id}'],
                ['embed', 'header', 'page://self/header', null],
            ],
            array_map(static fn (ResourceRelationFact $relation): array => [
                $relation->kind,
                $relation->rel,
                $relation->targetUri->uri(),
                $relation->template,
            ], $facts->outgoingRelations),
        );
        foreach ($facts->outgoingRelations as $relation) {
            self::assertSame(ResourceRelationFact::ORIGIN_LAYOUT, $relation->origin);
            self::assertSame('page://self/item', $relation->sourceUri->uri());
            self::assertSame('onGet', $relation->sourceMethod);
            self::assertSame('onGet', $relation->targetMethod);
            self::assertSame($this->root . '/src/Layout/ContentPage.php', $relation->sourceFile);
            self::assertSame('Acme\\App\\Layout\\ContentPage', $relation->declaringClass);
        }
        // the layout file is among the evidence, and is not a class attribute the extension lists
        self::assertContains('src/Layout/ContentPage.php', $this->evidence($workspace, 'page://self/item'));
        self::assertSame([], $facts->classAttributesNotRead);
        self::assertSame([], $facts->attributes);
    }

    public function testAnEmbedInheritedFromAnotherLayoutAndExtendedWithUnionKeepsTheLeftEntries(): void
    {
        $workspace = $this->project([
            'src/Layout/Base.php' => <<<'PHP'
<?php
namespace Acme\App\Layout;

use BEAR\Resource\Annotation\AbstractResourceLayout;

abstract class Base extends AbstractResourceLayout
{
    public const HEADER = 'page://self/header';
    public const EMBED = ['header' => self::HEADER, 'nav' => 'page://self/nav'];
}
PHP,
            'src/Layout/Wide.php' => <<<'PHP'
<?php
namespace Acme\App\Layout;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Wide extends Base
{
    public const EMBED = ['nav' => 'page://self/wide-nav'] + parent::EMBED + ['side' => '/side'];
}
PHP,
            'src/Layout/Plain.php' => <<<'PHP'
<?php
namespace Acme\App\Layout;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Plain extends Base
{
}
PHP,
            'src/Resource/Page/Wide.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\Wide as Layout;

#[Layout]
class Wide extends \BEAR\Resource\ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/Page/Plain.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\Plain;

#[Plain]
class Plain extends \BEAR\Resource\ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $wide = $this->facts($workspace, 'page://self/wide')->layout;
        self::assertNotNull($wide);
        // the left array wins and keeps its order; a key keeps the place where it first appears
        self::assertSame(
            [
                ['nav', 'page://self/wide-nav', 'Acme\\App\\Layout\\Wide'],
                ['header', 'page://self/header', 'Acme\\App\\Layout\\Base'],
                ['side', 'page://self/side', 'Acme\\App\\Layout\\Wide'],
            ],
            array_map(
                static fn ($part): array => [$part->rel, $part->targetUri?->uri(), $part->declaringClass],
                $wide->parts,
            ),
        );
        self::assertSame('Acme\\App\\Layout\\Wide', $wide->embedDeclaredIn);

        // a layout that declares none of its own takes its parent's: only AbstractResourceLayout's is not enough
        $plain = $this->facts($workspace, 'page://self/plain')->layout;
        self::assertNotNull($plain);
        self::assertSame(['header', 'nav'], array_column($this->rows($plain->parts, ['rel']), 'rel'));
        self::assertSame('Acme\\App\\Layout\\Base', $plain->embedDeclaredIn);
        self::assertSame([], $plain->problems);
    }

    public function testALayoutThatDeclaresNoEmbedOfItsOwnIsAProblemNotAnEmptyLayout(): void
    {
        $workspace = $this->project([
            'src/Layout/Bare.php' => <<<'PHP'
<?php
namespace Acme\App\Layout;

use BEAR\Resource\Annotation\AbstractResourceLayout;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Bare extends AbstractResourceLayout
{
}
PHP,
            'src/Resource/Page/Item.php' => str_replace('ContentPage', 'Bare', self::PAGE),
        ]);

        $facts = $this->facts($workspace, 'page://self/item');

        self::assertNotNull($facts->layout);
        self::assertSame(
            [['reason' => 'no_own_embed', 'detail' => 'Acme\\App\\Layout\\Bare']],
            $facts->layout->problems,
        );
        self::assertSame([], $facts->layout->parts);
        self::assertNull($facts->layout->embedUnresolved);
        self::assertSame([], $facts->outgoingRelations);
    }

    public function testTwoLayoutsAreAProblemAndNeitherIsEmbeddedBecauseBearResourceRejectsTheClass(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Layout/Other.php' => str_replace('ContentPage', 'Other', self::LAYOUT),
            'src/Resource/Page/Item.php' => str_replace(
                "#[ContentPage]\n",
                "#[ContentPage]\n#[\\Acme\\App\\Layout\\Other]\n",
                self::PAGE,
            ),
        ]);

        $facts = $this->facts($workspace, 'page://self/item');

        self::assertNotNull($facts->layout);
        self::assertSame('Acme\\App\\Layout\\ContentPage', $facts->layout->class);
        self::assertSame(
            [[
                'reason' => 'multiple_layouts',
                'detail' => 'Acme\\App\\Layout\\ContentPage, Acme\\App\\Layout\\Other',
            ]],
            $facts->layout->problems,
        );
        self::assertSame([], $facts->outgoingRelations);
    }

    public function testARelBothTheLayoutAndTheInheritedOnGetEmbedIsAProblemAndBothAreKept(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Base.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

abstract class Base extends ResourceObject
{
    #[Embed(rel: 'footer', src: 'page://self/own-footer')]
    #[Embed(rel: 'other', src: 'page://self/other')]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/Page/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\ContentPage;

#[ContentPage]
class Item extends Base
{
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');

        self::assertNotNull($facts->layout);
        self::assertTrue($facts->layout->appliesToOnGet);
        self::assertSame(
            [['reason' => 'rel_in_layout_and_method', 'detail' => 'footer']],
            $facts->layout->problems,
        );
        self::assertSame(
            [['footer', null], ['footer', 'layout'], ['header', 'layout'], ['other', null]],
            $this->sorted(array_map(
                static fn (ResourceRelationFact $relation): array => [$relation->rel, $relation->origin],
                $facts->outgoingRelations,
            )),
        );
    }

    public function testALayoutOnAResourceWithoutOnGetEmbedsNothingAndIsNotAProblem(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\ContentPage;
use BEAR\Resource\ResourceObject;

#[ContentPage]
class Item extends ResourceObject
{
    public function onPost(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');

        // qr-graph lists no layout here (BEAR.Resource binds it to onGet()): said as false, with its parts as written
        self::assertNotNull($facts->layout);
        self::assertFalse($facts->layout->appliesToOnGet);
        self::assertSame([], $facts->layout->problems);
        self::assertCount(2, $facts->layout->parts);
        self::assertSame([], $facts->outgoingRelations);
        self::assertSame([], $facts->unresolvedRelations);
    }

    public function testWhenTheChainCannotBeReadAnAbsentOnGetIsUnknownNotAbsent(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\ContentPage;
use Vendor\Lib\Missing;

#[ContentPage]
class Item extends Missing
{
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');
        $described = wait((new SemanticQueryHandler($workspace->root()))->describeResource('page://self/item'))['data'];

        self::assertNotNull($facts->layout);
        self::assertNull($facts->layout->appliesToOnGet);
        self::assertSame('parent_not_read', $facts->methodsIncomplete['reason'] ?? null);
        self::assertSame([], $facts->outgoingRelations);
        self::assertSame('unknown', $described['layout']['appliesToOnGet']);
    }

    public function testARelWrittenAsAConstantCollidesWithTheLayoutsPartOfTheSameRel(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\ContentPage;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

#[ContentPage]
class Item extends ResourceObject
{
    private const REL = 'foot';

    #[Embed(rel: self::REL . 'er', src: 'page://self/header')]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');

        self::assertNotNull($facts->layout);
        self::assertSame(
            [['reason' => 'rel_in_layout_and_method', 'detail' => 'footer']],
            $facts->layout->problems,
        );
    }

    public function testAnOnGetAliasedFromATraitLeavesTheLayoutUnknownNotAbsent(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Trait/GetTrait.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait GetTrait\n{\n"
                . "    public function helper(): static\n    {\n        return \$this;\n    }\n}\n",
            'src/Resource/Page/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\ContentPage;
use Acme\App\Trait\GetTrait;
use BEAR\Resource\ResourceObject;

#[ContentPage]
class Item extends ResourceObject
{
    use GetTrait { helper as onGet; }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');

        self::assertSame('trait_adaptation', $facts->methodsIncomplete['reason'] ?? null);
        self::assertNotNull($facts->layout);
        // the aliased method may be the onGet() the layout is bound to: not "no onGet()"
        self::assertNull($facts->layout->appliesToOnGet);
        self::assertSame([], $facts->outgoingRelations);
    }

    public function testAnOnGetInheritedFromAParentIsWhatTheLayoutIsBoundTo(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Base.php' => str_replace(
                ['class Item extends ResourceObject', "#[ContentPage]\n", 'use Acme\App\Layout\ContentPage;' . "\n"],
                ['abstract class Base extends ResourceObject', '', ''],
                str_replace('namespace Acme\App\Resource\Page;', 'namespace Acme\App\Resource\Page;', self::PAGE),
            ),
            'src/Resource/Page/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\ContentPage;

#[ContentPage]
class Item extends Base
{
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');
        $parent = $this->facts($workspace, 'page://self/base');

        self::assertNotNull($facts->layout);
        self::assertTrue($facts->layout->appliesToOnGet);
        self::assertCount(2, $facts->outgoingRelations);
        // class attributes are the class's own: the parent that declares onGet() has no layout
        self::assertNull($parent->layout);
    }

    public function testALayoutWhoseClassCannotBeReadIsSaidNotTakenForNotALayout(): void
    {
        $workspace = $this->project([
            'src/Layout/Known.php' => <<<'PHP'
<?php
namespace Acme\App\Layout;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Known
{
}
PHP,
            'src/Resource/Page/Item.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\Page;

use Acme\App\Layout\Known;
use BEAR\RepositoryModule\Annotation\Cacheable;
use Elsewhere\Layout\Remote;

#[Cacheable]
#[Known]
#[Remote]
class Item extends \BEAR\Resource\ResourceObject
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'page://self/item');
        $described = wait((new SemanticQueryHandler($workspace->root()))->describeResource('page://self/item'))['data'];

        // Cacheable is read by the extension and Known is a class that does not extend the base: neither is said
        self::assertNull($facts->layout);
        self::assertSame(['Elsewhere\\Layout\\Remote'], $facts->classAttributesNotRead);
        self::assertSame(['Elsewhere\\Layout\\Remote'], $described['classAttributesNotRead']);
        self::assertArrayNotHasKey('layout', $described);
    }

    public function testAnEmbedThatCannotBeEvaluatedIsUnresolvedAndNotAnEmptyLayout(): void
    {
        $workspace = $this->project([
            'src/Layout/Dynamic.php' => <<<'PHP'
<?php
namespace Acme\App\Layout;

use BEAR\Resource\Annotation\AbstractResourceLayout;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Dynamic extends AbstractResourceLayout
{
    public const EMBED = ['header' => strtolower('PAGE://SELF/HEADER')];
}
PHP,
            'src/Layout/Varied.php' => <<<'PHP'
<?php
namespace Acme\App\Layout;

use BEAR\Resource\Annotation\AbstractResourceLayout;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Varied extends AbstractResourceLayout
{
    public const EMBED = ['ok' => 'page://self/ok', 'number' => 5, 'text' => 'not a uri'];
}
PHP,
            'src/Resource/Page/Item.php' => str_replace('ContentPage', 'Dynamic', self::PAGE),
            'src/Resource/Page/Mixed.php' => str_replace(
                ['ContentPage', 'class Item'],
                ['Varied', 'class Mixed'],
                self::PAGE,
            ),
        ]);

        $dynamic = $this->facts($workspace, 'page://self/item');

        self::assertNotNull($dynamic->layout);
        self::assertSame('unsupported_expression: function_call', $dynamic->layout->embedUnresolved);
        self::assertSame([], $dynamic->layout->parts);
        self::assertSame([], $dynamic->outgoingRelations);
        self::assertCount(1, $dynamic->unresolvedRelations);
        self::assertSame('layout', $dynamic->unresolvedRelations[0]->origin);
        self::assertSame('EMBED', $dynamic->unresolvedRelations[0]->argument);
        self::assertSame('unsupported_expression: function_call', $dynamic->unresolvedRelations[0]->detail);

        $mixed = $this->facts($workspace, 'page://self/mixed');
        self::assertNotNull($mixed->layout);
        self::assertSame(
            [
                ['ok', 'page://self/ok', null],
                ['number', null, 'not_a_string'],
                ['text', null, 'evaluated_not_a_resource_uri: not a uri'],
            ],
            array_map(
                static fn ($part): array => [$part->rel, $part->targetUri?->uri(), $part->detail],
                $mixed->layout->parts,
            ),
        );
        self::assertSame(['ok'], array_map(
            static fn (ResourceRelationFact $relation): string => $relation->rel,
            $mixed->outgoingRelations,
        ));
        self::assertSame(
            [['number', 'not_literal'], ['text', 'invalid_uri']],
            array_map(
                static fn ($unresolved): array => [$unresolved->rel, $unresolved->reason],
                $mixed->unresolvedRelations,
            ),
        );
    }

    public function testEditingTheLayoutChangesTheRelationsAndAnAppearingLayoutClassIsRead(): void
    {
        $workspace = $this->project([
            'src/Resource/Page/Item.php' => self::PAGE,
        ]);
        $query = new ResourceFactsQuery();

        $before = $this->factsWith($query, $workspace, 'page://self/item');
        self::assertNull($before->layout);
        self::assertSame(['Acme\\App\\Layout\\ContentPage'], $before->classAttributesNotRead);

        self::assertTrue(mkdir($this->root . '/src/Layout'));
        file_put_contents($this->root . '/src/Layout/ContentPage.php', self::LAYOUT);
        $after = $this->factsWith($query, $workspace, 'page://self/item');
        self::assertCount(2, $after->outgoingRelations);
        self::assertSame([], $after->classAttributesNotRead);

        file_put_contents(
            $this->root . '/src/Layout/ContentPage.php',
            str_replace('page://self/header', 'page://self/masthead', self::LAYOUT),
        );
        $edited = $this->factsWith($query, $workspace, 'page://self/item');
        self::assertSame(
            ['page://self/footer', 'page://self/masthead'],
            array_map(static fn (ResourceRelationFact $r): string => $r->targetUri->uri(), $edited->outgoingRelations),
        );
    }

    public function testTheHandlerDescribesTheLayoutAndMarksItsRelations(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Item.php' => self::PAGE,
        ]);
        $handler = new SemanticQueryHandler($workspace->root());

        $described = wait($handler->describeResource('page://self/item'))['data'];
        $attributes = wait($handler->describeResourceAttributes('page://self/item'))['data'];
        $index = wait($handler->indexResourceAttributes('page'))['data']['items'];

        $layout = $described['layout'];
        self::assertSame('ContentPage', $layout['name']);
        self::assertSame('Acme\\App\\Layout\\ContentPage', $layout['class']);
        self::assertSame('src/Layout/ContentPage.php', $layout['sourcePath']);
        self::assertTrue($layout['appliesToOnGet']);
        self::assertSame([], $layout['problems']);
        self::assertSame('src/Resource/Page/Item.php', $layout['attribute']['sourcePath']);
        self::assertSame(['header', 'footer'], array_column($layout['parts'], 'rel'));
        self::assertSame('page://self/footer', $layout['parts'][1]['targetUri']);
        self::assertSame('/footer{?id}', $layout['parts'][1]['template']);
        self::assertSame(['layout', 'layout'], array_column($described['relationsOut'], 'origin'));
        self::assertSame($layout, $attributes['layout']);
        self::assertSame('ContentPage', $index[0]['layout']['name']);
        self::assertSame(2, $index[0]['layout']['partCount']);
        self::assertArrayNotHasKey('parts', $index[0]['layout']);
    }

    public function testAnEmbedOfTheLayoutIsAnIncomingRelationOfItsTargetFromEachPageWithTheLayout(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Item.php' => self::PAGE,
            'src/Resource/Page/Other.php' => str_replace('class Item', 'class Other', self::PAGE),
            'src/Resource/Page/Header.php' => "<?php\nnamespace Acme\\App\\Resource\\Page;\n"
                . "class Header extends \\BEAR\\Resource\\ResourceObject\n{\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
        ]);

        $result = (new ResourceIncomingRelationsQuery())->findInWorkspace($workspace, 'page://self/header');

        self::assertInstanceOf(ResourceIncomingRelations::class, $result->value);
        self::assertSame(
            [['page://self/item', 'header', 'layout'], ['page://self/other', 'header', 'layout']],
            array_map(
                static fn (ResourceRelationFact $relation): array => [
                    $relation->sourceUri->uri(),
                    $relation->rel,
                    $relation->origin,
                ],
                $result->value->relations,
            ),
        );
        self::assertSame($this->root . '/src/Layout/ContentPage.php', $result->value->relations[0]->sourceFile);
    }

    public function testAMissingTargetOfALayoutPartIsReportedOnceAtTheEntryWhereItIsWritten(): void
    {
        $workspace = $this->project([
            'src/Layout/ContentPage.php' => self::LAYOUT,
            'src/Resource/Page/Item.php' => self::PAGE,
            'src/Resource/Page/Other.php' => str_replace('class Item', 'class Other', self::PAGE),
        ]);

        $result = (new ProjectDiagnosticsQuery())->diagnoseInWorkspace($workspace, limit: 100);

        self::assertInstanceOf(ProjectDiagnostics::class, $result->value);
        $items = array_values(array_filter(
            $result->value->items,
            static fn ($item): bool => $item->subject === 'page://self/header',
        ));
        // Item and Other both embed it through the layout, which writes it once
        self::assertCount(1, $items);
        self::assertSame('relation_target_not_found', $items[0]->code);
        self::assertSame('src/Layout/ContentPage.php', $items[0]->path);
        $source = (string) file_get_contents($this->root . '/src/Layout/ContentPage.php');
        self::assertSame(strpos($source, "'header' =>"), $items[0]->byteStart);
        $header = "'header' => 'page://self/header'";
        self::assertSame(strpos($source, $header) + strlen($header), $items[0]->byteEnd);
    }

    /** @param array<string,string> $files */
    private function project(array $files): WorkspaceContext
    {
        $this->root = sys_get_temp_dir() . '/bear-facts-layout-' . bin2hex(random_bytes(8));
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

    /** @return list<string> */
    private function evidence(WorkspaceContext $workspace, string $uri): array
    {
        return array_map(
            static fn ($provenance): string => (string) $provenance->path,
            (new ResourceFactsQuery())->describeInWorkspace($workspace, $uri)->provenance,
        );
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

    /**
     * @param list<object> $objects
     * @param list<string> $properties
     * @return list<array<string,mixed>>
     */
    private function rows(array $objects, array $properties): array
    {
        return array_map(static function (object $object) use ($properties): array {
            $row = [];
            foreach ($properties as $property) {
                $row[$property] = $object->{$property};
            }

            return $row;
        }, $objects);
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
