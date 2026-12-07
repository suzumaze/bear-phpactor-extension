<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource;

use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFacts;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResponseShape;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;
use Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Support\CountingParser;
use PHPUnit\Framework\TestCase;

final class ResourceFactsQueryTest extends TestCase
{
    private string $temporaryRoot;
    private string $workspace;

    protected function setUp(): void
    {
        $this->temporaryRoot = sys_get_temp_dir() . '/bear-resource-facts-' . bin2hex(random_bytes(8));
        $this->workspace = $this->temporaryRoot . '/workspace';
        self::assertTrue(mkdir($this->workspace . '/src/Resource/App', 0777, true));
        self::assertNotFalse(file_put_contents(
            $this->workspace . '/composer.json',
            '{"autoload":{"psr-4":{"Acme\\\\App\\\\":"src/"}}}',
        ));
        self::assertNotFalse(file_put_contents(
            $this->workspace . '/src/Resource/App/Dashboard.php',
            <<<'PHP'
<?php
namespace Acme\App\Resource\App;

use BEAR\RepositoryModule\Annotation\Cacheable;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\Annotation\Embed;
use BEAR\Resource\Annotation\JsonSchema;
use BEAR\Resource\Annotation\Link;

#[Cacheable(expiry: 'short', expirySecond: 30, enabled: true, dynamic: SOME_VALUE)]
final class Dashboard extends \BEAR\Resource\ResourceObject
{
    #[Embed(rel: 'user', src: 'app://self/user{?id}')]
    #[JsonSchema(schema: 'dashboard.json')]
    #[Link(rel: 'create', href: '/users', method: 'post')]
    #[Link(rel: 'dynamic', href: 'app://self/dynamic', method: SOME_METHOD)]
    #[Refresh(uri: 'app://self/dashboard')]
    public function onGet(int $id, ?string $name = null): static
    {
        $this->resource->post('app://self/audit', ['id' => $id]);
        $this->body = [
            'id' => $id,
            'name' => $name,
        ];
        $this->body['created'] = true;

        return $this;
    }

    function onPost(array $body): static
    {
        return $this;
    }

    private function onDelete(): void {}
    public function onlyHelper(): void {}
}
PHP,
        ));
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->temporaryRoot);
    }

    public function testDescribesMethodsParametersAndStaticRelations(): void
    {
        $result = (new ResourceFactsQuery())->describeInWorkspace(
            $this->workspace(),
            'app://self/dashboard',
        );

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);
        self::assertSame(['onGet', 'onPost'], array_map(
            static fn ($method): string => $method->name,
            $result->value->methods,
        ));
        self::assertSame('id', $result->value->methods[0]->parameters[0]->name);
        self::assertSame('int', $result->value->methods[0]->parameters[0]->type);
        self::assertSame('name', $result->value->methods[0]->parameters[1]->name);
        self::assertSame('?string', $result->value->methods[0]->parameters[1]->type);
        self::assertTrue($result->value->methods[0]->responseShape->complete);
        self::assertSame(['created', 'id', 'name'], $result->value->methods[0]->responseShape->names);
        self::assertNull($result->value->methods[0]->responseShape->reason);
        self::assertFalse($result->value->methods[1]->responseShape->complete);
        self::assertSame(
            'no_complete_body_assignment',
            $result->value->methods[1]->responseShape->reason,
        );

        self::assertSame(
            ['app://self/dynamic', 'app://self/user', 'app://self/users'],
            array_map(
                static fn ($relation): string => $relation->targetUri->uri(),
                $result->value->outgoingRelations,
            ),
        );
        self::assertNull($result->value->outgoingRelations[0]->targetMethod);
        self::assertSame('onGet', $result->value->outgoingRelations[1]->targetMethod);
        self::assertSame('onPost', $result->value->outgoingRelations[2]->targetMethod);
        self::assertSame('onGet', $result->value->outgoingRelations[2]->sourceMethod);
        self::assertCount(1, $result->value->outgoingReferences);
        self::assertSame('post', $result->value->outgoingReferences[0]->call);
        self::assertSame('onGet', $result->value->outgoingReferences[0]->sourceMethod);
        self::assertSame('onPost', $result->value->outgoingReferences[0]->targetMethod);
        self::assertSame('app://self/audit', $result->value->outgoingReferences[0]->targetUri->uri());
    }

    public function testLeavesConditionalAndDynamicResponseBodiesUnsupported(): void
    {
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $source = (string) file_get_contents($file);
        $source = str_replace(
            <<<'PHP'
    function onPost(array $body): static
    {
        return $this;
    }
PHP,
            <<<'PHP'
    function onPost(array $body): static
    {
        if ($body !== []) {
            $this->body = ['id' => 1];
        }

        return $this;
    }
PHP,
            $source,
        );
        self::assertNotFalse(file_put_contents($file, $source));

        $conditional = (new ResourceFactsQuery())->describeInWorkspace(
            $this->workspace(),
            'app://self/dashboard',
        );
        self::assertInstanceOf(ResourceFacts::class, $conditional->value);
        self::assertSame(
            ResourceResponseShape::REASON_COMPLEX_CONTROL_FLOW,
            $conditional->value->methods[1]->responseShape->reason,
        );

        $source = str_replace(
            <<<'PHP'
        if ($body !== []) {
            $this->body = ['id' => 1];
        }
PHP,
            '$this->body = $body;',
            $source,
        );
        self::assertNotFalse(file_put_contents($file, $source));
        $dynamic = (new ResourceFactsQuery())->describeInWorkspace(
            $this->workspace(),
            'app://self/dashboard',
        );
        self::assertInstanceOf(ResourceFacts::class, $dynamic->value);
        self::assertSame(
            ResourceResponseShape::REASON_DYNAMIC_ASSIGNMENT,
            $dynamic->value->methods[1]->responseShape->reason,
        );

        $source = str_replace(
            '$this->body = $body;',
            <<<'PHP'
        $this->body = ['id' => 1];
        $this->body[$body['key']] = 2;
PHP,
            $source,
        );
        self::assertNotFalse(file_put_contents($file, $source));
        $dynamicKey = (new ResourceFactsQuery())->describeInWorkspace(
            $this->workspace(),
            'app://self/dashboard',
        );
        self::assertInstanceOf(ResourceFacts::class, $dynamicKey->value);
        self::assertSame(
            ResourceResponseShape::REASON_DYNAMIC_KEY,
            $dynamicKey->value->methods[1]->responseShape->reason,
        );
    }

    public function testDescribesSupportedAttributesAndMarksDynamicArguments(): void
    {
        $result = (new ResourceFactsQuery())->describeInWorkspace(
            $this->workspace(),
            'app://self/dashboard',
        );

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);
        self::assertSame(
            ['Cacheable', 'Refresh', 'Embed', 'JsonSchema', 'Link', 'Link'],
            array_map(static fn ($attribute): string => $attribute->name, $result->value->attributes),
        );

        $cacheable = $result->value->attributes[0];
        self::assertSame('class', $cacheable->target);
        self::assertNull($cacheable->methodName);
        self::assertSame('BEAR\\RepositoryModule\\Annotation\\Cacheable', $cacheable->fqn);
        self::assertSame(
            [
                ['expiry', 'string', 'short'],
                ['expirySecond', 'number', '30'],
                ['enabled', 'boolean', true],
                ['dynamic', 'dynamic', null],
            ],
            array_map(
                static fn ($argument): array => [$argument->name, $argument->valueType, $argument->value],
                $cacheable->arguments,
            ),
        );
        self::assertGreaterThanOrEqual(0, $cacheable->byteStart);
        self::assertGreaterThan($cacheable->byteStart, $cacheable->byteEnd);

        $methodAttributes = array_slice($result->value->attributes, 1);
        self::assertSame(
            ['onGet'],
            array_values(array_unique(array_map(
                static fn ($attribute): ?string => $attribute->methodName,
                $methodAttributes,
            ))),
        );
        self::assertSame(
            ['method'],
            array_values(array_unique(array_map(
                static fn ($attribute): string => $attribute->target,
                $methodAttributes,
            ))),
        );
    }

    public function testEveryDeclarationSaysWhichFileAndClassItIsWrittenIn(): void
    {
        $result = (new ResourceFactsQuery())->describeInWorkspace($this->workspace(), 'app://self/dashboard');

        self::assertInstanceOf(ResourceFacts::class, $result->value);
        $source = (string) file_get_contents($this->workspace . '/src/Resource/App/Dashboard.php');
        foreach ($result->value->attributes as $attribute) {
            self::assertSame('src/Resource/App/Dashboard.php', $attribute->file);
            self::assertSame('Acme\\App\\Resource\\App\\Dashboard', $attribute->declaringClass);
            self::assertSame(substr_count($source, "\n", 0, $attribute->byteStart) + 1, $attribute->line);
            self::assertNull($attribute->origin);
        }
        foreach ($result->value->methods as $method) {
            self::assertSame('Acme\\App\\Resource\\App\\Dashboard', $method->declaringClass);
            self::assertSame('src/Resource/App/Dashboard.php', $method->file);
        }
        foreach ($result->value->outgoingRelations as $relation) {
            self::assertSame($this->workspaceRealpath() . '/src/Resource/App/Dashboard.php', $relation->sourceFile);
            self::assertSame('Acme\\App\\Resource\\App\\Dashboard', $relation->declaringClass);
        }
    }

    public function testIgnoresClassAttributesAndUnsupportedDynamicTargets(): void
    {
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $source = (string) file_get_contents($file);
        $source = str_replace(
            'final class Dashboard',
            "#[Embed(rel: 'classLevel', src: 'app://self/class-level')]\nfinal class Dashboard",
            $source,
        );
        $source = str_replace(
            "#[Embed(rel: 'user', src: 'app://self/user{?id}')]",
            "#[Embed(rel: 'user', src: SOME_URI)]",
            $source,
        );
        self::assertNotFalse(file_put_contents($file, $source));

        $result = (new ResourceFactsQuery())->describeInWorkspace($this->workspace(), 'app://self/dashboard');

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);
        self::assertSame(
            ['app://self/dynamic', 'app://self/users'],
            array_map(
                static fn ($relation): string => $relation->targetUri->uri(),
                $result->value->outgoingRelations,
            ),
        );
    }

    public function testExtractsRelationsFromValidPositionalAttributeArguments(): void
    {
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $source = (string) file_get_contents($file);
        $source = str_replace(
            "#[Refresh(uri: 'app://self/dashboard')]",
            <<<'PHP'
#[Embed([], 'positionalEmbed', 'app://self/positional-embed')]
    #[Link([], 'positionalLink', '/positional-link', 'patch')]
    #[Refresh(uri: 'app://self/dashboard')]
PHP,
            $source,
        );
        self::assertNotFalse(file_put_contents($file, $source));

        $result = (new ResourceFactsQuery())->describeInWorkspace($this->workspace(), 'app://self/dashboard');

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);
        $positional = array_values(array_filter(
            $result->value->outgoingRelations,
            static fn ($relation): bool => str_starts_with($relation->rel, 'positional'),
        ));
        self::assertSame(
            [
                ['embed', 'positionalEmbed', 'app://self/positional-embed', 'onGet'],
                ['link', 'positionalLink', 'app://self/positional-link', 'onPatch'],
            ],
            array_map(
                static fn ($relation): array => [
                    $relation->kind,
                    $relation->rel,
                    $relation->targetUri->uri(),
                    $relation->targetMethod,
                ],
                $positional,
            ),
        );
    }

    public function testExtractsRelationsFromBear136PositionalAttributeArguments(): void
    {
        $facts = $this->describeWithMethodAttributes(<<<'PHP'
#[Embed('author', 'app://self/author')]
    #[Link('next', '/next-page', 'post')]
    #[Link('self', '/same-page')]
    #[Link('mixed', href: '/mixed-page')]
    #[Link('dynamicMethod', '/dynamic-method', SOME_METHOD)]
PHP);

        self::assertSame(
            [
                ['embed', 'author', 'app://self/author', 'onGet'],
                ['link', 'dynamicMethod', 'app://self/dynamic-method', null],
                ['link', 'mixed', 'app://self/mixed-page', 'onGet'],
                ['link', 'next', 'app://self/next-page', 'onPost'],
                ['link', 'self', 'app://self/same-page', 'onGet'],
            ],
            $this->relationRows($facts, ['author', 'dynamicMethod', 'mixed', 'next', 'self']),
        );
        self::assertSame([], $facts->unresolvedRelations);
    }

    public function testExtractsRelationsFromValuesArrayLiteralAndNamedValues(): void
    {
        $facts = $this->describeWithMethodAttributes(<<<'PHP'
#[Embed(['rel' => 'arrayEmbed', 'src' => 'app://self/array-embed'])]
    #[Link(['rel' => 'arrayLink', 'href' => '/array-link', 'method' => 'put'])]
    #[Link(['method' => 'delete'], 'arrayWins', '/array-wins', 'post')]
    #[Embed(values: [], rel: 'namedValuesEmbed', src: 'app://self/named-values-embed')]
    #[Link(values: ['rel' => 'namedValuesLink'], href: '/named-values-link')]
PHP);

        self::assertSame(
            [
                ['embed', 'arrayEmbed', 'app://self/array-embed', 'onGet'],
                ['link', 'arrayLink', 'app://self/array-link', 'onPut'],
                ['link', 'arrayWins', 'app://self/array-wins', 'onDelete'],
                ['embed', 'namedValuesEmbed', 'app://self/named-values-embed', 'onGet'],
                ['link', 'namedValuesLink', 'app://self/named-values-link', 'onGet'],
            ],
            $this->relationRows(
                $facts,
                ['arrayEmbed', 'arrayLink', 'arrayWins', 'namedValuesEmbed', 'namedValuesLink'],
            ),
        );
        self::assertSame([], $facts->unresolvedRelations);
    }

    public function testReadsAConstantFirstArgumentAsTheBear136Layout(): void
    {
        $facts = $this->describeWithMethodAttributes(<<<'PHP'
#[Embed(self::REL, 'app://self/constant-embed')]
    #[Link(self::REL, '/constant-link', 'patch')]
PHP);

        // The first argument is the rel (1.36), and the class declares no REL that can be read: the attribute is an
        // unresolved rel, not a relation with an empty one, and not `src` or `href` that are missing. (A constant
        // that can be read is evaluated: see ResourceFactsConstantsTest.)
        self::assertSame([], $this->relationRows($facts, ['']));
        self::assertSame(
            [
                ['embed', '', 'rel', 'not_literal', 'self::REL'],
                ['link', '', 'rel', 'not_literal', 'self::REL'],
            ],
            array_map(
                static fn ($relation): array => [
                    $relation->kind,
                    $relation->rel,
                    $relation->argument,
                    $relation->reason,
                    $relation->expression,
                ],
                $facts->unresolvedRelations,
            ),
        );
    }

    public function testKeepsUnresolvedRelationsFromBear136PositionsAndValuesArrayEntries(): void
    {
        $facts = $this->describeWithMethodAttributes(<<<'PHP'
#[Embed('positionalConstant', self::BASE . '/widget')]
    #[Embed('positionalMissing')]
    #[Link('positionalInvalid', 'not a uri')]
    #[Embed(['src' => self::BASE . '/array-widget'], 'arrayConstant')]
    #[Link(['href' => '/array-link', 'method' => SOME_METHOD], 'arrayMethod')]
    #[Embed([...self::DEFAULTS], 'hiddenKeys', 'app://self/hidden-keys')]
PHP);

        self::assertSame(
            [
                ['embed', 'positionalConstant', 'src', 'not_literal', "self::BASE . '/widget'"],
                ['embed', 'positionalMissing', 'src', 'missing', null],
                ['link', 'positionalInvalid', 'href', 'invalid_uri', "'not a uri'"],
                ['embed', 'arrayConstant', 'src', 'not_literal', "self::BASE . '/array-widget'"],
                // a hidden key could supply the rel as well as the src; the rel, which names the relation, is reported
                ['embed', '', 'rel', 'not_literal', '[...self::DEFAULTS]'],
            ],
            array_map(
                static fn ($relation): array => [
                    $relation->kind,
                    $relation->rel,
                    $relation->argument,
                    $relation->reason,
                    $relation->expression,
                ],
                $facts->unresolvedRelations,
            ),
        );
        // A method that the array gives as a constant is present but unknown, not a default onGet.
        self::assertSame(
            [['link', 'arrayMethod', 'app://self/array-link', null]],
            $this->relationRows($facts, ['arrayMethod']),
        );
    }

    public function testDescribesDependsOnRefreshCacheAndNoHttpCacheAttributes(): void
    {
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $source = (string) file_get_contents($file);
        $source = str_replace(
            'use BEAR\RepositoryModule\Annotation\Cacheable;',
            "use BEAR\\RepositoryModule\\Annotation\\Cacheable;\n"
            . "use BEAR\\RepositoryModule\\Annotation\\DependsOn;\n"
            . "use BEAR\\RepositoryModule\\Annotation\\NoHttpCache;\n"
            . "use BEAR\\RepositoryModule\\Annotation\\PurgeAll;\n"
            . 'use BEAR\\RepositoryModule\\Annotation\\RefreshCache;',
            $source,
        );
        $source = str_replace(
            'final class Dashboard',
            "#[NoHttpCache]\nfinal class Dashboard",
            $source,
        );
        $source = str_replace(
            "#[Refresh(uri: 'app://self/dashboard')]",
            <<<'PHP'
#[DependsOn('app://self/author', 'authorKey')]
    #[DependsOn(uri: 'app://self/tag', key: null)]
    #[RefreshCache]
    #[PurgeAll]
PHP,
            $source,
        );
        self::assertNotFalse(file_put_contents($file, $source));

        $result = (new ResourceFactsQuery())->describeInWorkspace($this->workspace(), 'app://self/dashboard');

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);
        $facts = [];
        foreach ($result->value->attributes as $attribute) {
            if (in_array($attribute->name, ['DependsOn', 'NoHttpCache', 'PurgeAll', 'RefreshCache'], true)) {
                $facts[] = [
                    $attribute->name,
                    $attribute->target,
                    $attribute->methodName,
                    $attribute->fqn,
                    array_map(
                        static fn ($argument): array => [$argument->name, $argument->valueType, $argument->value],
                        $attribute->arguments,
                    ),
                ];
            }
        }
        self::assertSame(
            [
                ['NoHttpCache', 'class', null, 'BEAR\\RepositoryModule\\Annotation\\NoHttpCache', []],
                [
                    'DependsOn',
                    'method',
                    'onGet',
                    'BEAR\\RepositoryModule\\Annotation\\DependsOn',
                    [[null, 'string', 'app://self/author'], [null, 'string', 'authorKey']],
                ],
                [
                    'DependsOn',
                    'method',
                    'onGet',
                    'BEAR\\RepositoryModule\\Annotation\\DependsOn',
                    [['uri', 'string', 'app://self/tag'], ['key', 'null', null]],
                ],
                ['PurgeAll', 'method', 'onGet', 'BEAR\\RepositoryModule\\Annotation\\PurgeAll', []],
                ['RefreshCache', 'method', 'onGet', 'BEAR\\RepositoryModule\\Annotation\\RefreshCache', []],
            ],
            $facts,
        );
    }

    public function testKeepsRelationsWhoseTargetCannotBeReadAsUnresolved(): void
    {
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $source = (string) file_get_contents($file);
        $source = str_replace(
            "#[Refresh(uri: 'app://self/dashboard')]",
            <<<'PHP'
#[Embed(rel: 'constantEmbed', src: self::BASE
        . '/widget{?id}')]
    #[Embed(rel: 'missingEmbed')]
    #[Link(rel: 'badLink', href: 'not a uri')]
    #[Refresh(uri: 'app://self/dashboard')]
PHP,
            $source,
        );
        self::assertNotFalse(file_put_contents($file, $source));

        $result = (new ResourceFactsQuery())->describeInWorkspace($this->workspace(), 'app://self/dashboard');

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);
        self::assertSame(
            [
                ['embed', 'constantEmbed', 'src', 'not_literal', "self::BASE . '/widget{?id}'"],
                ['embed', 'missingEmbed', 'src', 'missing', null],
                ['link', 'badLink', 'href', 'invalid_uri', "'not a uri'"],
            ],
            array_map(
                static fn ($relation): array => [
                    $relation->kind,
                    $relation->rel,
                    $relation->argument,
                    $relation->reason,
                    $relation->expression,
                ],
                $result->value->unresolvedRelations,
            ),
        );
        $lines = array_map(static fn ($relation): int => $relation->line, $result->value->unresolvedRelations);
        self::assertSame(
            substr_count($source, "\n", 0, (int) strpos($source, "#[Embed(rel: 'constantEmbed'")) + 1,
            $lines[0],
        );
        self::assertSame([], array_filter(
            $result->value->outgoingRelations,
            static fn ($relation): bool => in_array($relation->rel, ['constantEmbed', 'missingEmbed', 'badLink'], true),
        ));
    }

    public function testReturnsStructuredFailureForMissingAndOversizedSource(): void
    {
        $query = new ResourceFactsQuery();
        self::assertSame(
            SemanticStatus::NotFound,
            $query->describeInWorkspace($this->workspace(), 'app://self/missing')->status,
        );

        self::assertNotFalse(file_put_contents(
            $this->workspace . '/src/Resource/App/Dashboard.php',
            '<?php ' . str_repeat(' ', 2097153),
        ));
        self::assertSame(
            SemanticStatus::ParseError,
            $query->describeInWorkspace($this->workspace(), 'app://self/dashboard')->status,
        );
    }

    public function testPreservesAmbiguousResourceCandidatesInDeterministicOrder(): void
    {
        $workspace = WorkspaceContext::fromRoot(self::resourceFixture());
        self::assertInstanceOf(WorkspaceContext::class, $workspace->value);

        $result = (new ResourceFactsQuery())->describeInWorkspace($workspace->value, 'page://self/x');

        self::assertSame(SemanticStatus::Ambiguous, $result->status);
        self::assertSame(
            [
                self::resourceFixture() . '/src/Resource/Page/Admin/X.php',
                self::resourceFixture() . '/src/Resource/Page/Content/X.php',
            ],
            array_map(
                static fn (ResourceFacts $facts): string => $facts->resource->file,
                $result->candidates,
            ),
        );
        self::assertSame(
            [['onGet'], ['onGet']],
            array_map(
                static fn (ResourceFacts $facts): array => array_map(
                    static fn ($method): string => $method->name,
                    $facts->methods,
                ),
                $result->candidates,
            ),
        );
    }

    public function testCachesUnchangedSourceAndInvalidatesSameSizeSameTimestampChange(): void
    {
        $parser = new CountingParser();
        $query = new ResourceFactsQuery(parser: $parser);
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $modified = filemtime($file);
        self::assertIsInt($modified);

        $first = $query->describeInWorkspace($this->workspace(), 'app://self/dashboard');
        $second = $query->describeInWorkspace($this->workspace(), 'app://self/dashboard');
        self::assertSame(SemanticStatus::Ok, $first->status);
        self::assertSame(SemanticStatus::Ok, $second->status);
        self::assertSame(1, $parser->parseCount);

        $source = (string) file_get_contents($file);
        $changed = str_replace('app://self/user{?id}', 'app://self/team{?id}', $source);
        self::assertSame(strlen($source), strlen($changed));
        self::assertNotFalse(file_put_contents($file, $changed));
        self::assertTrue(touch($file, $modified));

        $third = $query->describeInWorkspace($this->workspace(), 'app://self/dashboard');
        self::assertSame(SemanticStatus::Ok, $third->status);
        self::assertSame(2, $parser->parseCount);
        self::assertInstanceOf(ResourceFacts::class, $third->value);
        self::assertContains(
            'app://self/team',
            array_map(static fn ($relation): string => $relation->targetUri->uri(), $third->value->outgoingRelations),
        );
    }

    public function testCachesParseErrorUntilSourceChanges(): void
    {
        $parser = new CountingParser();
        $query = new ResourceFactsQuery(parser: $parser);
        self::assertNotFalse(file_put_contents(
            $this->workspace . '/src/Resource/App/Dashboard.php',
            '<?php echo "no class";',
        ));

        $first = $query->describeInWorkspace($this->workspace(), 'app://self/dashboard');
        $second = $query->describeInWorkspace($this->workspace(), 'app://self/dashboard');

        self::assertSame(SemanticStatus::ParseError, $first->status);
        self::assertSame(SemanticStatus::ParseError, $second->status);
        self::assertSame(1, $parser->parseCount);
    }

    public function testBoundsResourceFactsCacheWithLeastRecentlyUsedEviction(): void
    {
        $parser = new CountingParser();
        $query = new ResourceFactsQuery(parser: $parser, maxCacheEntries: 2);
        $workspace = $this->workspace();
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $resolution = static function (string $name) use ($file): ResourceResolution {
            $uri = ResourceUri::fromString('app://self/' . $name);
            self::assertNotNull($uri);

            return new ResourceResolution($uri, $file, 'Acme\\App\\Resource\\App\\Dashboard');
        };

        $query->describeResolutionInWorkspace($workspace, $resolution('one'));
        $query->describeResolutionInWorkspace($workspace, $resolution('two'));
        $query->describeResolutionInWorkspace($workspace, $resolution('one'));
        $query->describeResolutionInWorkspace($workspace, $resolution('three'));
        $query->describeResolutionInWorkspace($workspace, $resolution('two'));

        self::assertSame(4, $parser->parseCount);
    }

    /** Replaces the Refresh attribute of Dashboard::onGet with $attributes and describes the resource */
    private function describeWithMethodAttributes(string $attributes): ResourceFacts
    {
        $file = $this->workspace . '/src/Resource/App/Dashboard.php';
        $source = (string) file_get_contents($file);
        $source = str_replace("#[Refresh(uri: 'app://self/dashboard')]", $attributes, $source);
        self::assertNotFalse(file_put_contents($file, $source));

        $result = (new ResourceFactsQuery())->describeInWorkspace($this->workspace(), 'app://self/dashboard');

        self::assertSame(SemanticStatus::Ok, $result->status);
        self::assertInstanceOf(ResourceFacts::class, $result->value);

        return $result->value;
    }

    /**
     * @param list<string> $rels
     * @return list<array{string,string,string,?string}> kind, rel, target URI and target method, sorted by rel
     */
    private function relationRows(ResourceFacts $facts, array $rels): array
    {
        $rows = [];
        foreach ($facts->outgoingRelations as $relation) {
            if (in_array($relation->rel, $rels, true)) {
                $rows[] = [$relation->kind, $relation->rel, $relation->targetUri->uri(), $relation->targetMethod];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        return $rows;
    }

    private function workspaceRealpath(): string
    {
        return (string) realpath($this->workspace);
    }

    private function workspace(): WorkspaceContext
    {
        $result = WorkspaceContext::fromRoot($this->workspace);
        self::assertInstanceOf(WorkspaceContext::class, $result->value);

        return $result->value;
    }

    private static function resourceFixture(): string
    {
        $fixture = realpath(dirname(__DIR__, 3) . '/Fixture/Resource');
        self::assertNotFalse($fixture);

        return $fixture;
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

        $entries = scandir($path);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
