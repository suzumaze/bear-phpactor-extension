<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFacts;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;
use Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Support\CountingParser;

use function Amp\Promise\wait;

/**
 * A Resource that does not redeclare an `on*` method has its parent's: PHP calls it and reads its attributes.
 * Class attributes are not inherited (ReflectionClass::getAttributes() returns the class's own).
 */
final class ResourceFactsInheritanceTest extends TestCase
{
    private const PARENT = <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\Link;
use BEAR\Resource\ResourceObject;

#[Cacheable]
abstract class Base extends ResourceObject
{
    #[Embed(rel: 'author', src: '/authors/1')]
    #[Embed(rel: 'stock', src: 'app://self/stock{?code}')]
    #[Link(rel: 'collection', href: '/bases')]
    public function onGet(): static
    {
        $this->body = ['id' => 1];

        return $this;
    }

    #[Refresh(uri: 'app://self/stock')]
    public function onPut(): static
    {
        return $this;
    }

    protected function onProtected(): void
    {
    }

    public function helper(): void
    {
    }
}
PHP;

    private const PLAIN_CHILD = "<?php\nnamespace Acme\\App\\Resource\\App;\n\nclass Child extends Base {}\n";

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            $this->removeTree($this->root);
        }
    }

    public function testAnInheritedMethodIsListedWithItsRelationsReadFromTheParentsFile(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

class Child extends Base
{
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame(['onGet', 'onPut'], array_column($this->rows($facts->methods, ['name']), 'name'));
        foreach ($facts->methods as $method) {
            self::assertSame('Acme\\App\\Resource\\App\\Base', $method->declaringClass);
            self::assertSame('src/Resource/App/Base.php', $method->file);
        }
        self::assertNull($facts->methodsIncomplete);
        self::assertSame(
            ['app://self/authors/1', 'app://self/bases', 'app://self/stock'],
            array_map(static fn ($relation): string => $relation->targetUri->uri(), $facts->outgoingRelations),
        );
        foreach ($facts->outgoingRelations as $relation) {
            // the Resource is the source; the attribute, and the offset in it, are the parent's
            self::assertSame('app://self/child', $relation->sourceUri->uri());
            self::assertSame($this->root . '/src/Resource/App/Base.php', $relation->sourceFile);
            self::assertSame('Acme\\App\\Resource\\App\\Base', $relation->declaringClass);
            self::assertSame(
                $relation->line,
                substr_count((string) file_get_contents($relation->sourceFile), "\n", 0, $relation->byteOffset) + 1,
            );
        }
        foreach ($facts->attributes as $attribute) {
            self::assertSame('src/Resource/App/Base.php', $attribute->file);
            self::assertSame('Acme\\App\\Resource\\App\\Base', $attribute->declaringClass);
        }
    }

    public function testTheHandlerSaysWhereAnInheritedMethodAndItsAttributesAreWritten(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Vendor\Lib\Missing;

class Child extends Base
{
    use Missing;
}
PHP,
        ]);
        $handler = new SemanticQueryHandler($workspace->root());

        $attributes = wait($handler->describeResourceAttributes('app://self/child'))['data']['attributes'];
        $described = wait($handler->describeResource('app://self/child'))['data'];

        self::assertNotSame([], $attributes);
        foreach ($attributes as $attribute) {
            self::assertSame('src/Resource/App/Base.php', $attribute['file']);
            self::assertSame('Acme\\App\\Resource\\App\\Base', $attribute['declaringClass']);
            self::assertGreaterThan(0, $attribute['line']);
        }
        self::assertSame(
            ['src/Resource/App/Base.php', 'src/Resource/App/Base.php'],
            array_column($described['methods'], 'sourcePath'),
        );
        self::assertSame(
            ['Acme\\App\\Resource\\App\\Base', 'Acme\\App\\Resource\\App\\Base'],
            array_column($described['methods'], 'declaringClass'),
        );
        self::assertSame('src/Resource/App/Base.php', $described['relationsOut'][0]['sourcePath']);
        self::assertSame('Acme\\App\\Resource\\App\\Base', $described['relationsOut'][0]['declaringClass']);
        self::assertSame(
            ['reason' => 'trait_not_read', 'name' => 'Vendor\\Lib\\Missing'],
            $described['methodsIncomplete'],
        );
    }

    public function testAnOverriddenOnGetsDependsOnStillApplies(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Root.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\ResourceObject;

abstract class Root extends ResourceObject
{
    #[DependsOn(uri: 'app://self/root-dependency')]
    #[Embed(rel: 'root', src: 'app://self/root-embed')]
    public function onGet(): static
    {
        return $this;
    }

    #[DependsOn(uri: 'app://self/not-on-get')]
    public function onPost(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/App/Middle.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\RepositoryModule\Annotation\DependsOn;

abstract class Middle extends Root
{
    #[DependsOn(uri: 'app://self/middle-dependency')]
    public function onGet(): static
    {
        return $this;
    }

    public function onPost(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/App/Leaf.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\RepositoryModule\Annotation\DependsOn;

class Leaf extends Middle
{
    #[DependsOn(uri: 'app://self/leaf-dependency')]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/App/Plain.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

class Plain extends Middle
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $leaf = $this->facts($workspace, 'app://self/leaf');
        $dependsOn = array_values(array_filter($leaf->attributes, static fn ($a): bool => $a->name === 'DependsOn'));

        // the effective onGet's own, then each onGet it overrides, each with its file; onPost is not read
        self::assertSame(
            [
                ['app://self/leaf-dependency', null, 'Acme\\App\\Resource\\App\\Leaf'],
                ['app://self/middle-dependency', 'overridden', 'Acme\\App\\Resource\\App\\Middle'],
                ['app://self/root-dependency', 'overridden', 'Acme\\App\\Resource\\App\\Root'],
            ],
            $this->sorted(array_map(static fn ($a): array => [
                (string) $a->arguments[0]->value,
                $a->origin,
                $a->declaringClass,
            ], $dependsOn)),
        );
        foreach ($dependsOn as $attribute) {
            self::assertSame('onGet', $attribute->methodName);
            self::assertSame('method', $attribute->target);
            $file = $this->root . '/' . $attribute->file;
            self::assertSame(
                substr_count((string) file_get_contents($file), "\n", 0, $attribute->byteStart) + 1,
                $attribute->line,
            );
        }
        self::assertSame(
            ['src/Resource/App/Leaf.php', 'src/Resource/App/Middle.php', 'src/Resource/App/Root.php'],
            $this->sorted(array_map(static fn ($a): string => $a->file, $dependsOn)),
        );
        // the parent's #[Embed] does not apply to an onGet that is overridden
        self::assertSame([], $leaf->outgoingRelations);

        // a Resource that overrides onGet() without attributes still has its parents' #[DependsOn]
        $plain = $this->facts($workspace, 'app://self/plain');
        self::assertSame(
            ['app://self/middle-dependency', 'app://self/root-dependency'],
            $this->sorted(array_map(static fn ($a): string => (string) $a->arguments[0]->value, $plain->attributes)),
        );
        self::assertSame(
            ['overridden', 'overridden'],
            array_map(static fn ($a): ?string => $a->origin, $plain->attributes),
        );
        self::assertSame([], $plain->outgoingRelations);
    }

    public function testAnOverriddenDependsOnIsNotInventedWhenAParentCannotBeRead(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Child.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Vendor\Lib\Base;

class Child extends Base
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame([], $facts->attributes);
        self::assertSame('parent_not_read', $facts->methodsIncomplete['reason'] ?? null);
    }

    public function testTheHandlerSaysWhichDependsOnIsOverridden(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\RepositoryModule\Annotation\DependsOn;

abstract class Base extends \BEAR\Resource\ResourceObject
{
    #[DependsOn(uri: 'app://self/dependency')]
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "class Child extends Base\n{\n    public function onGet(): static\n    {\n"
                . "        return \$this;\n    }\n}\n",
        ]);

        $handler = new SemanticQueryHandler($workspace->root());
        $attributes = wait($handler->describeResourceAttributes('app://self/child'))['data']['attributes'];

        self::assertCount(1, $attributes);
        self::assertSame('DependsOn', $attributes[0]['name']);
        self::assertSame('onGet', $attributes[0]['method']);
        self::assertSame('overridden', $attributes[0]['origin']);
        self::assertSame('src/Resource/App/Base.php', $attributes[0]['file']);
    }

    public function testClassAttributesAreTheResourcesOwnAndNotTheParents(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame([], array_filter(
            $facts->attributes,
            static fn ($attribute): bool => $attribute->target === 'class',
        ));
        // the parent itself keeps its own
        $parent = $this->facts($workspace, 'app://self/base');
        self::assertSame(['Cacheable'], array_map(
            static fn ($attribute): string => $attribute->name,
            array_values(array_filter($parent->attributes, static fn ($a): bool => $a->target === 'class')),
        ));
    }

    public function testAnOverridingMethodHidesTheParentsAttributes(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

class Child extends Base
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        // onGet is the child's, with none of the parent's #[Embed] or #[Link]; onPut is still the parent's
        self::assertSame(['onGet', 'onPut'], array_column($this->rows($facts->methods, ['name']), 'name'));
        self::assertSame(
            ['Acme\\App\\Resource\\App\\Child', 'Acme\\App\\Resource\\App\\Base'],
            array_map(static fn ($method): string => $method->declaringClass, $facts->methods),
        );
        self::assertSame([], $facts->outgoingRelations);
        self::assertSame(['Refresh'], array_map(static fn ($a): string => $a->name, $facts->attributes));
        self::assertSame('onPut', $facts->attributes[0]->methodName);
    }

    public function testAMethodNameThatDiffersOnlyInCaseIsAnOverride(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

class Child extends Base
{
    public function onGET(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame(['onGET', 'onPut'], array_column($this->rows($facts->methods, ['name']), 'name'));
        self::assertSame([], $facts->outgoingRelations);
    }

    public function testAPathOnlyTargetOfAnInheritedMethodTakesTheResourcesScheme(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/Page/Home.php' => "<?php\nnamespace Acme\\App\\Resource\\Page;\n\n"
                . "class Home extends \\Acme\\App\\Resource\\App\\Base {}\n",
        ]);

        $facts = $this->facts($workspace, 'page://self/home');

        self::assertSame(
            ['app://self/stock', 'page://self/authors/1', 'page://self/bases'],
            array_map(static fn ($relation): string => $relation->targetUri->uri(), $facts->outgoingRelations),
        );
    }

    public function testAProtectedMethodAndAHelperAreNotResourceMethods(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');
        $names = array_map(static fn ($method): string => $method->name, $facts->methods);

        self::assertNotContains('onProtected', $names);
        self::assertNotContains('helper', $names);
    }

    public function testEditingAParentRefreshesTheCachedChild(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);
        $parser = new CountingParser();
        $query = new ResourceFactsQuery(parser: $parser);

        $first = $query->describeInWorkspace($workspace, 'app://self/child');
        self::assertInstanceOf(ResourceFacts::class, $first->value);
        $parses = $parser->parseCount;
        $query->describeInWorkspace($workspace, 'app://self/child');
        self::assertSame($parses, $parser->parseCount, 'an unchanged parent is served from the cache');

        $file = $this->root . '/src/Resource/App/Base.php';
        $modified = filemtime($file);
        self::assertIsInt($modified);
        $source = (string) file_get_contents($file);
        // same size, same timestamp: only the content differs
        $changed = str_replace('/authors/1', '/authors/2', $source);
        self::assertSame(strlen($source), strlen($changed));
        file_put_contents($file, $changed);
        touch($file, $modified);

        $third = $query->describeInWorkspace($workspace, 'app://self/child');

        self::assertInstanceOf(ResourceFacts::class, $third->value);
        self::assertContains(
            'app://self/authors/2',
            array_map(static fn ($relation): string => $relation->targetUri->uri(), $third->value->outgoingRelations),
        );
        self::assertGreaterThan($parses, $parser->parseCount);
    }

    public function testAParentThatAppearsLaterIsPickedUp(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);
        $query = new ResourceFactsQuery();

        $first = $query->describeInWorkspace($workspace, 'app://self/child');
        self::assertInstanceOf(ResourceFacts::class, $first->value);
        self::assertSame([], $first->value->methods);
        self::assertSame(
            ['reason' => 'parent_not_read', 'name' => 'Acme\\App\\Resource\\App\\Base'],
            $first->value->methodsIncomplete,
        );

        file_put_contents($this->root . '/src/Resource/App/Base.php', self::PARENT);

        $second = $query->describeInWorkspace($workspace, 'app://self/child');
        self::assertInstanceOf(ResourceFacts::class, $second->value);
        self::assertSame(['onGet', 'onPut'], array_column($this->rows($second->value->methods, ['name']), 'name'));
        self::assertNull($second->value->methodsIncomplete);
    }

    public function testAFileUnderALongerPrefixThatNowShadowsAParentRefreshesTheCachedChild(): void
    {
        // Composer tries the longest prefix first, so a file that appears under autoload-dev's
        // `Acme\App\Resource\App\ => tests/Fake` is now the parent, while the one that was read is untouched
        $workspace = $this->project([
            'composer.json' => '{"autoload":{"psr-4":{"Acme\\\\App\\\\":"src/"}},'
                . '"autoload-dev":{"psr-4":{"Acme\\\\App\\\\Resource\\\\App\\\\":"tests/Fake"}}}',
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);
        $query = new ResourceFactsQuery();

        $first = $query->describeInWorkspace($workspace, 'app://self/child');
        self::assertInstanceOf(ResourceFacts::class, $first->value);
        self::assertSame(['onGet', 'onPut'], array_column($this->rows($first->value->methods, ['name']), 'name'));

        self::assertTrue(mkdir($this->root . '/tests/Fake', 0777, true));
        file_put_contents(
            $this->root . '/tests/Fake/Base.php',
            "<?php\nnamespace Acme\\App\\Resource\\App;\n\nuse BEAR\\Resource\\ResourceObject;\n\n"
            . "abstract class Base extends ResourceObject\n{\n}\n",
        );

        $second = $query->describeInWorkspace($workspace, 'app://self/child');

        self::assertInstanceOf(ResourceFacts::class, $second->value);
        self::assertSame([], $second->value->methods, 'the parent is now the one under the longer prefix');
        self::assertNull($second->value->methodsIncomplete);
        self::assertSame(
            ['src/Resource/App/Child.php', 'tests/Fake/Base.php'],
            array_values(array_unique(array_map(static fn ($p): string => (string) $p->path, $second->provenance))),
        );
        // and a fresh query agrees with the refreshed one
        self::assertSame(
            [],
            (new ResourceFactsQuery())->describeInWorkspace($workspace, 'app://self/child')->value?->methods,
        );
    }

    public function testAParentThatStillResolvesToTheSameFileIsServedFromTheCache(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);
        $parser = new CountingParser();
        $query = new ResourceFactsQuery(parser: $parser);

        $first = $query->describeInWorkspace($workspace, 'app://self/child');
        $parses = $parser->parseCount;
        $second = $query->describeInWorkspace($workspace, 'app://self/child');

        self::assertSame($first, $second);
        self::assertSame($parses, $parser->parseCount);
    }

    public function testAParentAndATraitTwoResourcesShareAreParsedOnce(): void
    {
        $workspace = $this->sharedParentProject();
        $parser = new CountingParser();
        $query = new ResourceFactsQuery(parser: $parser);

        $first = $query->describeInWorkspace($workspace, 'app://self/one');
        $afterFirst = $parser->parseCount;
        $second = $query->describeInWorkspace($workspace, 'app://self/two');

        // each Resource's own file, the parent and the trait once; the second Resource reads the parent and the
        // trait from what the first one left
        self::assertSame(3, $afterFirst);
        self::assertSame(4, $parser->parseCount);
        self::assertInstanceOf(ResourceFacts::class, $second->value);
        self::assertSame(['onGet', 'onPut'], array_column($this->rows($second->value->methods, ['name']), 'name'));
        // what was read is still the evidence of the one that did not parse it
        foreach ([$first, $second] as $result) {
            self::assertSame(
                ['src/Inject/LoggerInject.php', 'src/Resource/App/Base.php'],
                array_values(array_filter(
                    array_unique(array_map(static fn ($p): string => (string) $p->path, $result->provenance)),
                    static fn (string $path): bool => !str_contains($path, 'One') && !str_contains($path, 'Two'),
                )),
            );
        }
    }

    public function testAParentThatTwoResourcesShareIsReadAgainWhenItChangesWithTheSameSizeAndTime(): void
    {
        $workspace = $this->sharedParentProject();
        // no result is reused, so what is served from a cache is the parse of the parent
        $query = new ResourceFactsQuery(maxCacheEntries: 0);
        $targets = static fn (ResourceFacts $facts): array => array_map(
            static fn ($relation): string => $relation->targetUri->uri(),
            $facts->outgoingRelations,
        );

        self::assertContains(
            'app://self/authors/1',
            $targets($this->factsOf($query, $workspace, 'app://self/one')),
        );

        $file = $this->root . '/src/Resource/App/Base.php';
        $modified = filemtime($file);
        self::assertIsInt($modified);
        $source = (string) file_get_contents($file);
        $changed = str_replace('/authors/1', '/authors/2', $source);
        self::assertSame(strlen($source), strlen($changed));
        file_put_contents($file, $changed);
        touch($file, $modified);

        foreach (['app://self/one', 'app://self/two'] as $uri) {
            $after = $targets($this->factsOf($query, $workspace, $uri));
            self::assertContains('app://self/authors/2', $after);
            self::assertNotContains('app://self/authors/1', $after);
        }
    }

    public function testEditingAParentRefreshesEveryCachedResourceThatReadItFromTheSharedParse(): void
    {
        $workspace = $this->sharedParentProject();
        $query = new ResourceFactsQuery();
        $this->factsOf($query, $workspace, 'app://self/one');
        $this->factsOf($query, $workspace, 'app://self/two');

        $file = $this->root . '/src/Resource/App/Base.php';
        file_put_contents($file, str_replace('/authors/1', '/authors/22', (string) file_get_contents($file)));

        foreach (['app://self/one', 'app://self/two'] as $uri) {
            self::assertContains(
                'app://self/authors/22',
                array_map(
                    static fn ($relation): string => $relation->targetUri->uri(),
                    $this->factsOf($query, $workspace, $uri)->outgoingRelations,
                ),
            );
        }
    }

    public function testTheParentsFileIsAmongTheEvidence(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Base.php' => self::PARENT,
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);

        $result = (new ResourceFactsQuery())->describeInWorkspace($workspace, 'app://self/child');

        self::assertSame(
            ['src/Resource/App/Base.php', 'src/Resource/App/Child.php'],
            array_values(array_unique(array_map(static fn ($p): string => (string) $p->path, $result->provenance))),
        );
    }

    public function testAParentThatCannotBeReadSaysSo(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Child.php' => <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use Vendor\Lib\Base;

class Child extends Base
{
    public function onGet(): static
    {
        return $this;
    }
}
PHP,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        // what the Resource declares is still listed; the flag says that more may be inherited
        self::assertSame(['onGet'], array_column($this->rows($facts->methods, ['name']), 'name'));
        self::assertSame(['reason' => 'parent_not_read', 'name' => 'Vendor\\Lib\\Base'], $facts->methodsIncomplete);
    }

    public function testAnInjectionTraitDoesNotMakeTheMethodListIncomplete(): void
    {
        $workspace = $this->project([
            'src/Inject/LoggerInject.php' => "<?php\nnamespace Acme\\App\\Inject;\n\ntrait LoggerInject\n{\n"
                . "    public function setLogger(object \$logger): void\n    {\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Inject\\LoggerInject;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "class Child extends ResourceObject\n{\n    use LoggerInject;\n\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame(['onGet'], array_column($this->rows($facts->methods, ['name']), 'name'));
        self::assertNull($facts->methodsIncomplete);
    }

    public function testATraitThatDeclaresAResourceMethodIsReportedAsIncomplete(): void
    {
        $workspace = $this->project([
            'src/Trait/Readable.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait Readable\n{\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\Readable;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "class Child extends ResourceObject\n{\n    use Readable;\n}\n",
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame([], $facts->methods);
        self::assertSame(
            ['reason' => 'trait_declares_resource_method', 'name' => 'Acme\\App\\Trait\\Readable'],
            $facts->methodsIncomplete,
        );
    }

    public function testATraitMethodAliasedToAResourceMethodIsReportedAsIncomplete(): void
    {
        // `helper` is no `on*` method, so the trait itself is harmless; the alias makes it Child's onGet()
        $workspace = $this->project([
            'src/Trait/GetTrait.php' => "<?php\nnamespace Acme\\App\\Trait;\n\n"
                . "use BEAR\\Resource\\Annotation\\Embed;\n\ntrait GetTrait\n{\n"
                . "    #[Embed(rel: 'x', src: 'app://self/header')]\n"
                . "    public function helper(): static\n    {\n        return \$this;\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\GetTrait;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "class Child extends ResourceObject\n{\n    use GetTrait { helper as onGet; }\n}\n",
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame([], $facts->methods);
        self::assertSame(
            ['reason' => 'trait_adaptation', 'name' => 'Acme\\App\\Trait\\GetTrait'],
            $facts->methodsIncomplete,
        );
    }

    public function testAnInsteadofOfTwoTraitsIsReportedAsIncompleteToo(): void
    {
        $workspace = $this->project([
            'src/Trait/A.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait A\n{\n"
                . "    public function run(): void\n    {\n    }\n}\n",
            'src/Trait/B.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait B\n{\n"
                . "    public function run(): void\n    {\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\A;\nuse Acme\\App\\Trait\\B;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "class Child extends ResourceObject\n{\n    use A, B { A::run insteadof B; B::run as onPost; }\n}\n",
        ]);

        self::assertSame(
            ['reason' => 'trait_adaptation', 'name' => 'Acme\\App\\Trait\\A'],
            $this->facts($workspace, 'app://self/child')->methodsIncomplete,
        );
    }

    public function testAnAdaptationInATraitOfATraitIsReportedToo(): void
    {
        $workspace = $this->project([
            'src/Trait/Inner.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait Inner\n{\n"
                . "    public function helper(): void\n    {\n    }\n}\n",
            'src/Trait/Outer.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait Outer\n{\n"
                . "    use Inner { helper as onGet; }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\Outer;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "class Child extends ResourceObject\n{\n    use Outer;\n}\n",
        ]);

        self::assertSame(
            ['reason' => 'trait_adaptation', 'name' => 'Acme\\App\\Trait\\Inner'],
            $this->facts($workspace, 'app://self/child')->methodsIncomplete,
        );
    }

    public function testAnAdaptationInAParentIsReportedToo(): void
    {
        $workspace = $this->project([
            'src/Trait/GetTrait.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait GetTrait\n{\n"
                . "    public function helper(): void\n    {\n    }\n}\n",
            'src/Resource/App/Base.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\GetTrait;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "abstract class Base extends ResourceObject\n{\n    use GetTrait { helper as onGet; }\n}\n",
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);

        self::assertSame(
            'trait_adaptation',
            $this->facts($workspace, 'app://self/child')->methodsIncomplete['reason'] ?? null,
        );
    }

    public function testATraitUsedWithoutAnAdaptationBlockStaysCompleteWhenItDeclaresNoResourceMethod(): void
    {
        $workspace = $this->project([
            'src/Trait/GetTrait.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait GetTrait\n{\n"
                . "    public function helper(): void\n    {\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\GetTrait;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "class Child extends ResourceObject\n{\n    use GetTrait;\n\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
        ]);

        self::assertNull($this->facts($workspace, 'app://self/child')->methodsIncomplete);
    }

    public function testATraitNamedInAnotherCaseThanItsImportIsTheImportedTrait(): void
    {
        // PHP compares the alias of a `use` without regard to case: `use readable;` is Acme\App\Trait\Readable
        $workspace = $this->project([
            'src/Trait/Readable.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait Readable\n{\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\Readable;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "class Child extends ResourceObject\n{\n    use readable;\n}\n",
        ]);

        self::assertSame(
            ['reason' => 'trait_declares_resource_method', 'name' => 'Acme\\App\\Trait\\Readable'],
            $this->facts($workspace, 'app://self/child')->methodsIncomplete,
        );
    }

    public function testATraitThatCannotBeReadIsReportedAsIncomplete(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use BEAR\\Resource\\ResourceObject;\nuse Vendor\\Lib\\SomeTrait;\n\n"
                . "class Child extends ResourceObject\n{\n    use SomeTrait;\n}\n",
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame(
            ['reason' => 'trait_not_read', 'name' => 'Vendor\\Lib\\SomeTrait'],
            $facts->methodsIncomplete,
        );
    }

    public function testAnInjectionTraitOfAnInstalledPackageIsReadThroughComposersMaps(): void
    {
        // one trait is listed in the classmap, the other lives in the second directory of a vendor PSR-4 prefix
        $workspace = $this->project([
            'vendor/composer/autoload_classmap.php' => "<?php\nreturn array(\n"
                . "    'Vendor\\\\Lib\\\\ClassmapInject' => \$vendorDir . '/vendor-lib/ClassmapInject.php',\n);\n",
            'vendor/composer/autoload_psr4.php' => "<?php\nreturn array(\n    'Vendor\\\\Lib\\\\' => array("
                . "\$vendorDir . '/vendor-lib/src', \$vendorDir . '/vendor-lib/src-deprecated'),\n);\n",
            'vendor/vendor-lib/ClassmapInject.php' => "<?php\nnamespace Vendor\\Lib;\n\ntrait ClassmapInject\n{\n"
                . "    public function setA(object \$a): void\n    {\n    }\n}\n",
            'vendor/vendor-lib/src-deprecated/PsrInject.php' => "<?php\nnamespace Vendor\\Lib;\n\ntrait PsrInject\n{\n"
                . "    public function setB(object \$b): void\n    {\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use BEAR\\Resource\\ResourceObject;\nuse Vendor\\Lib\\ClassmapInject;\n"
                . "use Vendor\\Lib\\PsrInject;\n\n"
                . "class Child extends ResourceObject\n{\n    use ClassmapInject;\n    use PsrInject;\n\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
        ]);

        $result = (new ResourceFactsQuery())->describeInWorkspace($workspace, 'app://self/child');
        $facts = $result->value;

        self::assertInstanceOf(ResourceFacts::class, $facts);
        self::assertNull($facts->methodsIncomplete);
        self::assertSame(['onGet'], array_column($this->rows($facts->methods, ['name']), 'name'));
        $files = array_column(array_map(static fn ($entry): array => (array) $entry, $result->provenance), 'path');
        self::assertContains('vendor/vendor-lib/ClassmapInject.php', $files);
        self::assertContains('vendor/vendor-lib/src-deprecated/PsrInject.php', $files);
    }

    public function testAnInstalledTraitThatDeclaresAResourceMethodIsStillReported(): void
    {
        $workspace = $this->project([
            'vendor/composer/autoload_classmap.php' => "<?php\nreturn array(\n"
                . "    'Vendor\\\\Lib\\\\Readable' => \$vendorDir . '/vendor-lib/Readable.php',\n);\n",
            'vendor/vendor-lib/Readable.php' => "<?php\nnamespace Vendor\\Lib;\n\ntrait Readable\n{\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use BEAR\\Resource\\ResourceObject;\nuse Vendor\\Lib\\Readable;\n\n"
                . "class Child extends ResourceObject\n{\n    use Readable;\n}\n",
        ]);

        self::assertSame(
            ['reason' => 'trait_declares_resource_method', 'name' => 'Vendor\\Lib\\Readable'],
            $this->facts($workspace, 'app://self/child')->methodsIncomplete,
        );
    }

    public function testATraitTheMapsDoNotListIsStillNotRead(): void
    {
        $workspace = $this->project([
            'vendor/composer/autoload_classmap.php' => "<?php\nreturn array(\n"
                . "    'Vendor\\\\Lib\\\\Other' => \$vendorDir . '/vendor-lib/Other.php',\n);\n",
            'vendor/vendor-lib/Other.php' => "<?php\nnamespace Vendor\\Lib;\n\ntrait Other {}\n",
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use BEAR\\Resource\\ResourceObject;\nuse Vendor\\Lib\\Missing;\n\n"
                . "class Child extends ResourceObject\n{\n    use Missing;\n}\n",
        ]);

        self::assertSame(
            ['reason' => 'trait_not_read', 'name' => 'Vendor\\Lib\\Missing'],
            $this->facts($workspace, 'app://self/child')->methodsIncomplete,
        );
    }

    public function testATraitOfAParentIsReadToo(): void
    {
        $workspace = $this->project([
            'src/Trait/Readable.php' => "<?php\nnamespace Acme\\App\\Trait;\n\ntrait Readable\n{\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
            'src/Resource/App/Base.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use Acme\\App\\Trait\\Readable;\nuse BEAR\\Resource\\ResourceObject;\n\n"
                . "abstract class Base extends ResourceObject\n{\n    use Readable;\n}\n",
            'src/Resource/App/Child.php' => self::PLAIN_CHILD,
        ]);

        $facts = $this->facts($workspace, 'app://self/child');

        self::assertSame('trait_declares_resource_method', $facts->methodsIncomplete['reason'] ?? null);
    }

    public function testAClassThatExtendsResourceObjectDirectlyIsComplete(): void
    {
        $workspace = $this->project([
            'src/Resource/App/Child.php' => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
                . "use BEAR\\Resource\\ResourceObject;\n\nclass Child extends ResourceObject\n{\n"
                . "    public function onGet(): static\n    {\n        return \$this;\n    }\n}\n",
        ]);

        self::assertNull($this->facts($workspace, 'app://self/child')->methodsIncomplete);
    }

    /** Two Resources that extend one parent, which uses one injection trait */
    private function sharedParentProject(): WorkspaceContext
    {
        $resource = static fn (string $name): string => "<?php\nnamespace Acme\\App\\Resource\\App;\n\n"
            . "class {$name} extends Base {}\n";

        return $this->project([
            'src/Inject/LoggerInject.php' => "<?php\nnamespace Acme\\App\\Inject;\n\ntrait LoggerInject\n{\n"
                . "    public function setLogger(object \$logger): void\n    {\n    }\n}\n",
            'src/Resource/App/Base.php' => str_replace(
                ["use BEAR\\Resource\\ResourceObject;\n", "abstract class Base extends ResourceObject\n{\n"],
                [
                    "use Acme\\App\\Inject\\LoggerInject;\nuse BEAR\\Resource\\ResourceObject;\n",
                    "abstract class Base extends ResourceObject\n{\n    use LoggerInject;\n\n",
                ],
                self::PARENT,
            ),
            'src/Resource/App/One.php' => $resource('One'),
            'src/Resource/App/Two.php' => $resource('Two'),
        ]);
    }

    private function factsOf(ResourceFactsQuery $query, WorkspaceContext $workspace, string $uri): ResourceFacts
    {
        $result = $query->describeInWorkspace($workspace, $uri);

        self::assertInstanceOf(ResourceFacts::class, $result->value);

        return $result->value;
    }

    /**
     * @param array<string,string> $files path relative to the project => PHP source
     */
    private function project(array $files): WorkspaceContext
    {
        $this->root = sys_get_temp_dir() . '/bear-facts-inherit-' . bin2hex(random_bytes(8));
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
        $result = (new ResourceFactsQuery())->describeInWorkspace($workspace, $uri);

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);

        return $result->value;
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
