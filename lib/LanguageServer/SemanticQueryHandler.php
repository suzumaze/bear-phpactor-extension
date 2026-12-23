<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\LanguageServer;

use Amp\Promise;
use Amp\Success;
use Suzumaze\BearPhpactor\Semantic\Aop\AopApplicationsQuery;
use Suzumaze\BearPhpactor\Semantic\Attribute\AttributeCatalogQuery;
use Suzumaze\BearPhpactor\Semantic\Aop\AopPointcutFact;
use Suzumaze\BearPhpactor\Semantic\Aop\AopPointcutInventory;
use Suzumaze\BearPhpactor\Semantic\Aop\AopPointcutQuery;
use Suzumaze\BearPhpactor\Semantic\Alps\AlpsDescriptorFacts;
use Suzumaze\BearPhpactor\Semantic\Alps\AlpsDescriptorRelationFact;
use Suzumaze\BearPhpactor\Semantic\Alps\AlpsDescriptorResolution;
use Suzumaze\BearPhpactor\Semantic\Alps\AlpsFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Alps\AlpsQuery;
use Suzumaze\BearPhpactor\Semantic\Contract\ContractComparison;
use Suzumaze\BearPhpactor\Semantic\Contract\ContractComparisonQuery;
use Suzumaze\BearPhpactor\Semantic\Di\DiBindingFact;
use Suzumaze\BearPhpactor\Semantic\Di\DiBindingInventory;
use Suzumaze\BearPhpactor\Semantic\Di\DiBindingQuery;
use Suzumaze\BearPhpactor\Semantic\Di\Composition\BearPackageComposition;
use Suzumaze\BearPhpactor\Semantic\Di\ContextModuleGraph;
use Suzumaze\BearPhpactor\Semantic\Di\ContextModuleGraphQuery;
use Suzumaze\BearPhpactor\Semantic\Di\DiContainerComposition;
use Suzumaze\BearPhpactor\Semantic\Di\DiContainerQuery;
use Suzumaze\BearPhpactor\Semantic\Di\DiBindingLookupQuery;
use Suzumaze\BearPhpactor\Semantic\Di\DiModuleDeclarationsQuery;
use Suzumaze\BearPhpactor\Semantic\App\AppContextListQuery;
use Suzumaze\BearPhpactor\Semantic\Project\ContractCoverage;
use Suzumaze\BearPhpactor\Semantic\Project\ContractCoverageItem;
use Suzumaze\BearPhpactor\Semantic\Project\ContractCoverageQuery;
use Suzumaze\BearPhpactor\Semantic\Project\ContractCoverageSurface;
use Suzumaze\BearPhpactor\Semantic\Project\ProjectInfo;
use Suzumaze\BearPhpactor\Semantic\Project\ProjectInfoQuery;
use Suzumaze\BearPhpactor\Semantic\Project\ProjectDiagnostic;
use Suzumaze\BearPhpactor\Semantic\Project\ProjectDiagnostics;
use Suzumaze\BearPhpactor\Semantic\Project\ProjectDiagnosticsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceBodyTypeResolver;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceDescription;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceDescriptionQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceAttributeArgumentFact;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceAttributeFact;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceAttributeIndex;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceAttributeIndexQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFacts;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceIncomingRelations;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceIncomingRelationsQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceLinkChain;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceLinkChainQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceInventory;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceMethodFact;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceInventoryQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceLayoutFact;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceLayoutPartFact;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceReference;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceReferences;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceReferencesQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceRelationFact;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceUnresolvedRelationFact;
use Suzumaze\BearPhpactor\Semantic\Result\Provenance;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticResult;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Route\RouteQuery;
use Suzumaze\BearPhpactor\Semantic\Route\RouteResolution;
use Suzumaze\BearPhpactor\Semantic\Schema\SchemaDirectoryQuery;
use Suzumaze\BearPhpactor\Semantic\Schema\SchemaFacts;
use Suzumaze\BearPhpactor\Semantic\Schema\SchemaFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Schema\SchemaQuery;
use Suzumaze\BearPhpactor\Semantic\Schema\ResourceSchemaQuery;
use Suzumaze\BearPhpactor\Semantic\Schema\SchemaSelectionTable;
use Suzumaze\BearPhpactor\Semantic\Schema\SchemaResolution;
use Suzumaze\BearPhpactor\Semantic\Sql\SqlQuery;
use Suzumaze\BearPhpactor\Semantic\Sql\SqlResolution;
use Suzumaze\BearPhpactor\Semantic\Template\ResourceTemplateQuery;
use Suzumaze\BearPhpactor\Semantic\Template\ResourceTemplateResolution;
use Suzumaze\BearPhpactor\Semantic\Template\TemplateQuery;
use Suzumaze\BearPhpactor\Semantic\Template\TemplateDependenciesQuery;
use Suzumaze\BearPhpactor\Semantic\Template\TemplateResolution;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;
use Phpactor\LanguageServer\Core\Handler\Handler;

/**
 * Thin read-only LSP adapter for semantic queries that have no positional
 * standard-LSP equivalent. Standard position-based methods remain primary.
 */
final class SemanticQueryHandler implements Handler
{
    /**
     * @deprecated Retained for compatibility with released clients. Discover
     *             individual requests and capabilities through project info.
     */
    public const SEMANTIC_API_VERSION = 1;
    public const SEMANTIC_PROTOCOL = 'bear-semantic';

    /** @var SemanticResult<WorkspaceContext|null> */
    private SemanticResult $workspace;
    private ResourceDescriptionQuery $resourceDescriptionQuery;
    private ResourceFactsQuery $resourceFactsQuery;

    public function __construct(
        string $workspaceRoot,
        private ResourceQuery $resourceQuery = new ResourceQuery(),
        private RouteQuery $routeQuery = new RouteQuery(),
        private SqlQuery $sqlQuery = new SqlQuery(),
        private TemplateQuery $templateQuery = new TemplateQuery(),
        private ResourceTemplateQuery $resourceTemplateQuery = new ResourceTemplateQuery(),
        private AlpsQuery $alpsQuery = new AlpsQuery(),
        private SchemaQuery $schemaQuery = new SchemaQuery(),
        private ResourceInventoryQuery $resourceInventoryQuery = new ResourceInventoryQuery(),
        ResourceFactsQuery $resourceFactsQuery = new ResourceFactsQuery(),
        private ResourceIncomingRelationsQuery $resourceIncomingRelationsQuery = new ResourceIncomingRelationsQuery(),
        ?ResourceDescriptionQuery $resourceDescriptionQuery = null,
        private ProjectInfoQuery $projectInfoQuery = new ProjectInfoQuery(),
        private SchemaFactsQuery $schemaFactsQuery = new SchemaFactsQuery(),
        private AlpsFactsQuery $alpsFactsQuery = new AlpsFactsQuery(),
        private ResourceReferencesQuery $resourceReferencesQuery = new ResourceReferencesQuery(),
        private ResourceAttributeIndexQuery $resourceAttributeIndexQuery = new ResourceAttributeIndexQuery(),
        private ContractComparisonQuery $contractComparisonQuery = new ContractComparisonQuery(),
        private ProjectDiagnosticsQuery $projectDiagnosticsQuery = new ProjectDiagnosticsQuery(),
        private ContractCoverageQuery $contractCoverageQuery = new ContractCoverageQuery(),
        private DiBindingQuery $diBindingQuery = new DiBindingQuery(),
        private AopPointcutQuery $aopPointcutQuery = new AopPointcutQuery(),
        private ContextModuleGraphQuery $contextModuleGraphQuery = new ContextModuleGraphQuery(),
        private DiModuleDeclarationsQuery $diModuleDeclarationsQuery = new DiModuleDeclarationsQuery(),
        private DiContainerQuery $diContainerQuery = new DiContainerQuery(),
        private DiBindingLookupQuery $diBindingLookupQuery = new DiBindingLookupQuery(),
        private AppContextListQuery $appContextListQuery = new AppContextListQuery(),
        /** inferred body value types in `bear/resource/describe`; left out when null */
        private ?ResourceBodyTypeResolver $bodyTypeResolver = null,
        private ResourceLinkChainQuery $resourceLinkChainQuery = new ResourceLinkChainQuery(),
    ) {
        $this->workspace = WorkspaceContext::fromRoot($workspaceRoot);
        $this->resourceFactsQuery = $resourceFactsQuery;
        $this->resourceDescriptionQuery = $resourceDescriptionQuery ?? new ResourceDescriptionQuery(
            $resourceFactsQuery,
            $this->resourceIncomingRelationsQuery,
        );
    }

    /** @return array<string,string> */
    public function methods(): array
    {
        return [
            'bear/project/info' => 'describeProject',
            'bear/project/diagnostics' => 'diagnoseProject',
            'bear/project/contractCoverage' => 'inspectContractCoverage',
            'bear/resource/resolve' => 'resolveResource',
            'bear/resource/list' => 'listResources',
            'bear/resource/describe' => 'describeResource',
            'bear/resource/attributes' => 'describeResourceAttributes',
            'bear/resource/attributeIndex' => 'indexResourceAttributes',
            'bear/resource/incomingRelations' => 'findIncomingResourceRelations',
            'bear/resource/references' => 'findResourceReferences',
            'bear/resource/followLinks' => 'followResourceLinks',
            'bear/contract/compare' => 'compareContract',
            'bear/route/resolve' => 'resolveRoute',
            'bear/sql/resolve' => 'resolveSql',
            'bear/template/resolve' => 'resolveTemplate',
            'bear/template/forResource' => 'resolveResourceTemplate',
            'bear/alps/resolveDescriptor' => 'resolveAlpsDescriptor',
            'bear/alps/describeDescriptor' => 'describeAlpsDescriptor',
            'bear/schema/resolveNamed' => 'resolveNamedSchema',
            'bear/schema/forResource' => 'resolveResourceSchema',
            'bear/schema/describeNamed' => 'describeNamedSchema',
            'bear/schema/describeForResource' => 'describeResourceSchema',
            'bear/di/bindings' => 'inspectDiBindings',
            'bear/di/moduleGraph' => 'inspectDiModuleGraph',
            'bear/di/moduleDeclarations' => 'inspectDiModuleDeclarations',
            'bear/di/container' => 'inspectDiContainer',
            'bear/app/contexts' => 'listAppContexts',
            'bear/di/bindingLookup' => 'lookupDiBinding',
            'bear/aop/pointcuts' => 'inspectAopPointcuts',
            'bear/aop/applications' => 'listAopApplications',
            'bear/attribute/catalog' => 'listAttributeCatalog',
        ];
    }

    /** @return Promise<array<string,mixed>> */
    public function describeProject(?string $contextPath = null): Promise
    {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->projectInfoQuery->describeInWorkspace($workspace, $contextPath),
            fn (ProjectInfo $info): array => [
                'semanticApiVersion' => self::SEMANTIC_API_VERSION,
                'semanticProtocol' => self::SEMANTIC_PROTOCOL,
                'requests' => array_keys($this->methods()),
                'workspaceName' => $info->workspaceName,
                'projectPath' => $info->projectPath,
                'composerPath' => $info->composerPath,
                'psr4Roots' => array_map(
                    static fn ($root): array => [
                        'namespace' => $root->namespace,
                        'path' => $root->path,
                    ],
                    $info->psr4Roots,
                ),
                'excludedPsr4Roots' => $info->excludedPsr4Roots,
                'resourceCount' => $info->resourceCount,
                'capabilities' => $info->capabilities,
                'versions' => $info->versions,
                'compatibilityIssues' => array_map(
                    static fn ($issue): array => [
                        'code' => $issue->code,
                        'packages' => $issue->packages,
                    ],
                    $info->compatibilityIssues,
                ),
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function diagnoseProject(
        ?string $contextPath = null,
        int $limit = ProjectDiagnosticsQuery::DEFAULT_LIMIT,
        int $offset = 0,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->projectDiagnosticsQuery->diagnoseInWorkspace(
                    $workspace,
                    $contextPath,
                    $limit,
                    $offset,
                    $applicationContext,
                ),
            fn (ProjectDiagnostics $diagnostics): array => [
                'items' => array_map($this->projectDiagnosticData(...), $diagnostics->items),
                'total' => $diagnostics->total,
                'offset' => $diagnostics->offset,
                'truncated' => $diagnostics->truncated,
                'scannedFiles' => $diagnostics->scannedFiles,
                'scannedResources' => $diagnostics->scannedResources,
                'resourceScanTruncated' => $diagnostics->resourceScanTruncated,
                'skippedChecks' => $diagnostics->skippedChecks,
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function inspectContractCoverage(
        ?string $contextPath = null,
        int $limit = ContractCoverageQuery::DEFAULT_LIMIT,
        int $offset = 0,
        bool $gapsOnly = false,
        ?string $scheme = null,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->contractCoverageQuery->inspectInWorkspace(
                    $workspace,
                    $contextPath,
                    $limit,
                    $offset,
                    $gapsOnly,
                    $scheme,
                    $applicationContext,
                ),
            fn (ContractCoverage $coverage): array => [
                'items' => array_map($this->contractCoverageItemData(...), $coverage->items),
                'total' => $coverage->total,
                'matchingTotal' => $coverage->matchingTotal,
                'offset' => $coverage->offset,
                'truncated' => $coverage->truncated,
                'gapsOnly' => $coverage->gapsOnly,
                'scheme' => $coverage->scheme,
                'scannedResources' => $coverage->scannedResources,
                'analyzedResources' => $coverage->analyzedResources,
                'resourceScanTruncated' => $coverage->resourceScanTruncated,
                'summary' => $coverage->summary,
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveResource(
        string $uri,
        ?string $contextPath = null,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceQuery->resolveInWorkspace($workspace, $uri, $contextPath),
            fn (ResourceResolution $resolution): array => $this->resourceData($resolution),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function listResources(
        ?string $scheme = null,
        string $prefix = '',
        int $limit = ResourceInventoryQuery::DEFAULT_LIMIT,
        int $offset = 0,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceInventoryQuery->listInWorkspace(
                    $workspace,
                    $scheme,
                    $prefix,
                    $limit,
                    offset: $offset,
                ),
            fn (ResourceInventory $inventory): array => [
                'resources' => array_map($this->resourceData(...), $inventory->resources),
                'total' => $inventory->total,
                'offset' => $inventory->offset,
                'truncated' => $inventory->truncated,
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function describeResource(
        string $uri,
        ?string $contextPath = null,
        int $incomingLimit = ResourceIncomingRelationsQuery::DEFAULT_LIMIT,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceDescriptionQuery->describeInWorkspace(
                    $workspace,
                    $uri,
                    $contextPath,
                    $incomingLimit,
                    $applicationContext,
                ),
            fn (ResourceDescription $description): array => $this->resourceDescriptionData($description),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function describeResourceAttributes(
        string $uri,
        ?string $contextPath = null,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceFactsQuery->describeInWorkspace($workspace, $uri, $contextPath),
            fn (ResourceFacts $facts): array => [
                'resource' => $this->resourceData($facts->resource),
                'attributes' => array_map($this->resourceAttributeData(...), $facts->attributes),
                ...$this->layoutMembers($facts->layout, $facts->classAttributesNotRead),
                'argumentPolicy' => $this->attributeArgumentPolicy(),
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function indexResourceAttributes(
        ?string $scheme = null,
        string $prefix = '',
        int $limit = ResourceInventoryQuery::DEFAULT_LIMIT,
        int $offset = 0,
        string $provenanceDetail = 'full',
    ): Promise {
        if (!in_array($provenanceDetail, ['full', 'summary'], true)) {
            return new Success($this->query(
                static fn (): SemanticResult => SemanticResult::invalidInput(),
                static fn (): array => [],
            ));
        }
        $result = $this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceAttributeIndexQuery->listInWorkspace(
                    $workspace,
                    $scheme,
                    $prefix,
                    $limit,
                    $offset,
                ),
            fn (ResourceAttributeIndex $index): array => [
                'items' => array_map(
                    fn ($item): array => [
                        'resource' => $this->resourceData($item->resource),
                        'status' => $item->status->value,
                        'attributes' => array_map($this->resourceAttributeData(...), $item->attributes),
                        // the layout without its parts: describeResourceAttributes has them
                        ...$this->layoutMembers($item->layout, $item->classAttributesNotRead, false),
                    ],
                    $index->items,
                ),
                'total' => $index->total,
                'offset' => $index->offset,
                'truncated' => $index->truncated,
                'argumentPolicy' => $this->attributeArgumentPolicy(),
            ],
        );
        if ($provenanceDetail === 'summary') {
            $evidence = $result['provenance'];
            $result['coverage']['provenance'] = [
                'detail' => 'summary',
                'scope' => 'response_evidence',
                'entryCount' => count($evidence),
                'fileCount' => count(array_unique(array_column($evidence, 'path'))),
                'freshness' => array_values(array_unique(array_column($evidence, 'freshness'))),
                'omittedEntries' => count($evidence),
            ];
            $result['provenance'] = [];
        }

        return new Success($result);
    }

    /** @return Promise<array<string,mixed>> */
    public function findIncomingResourceRelations(
        string $uri,
        ?string $contextPath = null,
        int $limit = ResourceIncomingRelationsQuery::DEFAULT_LIMIT,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceIncomingRelationsQuery->findInWorkspace($workspace, $uri, $contextPath, $limit),
            fn (ResourceIncomingRelations $relations): array => [
                'resource' => $this->resourceData($relations->resource),
                ...$this->incomingRelationsData($relations),
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function findResourceReferences(
        string $uri,
        ?string $contextPath = null,
        int $limit = ResourceReferencesQuery::DEFAULT_LIMIT,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceReferencesQuery->findInWorkspace($workspace, $uri, $contextPath, $limit),
            fn (ResourceReferences $references): array => [
                'resource' => $this->resourceData($references->resource),
                'references' => array_map(
                    $this->resourceReferenceData(...),
                    $references->references,
                ),
                'total' => $references->total,
                'truncated' => $references->truncated,
            ],
        ));
    }

    /**
     * Follows a `#link=` URI chain statically: which #[Link] each hop uses, where it lands and where it breaks.
     *
     * @param string $method HTTP method of the root request
     * @param string|null $linker `default`, `declared`, or null for both walks
     * @return Promise<array<string,mixed>>
     */
    public function followResourceLinks(
        string $uri,
        ?string $contextPath = null,
        string $method = 'get',
        ?string $linker = null,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceLinkChainQuery->followInWorkspace($workspace, $uri, $contextPath, $method, $linker),
            static fn (ResourceLinkChain $chain): array => [
                'uri' => $chain->uri,
                'status' => $chain->status,
                ...($chain->message === null ? [] : ['message' => $chain->message, 'segment' => $chain->segment]),
                'root' => $chain->root,
                'links' => $chain->links,
                'walks' => $chain->walks,
                'divergesAt' => $chain->divergesAt,
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function compareContract(
        string $uri,
        string $method = 'onGet',
        string $schemaKind = SchemaQuery::KIND_RESPONSE,
        ?string $descriptorId = null,
        ?string $contextPath = null,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->contractComparisonQuery->compareInWorkspace(
                    $workspace,
                    $uri,
                    $method,
                    $schemaKind,
                    $descriptorId,
                    $contextPath,
                    $applicationContext,
                ),
            fn (ContractComparison $comparison): array => $this->contractComparisonData($comparison),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveRoute(
        string $route,
        ?string $contextPath = null,
        string $input = 'name',
        ?string $httpMethod = null,
    ): Promise {
        if ($input === 'path') {
            return new Success($this->query(
                static fn (WorkspaceContext $workspace): SemanticResult =>
                    (new \Suzumaze\BearPhpactor\Semantic\Route\RoutePathQuery())->resolve(
                        $workspace,
                        $route,
                        $contextPath,
                        $httpMethod,
                    ),
                static fn (array $data): array => $data,
            ));
        }
        if ($input !== 'name' || $httpMethod !== null) {
            return new Success($this->query(
                static fn (): SemanticResult => SemanticResult::invalidInput(),
                static fn (): array => [],
            ));
        }
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->routeQuery->resolveInWorkspace($workspace, $route, $contextPath),
            fn (RouteResolution $resolution): array => [
                'route' => $resolution->routeName,
                'routeUri' => $resolution->resource->uri->uri(),
                'canonicalUri' => $resolution->resource->canonicalUri(),
                'resource' => $this->resourceData($resolution->resource),
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveSql(string $queryId, ?string $contextPath = null): Promise
    {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->sqlQuery->resolveInWorkspace($workspace, $queryId, $contextPath),
            fn (SqlResolution $resolution): array => [
                'queryId' => $resolution->queryId,
                'path' => $this->relativePath($resolution->file),
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveTemplate(
        string $engine,
        string $name,
        ?string $contextPath = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->templateQuery->resolveInWorkspace($workspace, $engine, $name, $contextPath),
            fn (TemplateResolution $resolution): array => [
                'engine' => $resolution->engine,
                'name' => $resolution->name,
                'path' => $this->relativePath($resolution->file),
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveResourceTemplate(
        string $uri,
        string $engine,
        ?string $contextPath = null,
        bool $includeDependencies = false,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->resourceTemplateQuery->resolveInWorkspace(
                    $workspace,
                    $uri,
                    $engine,
                    $contextPath,
                    $applicationContext,
                ),
            fn (ResourceTemplateResolution $resolution): array => [
                ...(!$includeDependencies || $this->workspace->value === null ? [] : [
                    'dependencies' => (new TemplateDependenciesQuery())->inspect(
                        $this->workspace->value,
                        $resolution,
                    ),
                ]),
                'resource' => $this->resourceData($resolution->resource),
                'engine' => $resolution->engine,
                'path' => $resolution->templateFile === null
                    ? null
                    : $this->relativePath($resolution->templateFile),
                'searched' => array_values(array_filter(array_map(
                    $this->relativeCandidatePath(...),
                    $resolution->searchedFiles,
                ), static fn (?string $path): bool => $path !== null)),
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveAlpsDescriptor(string $descriptorId, ?string $contextPath = null): Promise
    {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->alpsQuery->resolveInWorkspace($workspace, $descriptorId, $contextPath),
            fn (AlpsDescriptorResolution $resolution): array => [
                'descriptorId' => $resolution->descriptorId,
                'profilePath' => $this->relativePath($resolution->profileFile),
                'byteOffset' => $resolution->offset,
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function describeAlpsDescriptor(string $descriptorId, ?string $contextPath = null): Promise
    {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->alpsFactsQuery->describeInWorkspace($workspace, $descriptorId, $contextPath),
            fn (AlpsDescriptorFacts $facts): array => $this->alpsDescriptorFactsData($facts),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveNamedSchema(
        string $fileName,
        string $kind,
        ?string $contextPath = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->schemaQuery->resolveNamedInWorkspace($workspace, $fileName, $kind, $contextPath),
            fn (SchemaResolution $resolution): array => $this->schemaData($resolution),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function resolveResourceSchema(
        string $uri,
        string $kind = SchemaQuery::KIND_RESPONSE,
        ?string $contextPath = null,
        ?string $method = null,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                (new ResourceSchemaQuery())->resolveInWorkspace(
                    $workspace,
                    $uri,
                    $kind,
                    $contextPath,
                    $method,
                    $applicationContext,
                ),
            fn (SchemaResolution $resolution): array => $this->schemaData($resolution),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function describeNamedSchema(
        string $fileName,
        string $kind,
        ?string $contextPath = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->schemaFactsQuery->describeNamedInWorkspace($workspace, $fileName, $kind, $contextPath),
            fn (SchemaFacts $facts): array => $this->schemaFactsData($facts),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function describeResourceSchema(
        string $uri,
        string $kind = SchemaQuery::KIND_RESPONSE,
        ?string $contextPath = null,
        ?string $method = null,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->uriQuery(
            $contextPath,
            $applicationContext,
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->schemaFactsQuery->describeForResourceInWorkspace(
                    $workspace,
                    $uri,
                    $kind,
                    $contextPath,
                    $method,
                    $applicationContext,
                ),
            fn (SchemaFacts $facts): array => $this->schemaFactsData($facts),
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function inspectDiBindings(
        ?string $type = null,
        ?string $contextPath = null,
        int $limit = DiBindingQuery::DEFAULT_LIMIT,
        int $offset = 0,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->diBindingQuery->listInWorkspace(
                    $workspace,
                    $type,
                    $contextPath,
                    $limit,
                    $offset,
                    $applicationContext,
                ),
            fn (DiBindingInventory $inventory): array => [
                'items' => array_map($this->diBindingData(...), $inventory->items),
                'total' => $inventory->total,
                'offset' => $inventory->offset,
                'truncated' => $inventory->truncated,
                'scannedModules' => $inventory->scannedModules,
                'unresolved' => $inventory->unresolved,
                'type' => $inventory->type,
                'applicationContext' => $applicationContext,
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function inspectDiModuleGraph(
        ?string $applicationContext = null,
        ?string $contextPath = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->contextModuleGraphQuery->describeInWorkspace(
                    $workspace,
                    $applicationContext,
                    $contextPath,
                ),
            fn (ContextModuleGraph $graph): array => [
                ...($graph->workspaceSourceMap ? ['view' => 'workspace_source_map'] : []),
                'applicationContext' => $graph->applicationContext,
                'segments' => array_map(static fn ($root): array => [
                    'segment' => $root->segment,
                    'priority' => $root->priority,
                    'candidates' => $root->candidates,
                    'selected' => $root->selected,
                    'state' => $root->state,
                ], $graph->segments),
                'modules' => array_map(static function ($module) use ($graph): array {
                    $data = [
                        'module' => $module->module,
                        'parent' => $module->parent,
                        'path' => $module->path,
                    ];
                    if ($graph->workspaceSourceMap) {
                        $data = [
                            ...$data,
                            ...($graph->moduleMetadata[$module->module] ?? []),
                            'declarationsRequest' => 'bear/di/moduleDeclarations',
                        ];
                    }

                    return $data;
                }, $graph->modules),
                'edges' => array_map(static fn ($edge): array => [
                    'source' => $edge->source,
                    'target' => $edge->target,
                    'kind' => $edge->kind,
                    'state' => $edge->state,
                    'reason' => $edge->reason,
                    'path' => $edge->path,
                    'byteRange' => [
                        'start' => $edge->byteStart,
                        'end' => $edge->byteEnd,
                    ],
                ], $graph->edges),
                'truncated' => $graph->truncated,
                'coverage' => [
                    ...($graph->workspaceSourceMap ? [
                        'mode' => 'bounded_workspace_source_map',
                        'totalModules' => $graph->totalModules,
                        'totalEdges' => $graph->totalEdges,
                        'moduleLimit' => 300,
                        'edgeLimit' => 1200,
                    ] : []),
                    'source' => 'saved_workspace_source',
                    'vendorModulesExpanded' => false,
                    'dynamicEdgesExpanded' => false,
                    'controlFlowEvaluated' => false,
                    'precedenceResolved' => false,
                    'runtimeContainerConstructed' => false,
                ],
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function inspectDiModuleDeclarations(
        string $module,
        ?string $applicationContext = null,
        ?string $contextPath = null,
        int $limit = DiModuleDeclarationsQuery::DEFAULT_LIMIT,
        int $offset = 0,
        ?int $bindingsOffset = null,
        ?int $pointcutsOffset = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->diModuleDeclarationsQuery->listInWorkspace(
                    $workspace,
                    $module,
                    $applicationContext,
                    $contextPath,
                    $limit,
                    $offset,
                    $bindingsOffset,
                    $pointcutsOffset,
                ),
            static fn (array $data): array => $data,
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function listAppContexts(?string $contextPath = null, int $limit = 50, int $offset = 0): Promise
    {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->appContextListQuery->listInWorkspace($workspace, $contextPath, $limit, $offset),
            static fn (array $data): array => $data,
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function lookupDiBinding(
        string $applicationContext,
        ?string $type = null,
        ?string $name = null,
        ?string $contextPath = null,
        int $limit = 50,
        int $offset = 0,
        bool $overridesOnly = false,
        bool $resourcesOnly = false,
        ?array $environment = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult => $this->diBindingLookupQuery->lookupInWorkspace(
                $workspace,
                $applicationContext,
                $type,
                $name,
                $contextPath,
                $limit,
                $offset,
                $overridesOnly,
                $resourcesOnly,
                $environment,
            ),
            static fn (array $data): array => $data,
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function listAopApplications(
        string $applicationContext,
        ?string $uri = null,
        ?string $interceptor = null,
        ?string $attribute = null,
        ?string $method = null,
        ?string $contextPath = null,
        int $limit = 50,
        int $offset = 0,
        string $detail = 'compact',
        bool $includeUnknowns = false,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult => (new AopApplicationsQuery())->listInWorkspace(
                $workspace,
                $applicationContext,
                $uri,
                $interceptor,
                $attribute,
                $method,
                $contextPath,
                $limit,
                $offset,
                $detail,
                $includeUnknowns,
            ),
            static fn (array $data): array => $data,
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function listAttributeCatalog(
        ?string $applicationContext = null,
        ?string $attribute = null,
        ?string $contextPath = null,
        int $limit = 50,
        int $offset = 0,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult => (new AttributeCatalogQuery())->listInWorkspace(
                $workspace,
                $applicationContext,
                $attribute,
                $contextPath,
                $limit,
                $offset,
            ),
            static fn (array $data): array => $data,
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function inspectDiContainer(
        string $applicationContext,
        ?string $contextPath = null,
        int $limit = DiContainerQuery::DEFAULT_LIMIT,
        int $offset = 0,
        ?array $environment = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->diContainerQuery->composeInWorkspace(
                    $workspace,
                    $applicationContext,
                    $contextPath,
                    $limit,
                    $offset,
                    $environment,
                ),
            fn (DiContainerComposition $composition): array => [
                'applicationContext' => $composition->applicationContext,
                'appName' => $composition->appName,
                'items' => $composition->items,
                'total' => $composition->total,
                'offset' => $composition->offset,
                'truncated' => $composition->truncated,
                'events' => $composition->events,
                'modules' => $composition->modules,
                'unknowns' => $composition->unknowns,
                'coverage' => [
                    'source' => 'saved_workspace_and_vendor_source',
                    'vendorModulesExpanded' => true,
                    'compositionRecipe' => BearPackageComposition::RECIPE_STEPS,
                    'runtimeValuesEvaluated' => false,
                    'environmentProfile' => $environment !== null,
                    'aopWeavingResolved' => false,
                    'runtimeContainerConstructed' => false,
                ],
            ],
        ));
    }

    /** @return Promise<array<string,mixed>> */
    public function inspectAopPointcuts(
        ?string $interceptor = null,
        ?string $contextPath = null,
        int $limit = AopPointcutQuery::DEFAULT_LIMIT,
        int $offset = 0,
        ?string $applicationContext = null,
    ): Promise {
        return new Success($this->query(
            fn (WorkspaceContext $workspace): SemanticResult =>
                $this->aopPointcutQuery->listInWorkspace(
                    $workspace,
                    $interceptor,
                    $contextPath,
                    $limit,
                    $offset,
                    $applicationContext,
                ),
            fn (AopPointcutInventory $inventory): array => [
                'items' => array_map($this->aopPointcutData(...), $inventory->items),
                'total' => $inventory->total,
                'offset' => $inventory->offset,
                'truncated' => $inventory->truncated,
                'scannedModules' => $inventory->scannedModules,
                'unresolved' => $inventory->unresolved,
                'interceptor' => $inventory->interceptor,
                'applicationContext' => $applicationContext,
            ],
        ));
    }

    /**
     * @template TValue
     * @param callable(WorkspaceContext): SemanticResult<TValue|null> $query
     * @param callable(TValue): array<string,mixed> $normalize
     * @return array<string,mixed>
     */
    private function query(callable $query, callable $normalize): array
    {
        if ($this->workspace->value === null) {
            return $this->envelope(SemanticResult::failure($this->workspace->status), $normalize);
        }

        return $this->envelope($query($this->workspace->value), $normalize);
    }

    /**
     * A query that starts from a Resource URI. With a context, `coverage.uriResolution` says whether that context
     * finds Resources by the convention the answer used; the Resource found stays the same, also when not found.
     *
     * @template TValue
     * @param callable(WorkspaceContext): SemanticResult<TValue|null> $query
     * @param callable(TValue): array<string,mixed> $normalize
     * @return array<string,mixed>
     */
    private function uriQuery(
        ?string $contextPath,
        ?string $applicationContext,
        callable $query,
        callable $normalize,
    ): array {
        $envelope = $this->query($query, $normalize);
        if ($applicationContext !== null && $this->workspace->value !== null) {
            $envelope['coverage']['uriResolution'] = (new SchemaDirectoryQuery())->uriResolution(
                $this->workspace->value,
                $contextPath,
                $applicationContext,
            );
        }

        return $envelope;
    }

    /**
     * @template TValue
     * @param SemanticResult<TValue|null> $result
     * @param callable(TValue): array<string,mixed> $normalize
     * @return array<string,mixed>
     */
    private function envelope(SemanticResult $result, callable $normalize): array
    {
        $data = null;
        if ($result->value !== null) {
            $data = $normalize($result->value);
        }

        $envelope = [
            'status' => $result->status->value,
            'data' => $data,
            'candidates' => array_map($normalize, $result->candidates),
            'provenance' => array_map($this->provenanceData(...), $result->provenance),
        ];
        if ($result->coverage !== []) {
            $envelope['coverage'] = $result->coverage;
        }
        if ($result->partial !== null) {
            $envelope['partial'] = $normalize($result->partial);
        }
        if ($result->error !== null) {
            $envelope['error'] = [
                'code' => $result->error->code,
                'message' => $result->error->message,
            ];
        }

        return $envelope;
    }

    /** @return array<string,mixed> */
    private function provenanceData(Provenance $provenance): array
    {
        $data = ['source' => $provenance->source];
        if ($provenance->path !== null) {
            $data['path'] = $provenance->path;
        }
        $data['freshness'] = $provenance->freshness->value;
        if ($provenance->byteStart !== null && $provenance->byteEnd !== null) {
            $data['byteRange'] = [
                'start' => $provenance->byteStart,
                'end' => $provenance->byteEnd,
            ];
        }

        return $data;
    }

    /** @return array<string,mixed> */
    private function projectDiagnosticData(ProjectDiagnostic $diagnostic): array
    {
        $data = [
            'code' => $diagnostic->code,
            'status' => $diagnostic->status->value,
            'subject' => $diagnostic->subject,
            'path' => $diagnostic->path,
        ];
        if ($diagnostic->byteStart !== null && $diagnostic->byteEnd !== null) {
            $data['byteRange'] = [
                'start' => $diagnostic->byteStart,
                'end' => $diagnostic->byteEnd,
            ];
        }
        $data['details'] = $diagnostic->details;

        return $data;
    }

    /** @return array<string,mixed> */
    private function diBindingData(DiBindingFact $binding): array
    {
        return [
            'state' => $binding->state,
            'module' => $binding->module,
            'sourceType' => $binding->sourceType,
            'targetType' => $binding->targetType,
            'kind' => $binding->kind,
            'qualifier' => $binding->qualifier,
            'scope' => $binding->scope,
            'valueType' => $binding->valueType,
            'reason' => $binding->reason,
            'path' => $binding->path,
            'byteRange' => [
                'start' => $binding->byteStart,
                'end' => $binding->byteEnd,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function aopPointcutData(AopPointcutFact $pointcut): array
    {
        return [
            'state' => $pointcut->state,
            'module' => $pointcut->module,
            'classMatcher' => $pointcut->classMatcher,
            'methodMatcher' => $pointcut->methodMatcher,
            'interceptors' => $pointcut->interceptors,
            'priority' => $pointcut->priority,
            'reasons' => $pointcut->reasons,
            'path' => $pointcut->path,
            'byteRange' => [
                'start' => $pointcut->byteStart,
                'end' => $pointcut->byteEnd,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function contractCoverageItemData(ContractCoverageItem $item): array
    {
        return [
            'uri' => $item->uri,
            'method' => $item->method,
            'path' => $item->path,
            'covered' => $item->covered(),
            'gaps' => $item->gaps,
            'surfaces' => [
                'requestSchema' => $this->contractCoverageSurfaceData($item->requestSchema),
                'responseSchema' => $this->contractCoverageSurfaceData($item->responseSchema),
                'alps' => $this->contractCoverageSurfaceData($item->alps),
            ],
        ];
    }

    /** @return array{state:string,status:string,subject:?string} */
    private function contractCoverageSurfaceData(ContractCoverageSurface $surface): array
    {
        return [
            ...($surface->directorySelection === [] ? [] : ['directorySelection' => $surface->directorySelection]),
            'state' => $surface->state,
            'status' => $surface->status->value,
            'subject' => $surface->subject,
        ];
    }

    /** @return array<string, mixed> */
    private function resourceData(ResourceResolution $resolution): array
    {
        return [
            'uri' => $resolution->uri->uri(),
            'canonicalUri' => $resolution->canonicalUri(),
            'resolvedVia' => $resolution->resolvedVia,
            'fqn' => $resolution->fqn,
            'path' => $this->relativePath($resolution->file),
        ];
    }

    /** @return array<string,mixed> */
    private function resourceFactsData(ResourceFacts $facts): array
    {
        $declared = $facts->declaredBody?->hasKeyedVariant() === true ? $facts->declaredBody : null;

        return [
            'resource' => $this->resourceData($facts->resource),
            'methods' => array_map(
                fn ($method): array => [
                    'name' => $method->name,
                    // The method is written in this file and class; for an inherited method that is the parent's,
                    // and the byte ranges and lines of its responseBody are in it.
                    'sourcePath' => $method->file === ''
                        ? $this->relativePath($facts->resource->file)
                        : $method->file,
                    'declaringClass' => $method->declaringClass === ''
                        ? $facts->resource->fqn
                        : $method->declaringClass,
                    'parameters' => array_map(
                        static fn ($parameter): array => [
                            'name' => $parameter->name,
                            'type' => $parameter->type,
                        ],
                        $method->parameters,
                    ),
                    'responseBody' => [
                        'status' => $method->responseShape->complete ? 'ok' : 'unsupported',
                        'names' => $method->responseShape->names,
                        'reason' => $method->responseShape->reason,
                        // `none` rather than null: the LSP transport drops null members, and "no variant fits"
                        // must stay apart from "not compared".
                        ...($declared === null || !$method->responseShape->complete ? [] : [
                            'declaredVariant' => $declared->matchingVariant($method->responseShape->names) ?? 'none',
                        ]),
                        ...($method->responseShape->earlyExits === [] ? [] : ['earlyExits' => array_map(
                            static fn (array $exit): array => $declared === null || $exit['names'] === null
                                ? $exit
                                : [...$exit, 'declaredVariant' => $declared->matchingVariant($exit['names']) ?? 'none'],
                            $method->responseShape->earlyExits,
                        )]),
                        ...($method->embedReplacements === []
                            ? [] : ['embedReplacements' => $method->embedReplacements]),
                        // Computed on every describe: the types depend on files other than the Resource.
                        ...($this->bodyTypeResolver === null || $method->responseShape->valueRanges === []
                            ? [] : ['inferredTypes' => [
                                'source' => 'phpactor',
                                'items' => $this->bodyTypeResolver->resolve(
                                    $this->methodFile($facts, $method),
                                    $method->responseShape->valueRanges,
                                ),
                            ]]),
                    ],
                ],
                $facts->methods,
            ),
            ...($facts->methodsIncomplete === null ? [] : ['methodsIncomplete' => $facts->methodsIncomplete]),
            ...$this->layoutMembers($facts->layout, $facts->classAttributesNotRead),
            ...($facts->declaredBody === null ? [] : ['declaredBody' => [
                'source' => 'docblock',
                'tag' => $facts->declaredBody->tag,
                'line' => $facts->declaredBody->line,
                'status' => $facts->declaredBody->readable ? 'ok' : 'unsupported',
                'reason' => $facts->declaredBody->reason,
                'variants' => $facts->declaredBody->variants,
                'typesResolved' => false,
            ]]),
            'relationsOut' => array_map(
                $this->relationData(...),
                $facts->outgoingRelations,
            ),
            'relationsOutCoverage' => [
                'source' => 'link_embed_attributes',
                'includesStaticResourceCalls' => false,
                // Link/Embed attributes left out of relationsOut because their target cannot be read as a URI.
                'unresolvedTotal' => count($facts->unresolvedRelations),
                'unresolved' => array_map($this->unresolvedRelationData(...), $facts->unresolvedRelations),
            ],
            'referencesOut' => array_map(
                fn ($reference): array => [
                    'kind' => 'resource_call',
                    'call' => $reference->call,
                    'sourceMethod' => $reference->sourceMethod,
                    'targetUri' => $reference->targetUri->uri(),
                    'targetMethod' => $reference->targetMethod,
                    'sourcePath' => $this->relativePath($reference->sourceFile),
                    'byteRange' => [
                        'start' => $reference->contentStart,
                        'end' => $reference->contentEnd,
                    ],
                    'line' => $reference->line,
                    'confidence' => 'high',
                ],
                $facts->outgoingReferences,
            ),
            'referencesOutCoverage' => [
                'source' => 'direct_resource_calls',
                'receiverForms' => ['$resource', '$this->resource'],
                'staticUrisOnly' => true,
                'includesDynamicUris' => false,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function resourceDescriptionData(ResourceDescription $description): array
    {
        $named = array_filter($description->schemaCoverage, static fn ($item): bool =>
            $item['selection'] === 'attribute');

        $table = new SchemaSelectionTable();
        $schemas = array_map(function (SchemaResolution $schema) use ($table): array {
            $data = $this->schemaData($schema);
            if (isset($data['directorySelection'])) {
                $data['directorySelection'] = $table->reference($data['directorySelection']);
            }

            return $data;
        }, $description->schemas);
        $coverage = array_map(static function (array $item) use ($table): array {
            if (is_array($item['directorySelection'] ?? null)) {
                $item['directorySelection'] = $table->reference($item['directorySelection']);
            }
            foreach ($item['candidates'] ?? [] as $index => $candidate) {
                $item['candidates'][$index]['directorySelection'] = $table->reference($candidate['directorySelection']);
            }

            return $item;
        }, $description->schemaCoverage);

        return [
            ...$this->resourceFactsData($description->facts),
            'relationsIn' => $this->incomingRelationsData($description->incomingRelations),
            'templates' => array_map(
                fn (ResourceTemplateResolution $template): array => [
                    'engine' => $template->engine,
                    'path' => $template->templateFile === null
                        ? null
                        : $this->relativePath($template->templateFile),
                ],
                $description->templates,
            ),
            ...($description->unresolvedTemplateEngines === []
                ? []
                : ['templatesUnresolved' => $description->unresolvedTemplateEngines]),
            'schemas' => $schemas,
            'schemasCoverage' => [
                'kinds' => ['request', 'response'],
                'methods' => 'declared_public_on_methods',
                'sources' => ['attribute', 'bc_fallback', 'convention_only'],
                'runtimeObserved' => false,
                'configuredDirectoriesResolved' => $named !== [] && array_filter($named, static fn ($item): bool =>
                    ($item['directorySelection']['status'] ?? null) !== 'configured') === [],
                'conventionDirectories' => ['request' => 'var/json_validate', 'response' => 'var/json_schema'],
                'items' => $coverage,
                ...($table->definitions() === [] ? [] : ['directorySelections' => $table->definitions()]),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function incomingRelationsData(ResourceIncomingRelations $incoming): array
    {
        return [
            'available' => $incoming->available,
            'items' => array_map($this->relationData(...), $incoming->relations),
            'total' => $incoming->total,
            'truncated' => $incoming->truncated,
            // Relations anywhere in the project whose target cannot be read; any may point here.
            'unresolved' => array_map($this->unresolvedRelationData(...), $incoming->unresolved),
            'unresolvedTotal' => $incoming->unresolvedTotal,
            'unresolvedTruncated' => $incoming->unresolvedTotal > count($incoming->unresolved),
        ];
    }

    /** @return array<string,mixed> */
    private function unresolvedRelationData(ResourceUnresolvedRelationFact $relation): array
    {
        return [
            'kind' => $relation->kind,
            'rel' => $relation->rel,
            'sourceUri' => $relation->sourceUri->uri(),
            'sourceMethod' => $relation->sourceMethod,
            'argument' => $relation->argument,
            'reason' => $relation->reason,
            ...($relation->expression === null ? [] : ['expression' => $relation->expression]),
            'sourcePath' => $this->relativePath($relation->sourceFile),
            'byteOffset' => $relation->byteOffset,
            'line' => $relation->line,
            ...($relation->declaringClass === '' ? [] : ['declaringClass' => $relation->declaringClass]),
            // why `not_literal`: what stopped the evaluation of the expression, as `reason: about`
            ...($relation->detail === null ? [] : ['detail' => $relation->detail]),
            ...($relation->origin === null ? [] : ['origin' => $relation->origin]),
        ];
    }

    /** Absolute path of the file that declares the method: the parent's when the Resource inherits it */
    private function methodFile(ResourceFacts $facts, ResourceMethodFact $method): string
    {
        if ($method->file === '' || $this->workspace->value === null) {
            return $facts->resource->file;
        }

        return rtrim($this->workspace->value->root(), '/') . '/' . $method->file;
    }

    /**
     * `layout` and `classAttributesNotRead`, each absent when there is nothing to say.
     *
     * @param list<string> $notRead
     * @return array<string,mixed>
     */
    private function layoutMembers(?ResourceLayoutFact $layout, array $notRead, bool $withParts = true): array
    {
        return [
            ...($layout === null ? [] : ['layout' => $this->layoutData($layout, $withParts)]),
            // class attributes whose class was not read: whether they are layouts is not known
            ...($notRead === [] ? [] : ['classAttributesNotRead' => $notRead]),
        ];
    }

    /** @return array<string,mixed> */
    private function layoutData(ResourceLayoutFact $layout, bool $withParts): array
    {
        return [
            'name' => $layout->name,
            'class' => $layout->class,
            ...($layout->file === '' ? [] : ['sourcePath' => $layout->file]),
            'line' => $layout->line,
            // where the layout attribute is written, in the Resource class
            'attribute' => [
                'sourcePath' => $layout->attributeFile,
                'byteRange' => ['start' => $layout->attributeByteStart, 'end' => $layout->attributeByteEnd],
                'line' => $layout->attributeLine,
            ],
            // `true` when the Resource has an onGet(), `false` when it has none (the layout embeds nothing),
            // `"unknown"` when the class chain could not be read completely and none was found
            'appliesToOnGet' => $layout->appliesToOnGet ?? 'unknown',
            ...($layout->embedDeclaredIn === null ? [] : ['embedDeclaredIn' => $layout->embedDeclaredIn]),
            ...($layout->embedUnresolved === null ? [] : ['embedUnresolved' => $layout->embedUnresolved]),
            ...($withParts ? ['parts' => array_map(
                static fn (ResourceLayoutPartFact $part): array => [
                    'rel' => $part->rel,
                    ...($part->targetUri === null ? [] : ['targetUri' => $part->targetUri->uri()]),
                    ...($part->template === null ? [] : ['template' => $part->template]),
                    ...($part->detail === null ? [] : ['detail' => $part->detail]),
                    'sourcePath' => $part->file,
                    'byteRange' => ['start' => $part->byteStart, 'end' => $part->byteEnd],
                    'line' => $part->line,
                    'declaringClass' => $part->declaringClass,
                ],
                $layout->parts,
            )] : ['partCount' => count($layout->parts)]),
            'problems' => $layout->problems,
        ];
    }

    /** @return array<string,mixed> */
    private function relationData(ResourceRelationFact $relation): array
    {
        return [
            'kind' => $relation->kind,
            'rel' => $relation->rel,
            'sourceUri' => $relation->sourceUri->uri(),
            'sourceMethod' => $relation->sourceMethod,
            'targetUri' => $relation->targetUri->uri(),
            'targetMethod' => $relation->targetMethod,
            'sourcePath' => $this->relativePath($relation->sourceFile),
            'byteOffset' => $relation->byteOffset,
            'line' => $relation->line,
            ...($relation->declaringClass === '' ? [] : ['declaringClass' => $relation->declaringClass]),
            // `layout`: a part of the Resource's layout, written in the layout class's file
            ...($relation->origin === null ? [] : ['origin' => $relation->origin]),
            // `src` or `href` is an expression of constants that was evaluated, to `template`
            ...($relation->resolvedFrom === null ? [] : ['resolvedFrom' => $relation->resolvedFrom]),
            ...($relation->template === null ? [] : ['template' => $relation->template]),
        ];
    }

    /** @return array<string,mixed> */
    private function resourceAttributeData(ResourceAttributeFact $attribute): array
    {
        return [
            'target' => $attribute->target,
            'method' => $attribute->methodName,
            'name' => $attribute->name,
            'fqn' => $attribute->fqn,
            'arguments' => array_map(
                static fn ($argument): array => [
                    'name' => $argument->name,
                    'type' => $argument->valueType,
                    'value' => $argument->value,
                    // The URI argument (`src`, `href`, `uri`) written as an expression of constants: type and value
                    // stay "dynamic" (as written); `evaluated` is what the expression evaluates to, `detail` why it
                    // could not be.
                    ...($argument->evaluated === null ? [] : ['evaluated' => [
                        'value' => $argument->evaluated,
                        'resolvedFrom' => ResourceAttributeArgumentFact::EVALUATED_FROM_CONSTANTS,
                    ]]),
                    ...($argument->detail === null ? [] : ['detail' => $argument->detail]),
                    ...($argument->expression === null ? [] : ['expression' => $argument->expression]),
                ],
                $attribute->arguments,
            ),
            'byteRange' => [
                'start' => $attribute->byteStart,
                'end' => $attribute->byteEnd,
            ],
            // The byte range and line are in this file: the Resource's own, or the parent's of an inherited method.
            'file' => $attribute->file,
            'line' => $attribute->line,
            'declaringClass' => $attribute->declaringClass,
            ...($attribute->origin === null ? [] : ['origin' => $attribute->origin]),
        ];
    }

    /** @return array{source:string,constructorDefaultsExpanded:bool} */
    private function attributeArgumentPolicy(): array
    {
        return [
            'source' => 'explicit_only',
            'constructorDefaultsExpanded' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function contractComparisonData(ContractComparison $comparison): array
    {
        return [
            'resource' => $this->resourceData($comparison->resource),
            'method' => $comparison->method,
            'schemaKind' => $comparison->schemaKind,
            'surfaces' => array_map(
                static fn ($surface): array => [
                    'source' => $surface->source,
                    'status' => $surface->status->value,
                    'subject' => $surface->subject,
                    'names' => $surface->names,
                    ...($surface->directorySelection === [] ? []
                        : ['directorySelection' => $surface->directorySelection]),
                ],
                $comparison->surfaces,
            ),
            'comparison' => $comparison->comparison === null ? null : [
                'compared' => $comparison->comparison->compared,
                'common' => $comparison->comparison->common,
                'onlyInResource' => $comparison->comparison->onlyInResource,
                'onlyInSchema' => $comparison->comparison->onlyInSchema,
                'onlyInAlps' => $comparison->comparison->onlyInAlps,
                'presence' => array_map(
                    static fn ($presence): array => [
                        'name' => $presence->name,
                        'sources' => $presence->sources,
                    ],
                    $comparison->comparison->presence,
                ),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function resourceReferenceData(ResourceReference $reference): array
    {
        return [
            'kind' => $reference->kind,
            'identifier' => $reference->identifier,
            'path' => $this->relativePath($reference->file),
            'byteRange' => [
                'start' => $reference->contentStart,
                'end' => $reference->contentEnd,
            ],
            'line' => $reference->line,
        ];
    }

    /** @return array<string,mixed> */
    private function schemaData(SchemaResolution $resolution): array
    {
        return [
            ...($resolution->directorySelection !== []
                ? ['directorySelection' => $resolution->directorySelection] : []),
            'kind' => $resolution->kind,
            'source' => $resolution->source,
            'path' => $resolution->file === null ? null : $this->relativePath($resolution->file),
            'titleByteOffset' => $resolution->titleOffset,
            ...($resolution->method === null ? [] : ['method' => $resolution->method]),
            ...($resolution->selection === null ? [] : ['selection' => $resolution->selection]),
            'resource' => $resolution->resource === null ? null : $this->resourceData($resolution->resource),
        ];
    }

    /** @return array<string,mixed> */
    private function schemaFactsData(SchemaFacts $facts): array
    {
        return [
            ...$this->schemaData($facts->schema),
            'available' => $facts->available,
            'types' => $facts->types,
            'properties' => array_map(
                static fn ($property): array => [
                    'name' => $property->name,
                    'required' => $property->required,
                    'types' => $property->types,
                ],
                $facts->properties,
            ),
        ];
    }

    /** @return array<string,mixed> */
    private function alpsDescriptorFactsData(AlpsDescriptorFacts $facts): array
    {
        $descriptor = $facts->descriptor;

        return [
            'descriptorId' => $descriptor->resolution->descriptorId,
            'profilePath' => $this->relativePath($descriptor->resolution->profileFile),
            'byteOffset' => $descriptor->resolution->offset,
            'type' => $descriptor->type,
            'name' => $descriptor->name,
            'rt' => $descriptor->rt,
            'href' => $descriptor->href,
            'rel' => $descriptor->rel,
            'doc' => $descriptor->doc,
            'def' => $descriptor->def,
            'tag' => $descriptor->tag,
            'title' => $descriptor->title,
            'relationsOut' => array_map($this->alpsRelationData(...), $facts->outgoingRelations),
            'relationsIn' => array_map($this->alpsRelationData(...), $facts->incomingRelations),
        ];
    }

    /** @return array<string,mixed> */
    private function alpsRelationData(AlpsDescriptorRelationFact $relation): array
    {
        return [
            'kind' => $relation->kind,
            'sourceId' => $relation->sourceId,
            'targetId' => $relation->targetId,
            'targetStatus' => $relation->targetStatus->value,
            'sourceByteOffset' => $relation->sourceOffset,
            'targetByteOffset' => $relation->targetOffset,
        ];
    }

    private function relativePath(string $absolutePath): ?string
    {
        if ($this->workspace->value === null) {
            return null;
        }

        return $this->workspace->value->accessPolicy()->inspectExisting($absolutePath)->value?->relative;
    }

    private function relativeCandidatePath(string $absolutePath): ?string
    {
        if ($this->workspace->value === null) {
            return null;
        }

        $root = rtrim(str_replace('\\', '/', $this->workspace->value->root()), '/');
        $path = str_replace('\\', '/', $absolutePath);
        if ($path === $root) {
            return '';
        }
        if (!str_starts_with($path, $root . '/')) {
            return null;
        }

        return substr($path, strlen($root) + 1);
    }
}
