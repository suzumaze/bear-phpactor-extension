<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\Attribute;
use Microsoft\PhpParser\Node\DelimitedList;
use Microsoft\PhpParser\Node\Expression\ArgumentExpression;
use Microsoft\PhpParser\Node\MethodDeclaration;
use Microsoft\PhpParser\Node\NumericLiteral;
use Microsoft\PhpParser\Node\Parameter;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\Parser;
use Microsoft\PhpParser\Token;
use Microsoft\PhpParser\TokenKind;
use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ChainClass;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ChainMethod;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ParsedClassFiles;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceClassChain;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceClassChainReader;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticResult;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Result\Provenance;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;
use Suzumaze\BearPhpactor\Util\BearRelationAttributeArguments;
use Suzumaze\BearPhpactor\Util\ConstantEvaluation;
use Suzumaze\BearPhpactor\Util\PhpClassDeclaration;
use Suzumaze\BearPhpactor\Util\PhpAttributeName;
use Suzumaze\BearPhpactor\Util\PhpAttributes;
use Suzumaze\BearPhpactor\Util\ResourceObjectInheritance;
use Suzumaze\BearPhpactor\Util\StaticConstantExpression;

/**
 * Reads statically knowable facts from one resolved Resource class.
 */
final class ResourceFactsQuery
{
    private const MAX_PHP_BYTES = 2097152;
    private const MAX_ARGUMENT_LENGTH = 2048;
    /** Characters of an unresolved relation target kept in the reply */
    private const MAX_EXPRESSION_LENGTH = 200;
    private const MAX_CACHE_ENTRIES = 128;
    /** @var array<string,string> */
    private const SUPPORTED_ATTRIBUTES = [
        'BEAR\ApiDoc\Annotation\Alps' => 'Alps',
        'BEAR\RepositoryModule\Annotation\Cacheable' => 'Cacheable',
        'BEAR\RepositoryModule\Annotation\CacheableResponse' => 'CacheableResponse',
        'BEAR\RepositoryModule\Annotation\DependsOn' => 'DependsOn',
        'BEAR\RepositoryModule\Annotation\DonutCache' => 'DonutCache',
        'BEAR\RepositoryModule\Annotation\HttpCache' => 'HttpCache',
        'BEAR\RepositoryModule\Annotation\NoHttpCache' => 'NoHttpCache',
        'BEAR\RepositoryModule\Annotation\Purge' => 'Purge',
        'BEAR\RepositoryModule\Annotation\PurgeAll' => 'PurgeAll',
        'BEAR\RepositoryModule\Annotation\Refresh' => 'Refresh',
        'BEAR\RepositoryModule\Annotation\RefreshCache' => 'RefreshCache',
        'BEAR\Resource\Annotation\Embed' => 'Embed',
        'BEAR\Resource\Annotation\JsonSchema' => 'JsonSchema',
        'BEAR\Resource\Annotation\Link' => 'Link',
    ];
    private const EMBED_FQN = 'BEAR\Resource\Annotation\Embed';
    private const LINK_FQN = 'BEAR\Resource\Annotation\Link';

    /**
     * A result stays valid while the Resource file, every other file it was built from (parents, traits, the
     * project's composer.json) and the answer to "which file does this parent name resolve to" are unchanged.
     *
     * @var array<string,array{
     *     fingerprint:string,
     *     dependencies:array<string,string>,
     *     unresolved:list<string>,
     *     resolved:array<string,string>,
     *     inheritance:ResourceObjectInheritance|null,
     *     result:SemanticResult<ResourceFacts|null>
     * }>
     */
    private array $cache = [];

    /** @var list<string> Least recently used to most recently used. */
    private array $cacheOrder = [];

    /** The parents, traits and constant holders the Resources read, parsed once while their text is unchanged */
    private ParsedClassFiles $parsedFiles;

    public function __construct(
        private ResourceQuery $resourceQuery = new ResourceQuery(),
        private Parser $parser = new Parser(),
        private ResourceResponseShapeExtractor $responseShapeExtractor = new ResourceResponseShapeExtractor(),
        private int $maxCacheEntries = self::MAX_CACHE_ENTRIES,
        private ResourceCallScanner $resourceCallScanner = new ResourceCallScanner(),
        private ResourceDeclaredBodyReader $declaredBodyReader = new ResourceDeclaredBodyReader(),
        private ResourceLayoutReader $layoutReader = new ResourceLayoutReader(),
        ?ParsedClassFiles $parsedFiles = null,
    ) {
        $this->parsedFiles = $parsedFiles ?? new ParsedClassFiles($parser);
    }

    /** @return SemanticResult<ResourceFacts|null> */
    public function describeInWorkspace(
        WorkspaceContext $workspace,
        string $uri,
        ?string $contextPath = null,
    ): SemanticResult {
        $resolved = $this->resourceQuery->resolveInWorkspace($workspace, $uri, $contextPath);
        if ($resolved->status === SemanticStatus::Ok && $resolved->value !== null) {
            return $this->facts($workspace, $resolved->value);
        }
        if ($resolved->status !== SemanticStatus::Ambiguous) {
            return SemanticResult::failure($resolved->status);
        }

        $candidates = [];
        foreach ($resolved->candidates as $candidate) {
            $facts = $this->facts($workspace, $candidate);
            if ($facts->value === null) {
                return SemanticResult::failure($facts->status);
            }
            $candidates[] = $facts->value;
        }

        return SemanticResult::ambiguous($candidates);
    }

    /**
     * Parse facts for a Resource that has already been resolved by another
     * semantic query. This avoids resolving duplicate URI identities again
     * while building workspace-wide relationship indexes.
     *
     * @return SemanticResult<ResourceFacts|null>
     */
    public function describeResolutionInWorkspace(
        WorkspaceContext $workspace,
        ResourceResolution $resource,
    ): SemanticResult {
        return $this->facts($workspace, $resource);
    }

    /** @return SemanticResult<ResourceFacts|null> */
    private function facts(WorkspaceContext $workspace, ResourceResolution $resource): SemanticResult
    {
        $path = $workspace->accessPolicy()->inspectExisting($resource->file);
        if ($path->value === null) {
            return SemanticResult::failure($path->status);
        }

        $source = @file_get_contents($path->value->absolute, false, null, 0, self::MAX_PHP_BYTES + 1);
        if ($source === false) {
            return SemanticResult::notFound();
        }
        if (strlen($source) > self::MAX_PHP_BYTES) {
            return SemanticResult::parseError();
        }

        $fingerprint = $this->fingerprint($path->value->absolute, $source);
        $cacheKey = $workspace->root() . "\0" . $path->value->absolute . "\0"
            . $resource->uri->uri() . "\0" . $resource->fqn;
        if (isset($this->cache[$cacheKey]) && $this->isFresh($this->cache[$cacheKey], $fingerprint)) {
            $this->touchCache($cacheKey);

            return $this->cache[$cacheKey]['result'];
        }

        $class = PhpClassDeclaration::findInSource($source, $path->value->absolute, $this->parser);
        if (!$class instanceof ClassDeclaration) {
            $result = SemanticResult::parseError();
            $this->cacheResult($cacheKey, $fingerprint, [], [], [], null, $result);

            return $result;
        }

        // Every parent up to BEAR\Resource\ResourceObject is read, because PHP calls the method a parent declares
        // when the Resource does not redeclare it. A fresh reader per read, which records what this result was
        // read from; the parse of a parent or trait is shared, and kept only while its text is the same.
        $project = $workspace->project($path->value->relative)->value;
        $reader = new ResourceClassChainReader($workspace, $project, $this->parser, $this->parsedFiles);
        $chain = $reader->startChain(
            $resource->fqn,
            $path->value->absolute,
            $path->value->relative,
            $source,
            $class,
        );

        $methods = [];
        $relations = [];
        $unresolvedRelations = [];
        // `self::` and `Fqcn::X` in an attribute are looked up in the classes the reader can read; every file read
        // is among the result's evidence and its cache dependencies.
        $evaluator = new StaticConstantExpression($reader);
        // Attributes of the class itself only: PHP reflection does not return a parent's class attributes.
        $own = $chain->classes[0] ?? new ChainClass(
            $resource->fqn,
            $path->value->absolute,
            $path->value->relative,
            $source,
            $class,
            false,
        );
        $attributes = $this->attributeFacts($class, 'class', null, $own, $evaluator);
        foreach ($chain->resourceMethods() as $declared) {
            $declaring = $declared->class;
            $member = $declared->node;
            $methodUnresolved = [];
            // The relations belong to the Resource (its URI is the source and the base of a path-only target) but
            // are written in the declaring class's file.
            $methodRelations = $this->relations(
                $member,
                $member->getName(),
                $resource,
                $declaring,
                $evaluator,
                $methodUnresolved,
            );
            array_push($unresolvedRelations, ...$methodUnresolved);
            $embedRels = [];
            $embeds = false;
            // An embed whose src cannot be read still sets its rel key before the method runs. One whose rel cannot
            // be read sets a key too, which is not named.
            foreach ([...$methodRelations, ...$methodUnresolved] as $relation) {
                if ($relation->kind !== 'embed') {
                    continue;
                }
                $embeds = true;
                if (!$relation instanceof ResourceUnresolvedRelationFact || $relation->argument !== 'rel') {
                    $embedRels[] = $relation->rel;
                }
            }
            $method = new ResourceMethodFact(
                $member->getName(),
                $this->parameters($member),
                $this->responseShapeExtractor->extract($member, $declaring->source),
                !$embeds ? [] : array_map(
                    static fn (array $replacement): array => [...$replacement, 'rels' => $embedRels],
                    $this->responseShapeExtractor->bodyReplacements($member, $declaring->source),
                ),
                $declaring->fqn,
                $declaring->relative,
            );
            $methods[] = $method;
            array_push(
                $attributes,
                ...$this->attributeFacts($member, 'method', $method->name, $declaring, $evaluator),
            );
            array_push($relations, ...$methodRelations);
        }
        array_push($attributes, ...$this->overriddenDependsOn($chain, $evaluator));

        // The layout is a class attribute; its parts are embedded by the effective onGet(), as its own #[Embed]s are.
        $methodsIncomplete = $this->methodsIncomplete($chain, $reader);
        $layout = $this->layoutReader->read(
            $workspace,
            $own,
            $chain,
            $resource,
            $reader,
            $evaluator,
            array_keys(self::SUPPORTED_ATTRIBUTES),
            $this->onGetEmbedRels($relations, $unresolvedRelations),
            $methodsIncomplete,
        );
        array_push($relations, ...$layout->relations);
        array_push($unresolvedRelations, ...$layout->unresolved);

        usort(
            $methods,
            static fn (ResourceMethodFact $left, ResourceMethodFact $right): int => $left->name <=> $right->name,
        );
        usort(
            $relations,
            static fn (ResourceRelationFact $left, ResourceRelationFact $right): int => [
                $left->sourceUri->uri(),
                $left->targetUri->uri(),
                $left->rel,
                $left->kind,
                $left->sourceFile,
                $left->byteOffset,
            ] <=> [
                $right->sourceUri->uri(),
                $right->targetUri->uri(),
                $right->rel,
                $right->kind,
                $right->sourceFile,
                $right->byteOffset,
            ],
        );
        usort(
            $attributes,
            static fn (ResourceAttributeFact $left, ResourceAttributeFact $right): int => [
                $left->target,
                $left->methodName ?? '',
                $left->fqn,
                $left->file,
                $left->byteStart,
            ] <=> [
                $right->target,
                $right->methodName ?? '',
                $right->fqn,
                $right->file,
                $right->byteStart,
            ],
        );
        $outgoingReferences = $this->resourceCallScanner->scan($class, $source, $path->value->absolute);

        $result = SemanticResult::ok(
            new ResourceFacts(
                $resource,
                $methods,
                $relations,
                $attributes,
                $outgoingReferences,
                $this->declaredBodyReader->read($class, $source),
                $unresolvedRelations,
                $methodsIncomplete,
                $layout->layout,
                $layout->attributesNotRead,
            ),
            array_map(Provenance::savedFile(...), $reader->files()),
        );
        $dependencies = $reader->dependencies();
        if ($project !== null) {
            $dependencies[] = $project->root() . '/composer.json';
        }
        $this->cacheResult(
            $cacheKey,
            $fingerprint,
            array_values(array_diff($dependencies, [$path->value->absolute])),
            $reader->unresolvedNames(),
            $reader->resolvedNames(),
            $reader->inheritance(),
            $result,
        );

        return $result;
    }

    /**
     * `#[DependsOn]` on every `onGet()` the Resource's `onGet()` overrides. PHP and qr-graph union them: a parent's
     * dependencies still apply when a subclass overrides the method (DependsOnTemplates::ofOnGet()). The effective
     * `onGet()` keeps its own as ordinary attributes; these are marked `origin: overridden`.
     *
     * @return list<ResourceAttributeFact>
     */
    private function overriddenDependsOn(ResourceClassChain $chain, StaticConstantExpression $evaluator): array
    {
        $declarations = $chain->declarationsOf('onGet');
        $effective = array_shift($declarations);
        if (!$effective instanceof ChainMethod || !ResourceClassChain::isResourceMethod($effective->node)) {
            return [];
        }

        $facts = [];
        foreach ($declarations as $declared) {
            $attributes = $this->attributeFacts(
                $declared->node,
                'method',
                $effective->node->getName(),
                $declared->class,
                $evaluator,
                ResourceAttributeFact::ORIGIN_OVERRIDDEN,
            );
            foreach ($attributes as $attribute) {
                if ($attribute->name === 'DependsOn') {
                    $facts[] = $attribute;
                }
            }
        }

        return $facts;
    }

    /**
     * The `rel`s of the `#[Embed]`s on `onGet()`, which a layout part must not repeat.
     *
     * @param list<ResourceRelationFact> $relations
     * @param list<ResourceUnresolvedRelationFact> $unresolved
     * @return list<string>
     */
    private function onGetEmbedRels(array $relations, array $unresolved): array
    {
        $rels = [];
        foreach ([...$relations, ...$unresolved] as $relation) {
            $isOnGetEmbed = $relation->kind === 'embed' && strcasecmp($relation->sourceMethod, 'onGet') === 0;
            if ($isOnGetEmbed && $relation->rel !== '') {
                $rels[] = $relation->rel;
            }
        }

        return $rels;
    }

    /**
     * @return array{reason:string,name:string}|null
     */
    private function methodsIncomplete(ResourceClassChain $chain, ResourceClassChainReader $reader): ?array
    {
        foreach ($chain->classes as $class) {
            $problem = $reader->traitProblem($class);
            if ($problem !== null) {
                return $problem;
            }
        }

        return $chain->missingParent === null ? null : ['reason' => 'parent_not_read', 'name' => $chain->missingParent];
    }

    /** `sha256:mtime:size` of a file's contents as read, or of the file on disk when no contents are given */
    private function fingerprint(string $absolute, ?string $contents = null): ?string
    {
        clearstatcache(true, $absolute);
        $contents ??= @file_get_contents($absolute, false, null, 0, self::MAX_PHP_BYTES + 1);
        if ($contents === false) {
            return null;
        }
        $modified = filemtime($absolute);

        return hash('sha256', $contents) . ':' . ($modified === false ? 'unknown' : (string) $modified)
            . ':' . strlen($contents);
    }

    /**
     * @param array{
     *     fingerprint:string,
     *     dependencies:array<string,string>,
     *     unresolved:list<string>,
     *     resolved:array<string,string>,
     *     inheritance:ResourceObjectInheritance|null,
     *     result:SemanticResult<ResourceFacts|null>
     * } $entry
     */
    private function isFresh(array $entry, string $fingerprint): bool
    {
        if ($entry['fingerprint'] !== $fingerprint) {
            return false;
        }
        foreach ($entry['dependencies'] as $file => $recorded) {
            if (($this->fingerprint($file) ?? '') !== $recorded) {
                return false;
            }
        }
        // A parent or trait that did not resolve to a file may do so now.
        foreach ($entry['unresolved'] as $name) {
            if ($entry['inheritance']?->fileForFqn($name) !== null) {
                return false;
            }
        }
        // One that did may now resolve to another file: Composer takes a file under a longer PSR-4 prefix first, and
        // one can appear there while the file that was read stays as it is.
        foreach ($entry['resolved'] as $name => $file) {
            if ($entry['inheritance']?->fileForFqn((string) $name) !== $file) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $dependencies absolute paths of the other files the result was built from
     * @param list<string> $unresolved names that did not resolve to a file
     * @param array<string,string> $resolved names that resolved to a file, and the file
     * @param SemanticResult<ResourceFacts|null> $result
     */
    private function cacheResult(
        string $key,
        string $fingerprint,
        array $dependencies,
        array $unresolved,
        array $resolved,
        ?ResourceObjectInheritance $inheritance,
        SemanticResult $result,
    ): void {
        if ($this->maxCacheEntries < 1) {
            return;
        }
        $recorded = [];
        foreach ($dependencies as $file) {
            // A dependency that cannot be read now is recorded as absent, and so is fresh only while it stays so.
            $recorded[$file] = $this->fingerprint($file) ?? '';
        }
        $this->cache[$key] = [
            'fingerprint' => $fingerprint,
            'dependencies' => $recorded,
            'unresolved' => $unresolved,
            'resolved' => $resolved,
            'inheritance' => $inheritance,
            'result' => $result,
        ];
        $this->touchCache($key);
        while (count($this->cacheOrder) > $this->maxCacheEntries) {
            $oldest = array_shift($this->cacheOrder);
            if ($oldest !== null) {
                unset($this->cache[$oldest]);
            }
        }
    }

    private function touchCache(string $key): void
    {
        $position = array_search($key, $this->cacheOrder, true);
        if ($position !== false) {
            unset($this->cacheOrder[$position]);
            $this->cacheOrder = array_values($this->cacheOrder);
        }
        $this->cacheOrder[] = $key;
    }

    /** @return list<ResourceParameterFact> */
    private function parameters(MethodDeclaration $method): array
    {
        return $this->parametersFromList($method->parameters);
    }

    /** @return list<ResourceParameterFact> */
    private function parametersFromList(mixed $parameterList): array
    {
        if (!$parameterList instanceof DelimitedList) {
            return [];
        }

        $parameters = [];
        foreach ($parameterList->getElements() as $parameter) {
            if (!$parameter instanceof Parameter) {
                continue;
            }
            $name = $parameter->getName();
            if (!is_string($name) || $name === '') {
                continue;
            }

            $type = $parameter->typeDeclarationList instanceof Node
                ? trim($parameter->typeDeclarationList->getText())
                : '';
            if ($parameter->questionToken instanceof Token) {
                $type = '?' . $type;
            }
            $parameters[] = new ResourceParameterFact($name, $type === '' ? null : $type);
        }

        return $parameters;
    }

    /**
     * @param ChainClass $declaring the class that declares the method, whose file the attributes are in and whose
     *                              `self::` an expression of constants refers to
     * @param list<ResourceUnresolvedRelationFact> $unresolved receives the attributes whose target cannot be read
     * @return list<ResourceRelationFact>
     */
    private function relations(
        MethodDeclaration $method,
        string $methodName,
        ResourceResolution $resource,
        ChainClass $declaring,
        StaticConstantExpression $evaluator,
        array &$unresolved,
    ): array {
        $source = $declaring->source;
        $relations = [];
        foreach ($this->attributes($method) as $attribute) {
            $kind = $this->relationKind($attribute);
            if ($kind === null) {
                continue;
            }

            $arguments = $kind === 'embed'
                ? BearRelationAttributeArguments::forEmbed($attribute, $source)
                : BearRelationAttributeArguments::forLink($attribute, $source);
            $targetArgument = $kind === 'embed' ? 'src' : 'href';
            $expression = $arguments->expression($targetArgument);
            $evaluated = false;
            $detail = null;
            // A string literal is read as it always was; any other expression is evaluated, or says why not.
            $target = $arguments->stringValue($targetArgument);
            if ($target === null && $expression instanceof Node && !$expression instanceof StringLiteral) {
                $evaluation = $evaluator->evaluate($expression, $declaring->fqn);
                $target = $evaluation->string();
                $evaluated = $target !== null;
                $detail = $this->refusal($evaluation);
            }
            $rel = $arguments->stringValue('rel');
            $relExpression = $arguments->expression('rel');
            $relDetail = null;
            if ($rel === null && $relExpression instanceof Node) {
                // a `rel` written as an expression is evaluated like `src`; a missing one stays the empty rel
                $relEvaluation = $evaluator->evaluate($relExpression, $declaring->fqn);
                $rel = $relEvaluation->string();
                $relDetail = $this->refusal($relEvaluation);
            }
            $targetUri = $target === null ? null : $this->targetUri($target, $resource->uri);
            if ($targetUri === null && $expression instanceof StringLiteral) {
                // a double-quoted string with `$` in it is not a value, and says so
                $detail = $this->refusal($evaluator->evaluate($expression, $declaring->fqn));
            }
            $line = substr_count($source, "\n", 0, $attribute->getStartPosition()) + 1;
            if ($rel === null && $relExpression instanceof Node) {
                // Which relation this is cannot be said, so it is no relation with rel '' (its target may be
                // known: not enough to name it).
                $unresolved[] = new ResourceUnresolvedRelationFact(
                    $kind,
                    '',
                    $resource->uri,
                    $methodName,
                    'rel',
                    'not_literal',
                    $this->expressionText($relExpression),
                    $declaring->file,
                    $attribute->getStartPosition(),
                    $line,
                    $declaring->fqn,
                    $relDetail,
                );
                continue;
            }
            if ($targetUri === null) {
                $unresolved[] = new ResourceUnresolvedRelationFact(
                    $kind,
                    $rel ?? '',
                    $resource->uri,
                    $methodName,
                    $targetArgument,
                    match (true) {
                        !$expression instanceof Node => 'missing',
                        $target === null => 'not_literal',
                        default => 'invalid_uri',
                    },
                    $expression instanceof Node ? $this->expressionText($expression) : null,
                    $declaring->file,
                    $attribute->getStartPosition(),
                    $line,
                    $declaring->fqn,
                    $target !== null && $evaluated ? 'evaluated_not_a_resource_uri: ' . $this->cut($target) : $detail,
                );
                continue;
            }

            $targetMethod = 'onGet';
            if ($kind === 'link') {
                $linkMethod = $arguments->stringValue('method');
                if ($arguments->has('method') && $linkMethod === null) {
                    $targetMethod = null;
                } elseif ($linkMethod !== null && $linkMethod !== '') {
                    $targetMethod = 'on' . ucfirst(strtolower($linkMethod));
                }
            }

            $relations[] = new ResourceRelationFact(
                $kind,
                $rel ?? '',
                $resource->uri,
                $methodName,
                $targetUri,
                $targetMethod,
                $declaring->file,
                $attribute->getStartPosition(),
                $line,
                $declaring->fqn,
                resolvedFrom: $evaluated ? ResourceRelationFact::RESOLVED_FROM_CONSTANTS : null,
                template: $evaluated ? $target : null,
            );
        }

        return $relations;
    }

    /** Why an evaluation stopped, or `not_a_string` when it produced something that is not a string */
    private function refusal(ConstantEvaluation $evaluation): ?string
    {
        if (!$evaluation->resolved()) {
            return $evaluation->refusal;
        }

        return $evaluation->string() === null ? 'not_a_string' : null;
    }

    private function cut(string $text): string
    {
        return strlen($text) <= self::MAX_EXPRESSION_LENGTH
            ? $text
            : substr($text, 0, self::MAX_EXPRESSION_LENGTH) . '…';
    }

    /** @return iterable<Attribute> */
    private function attributes(ClassDeclaration|MethodDeclaration $declaration): iterable
    {
        return PhpAttributes::of($declaration);
    }

    /**
     * @param 'class'|'method' $target
     * @param ChainClass $declaring the class whose file the declaration is in
     * @return list<ResourceAttributeFact>
     */
    private function attributeFacts(
        ClassDeclaration|MethodDeclaration $declaration,
        string $target,
        ?string $methodName,
        ChainClass $declaring,
        StaticConstantExpression $evaluator,
        ?string $origin = null,
    ): array {
        $source = $declaring->source;
        $facts = [];
        foreach ($this->attributes($declaration) as $attribute) {
            $fqn = $this->attributeFqn($attribute);
            if ($fqn === null || !isset(self::SUPPORTED_ATTRIBUTES[$fqn])) {
                continue;
            }
            $name = self::SUPPORTED_ATTRIBUTES[$fqn];

            // The argument that names a URI is evaluated when it is an expression of constants.
            $uri = $this->uriExpression($attribute, $name, $source);
            $evaluation = $uri instanceof Node && !$uri instanceof StringLiteral
                ? $evaluator->evaluate($uri, $declaring->fqn)
                : null;

            $arguments = [];
            if ($attribute->argumentExpressionList instanceof DelimitedList) {
                foreach ($attribute->argumentExpressionList->getElements() as $argument) {
                    if ($argument instanceof ArgumentExpression) {
                        $arguments[] = $this->attributeArgument(
                            $argument,
                            $source,
                            $evaluation !== null && $argument->expression === $uri ? $evaluation : null,
                        );
                    }
                }
            }
            $facts[] = new ResourceAttributeFact(
                $target,
                $methodName,
                $name,
                $fqn,
                $arguments,
                $attribute->getStartPosition(),
                $attribute->getEndPosition(),
                $declaring->relative,
                $declaring->fqn,
                substr_count($source, "\n", 0, $attribute->getStartPosition()) + 1,
                $origin,
            );
        }

        return $facts;
    }

    /** The expression that supplies the URI of an attribute that names one: `src`, `href` or `uri` */
    private function uriExpression(Attribute $attribute, string $name, string $source): ?Node
    {
        switch ($name) {
            case 'Embed':
                return BearRelationAttributeArguments::forEmbed($attribute, $source)->expression('src');
            case 'Link':
                return BearRelationAttributeArguments::forLink($attribute, $source)->expression('href');
            case 'DependsOn':
            case 'Refresh':
            case 'Purge':
                if (!$attribute->argumentExpressionList instanceof DelimitedList) {
                    return null;
                }
                $first = null;
                foreach ($attribute->argumentExpressionList->getElements() as $argument) {
                    if (!$argument instanceof ArgumentExpression) {
                        continue;
                    }
                    if ($argument->name instanceof Token) {
                        if ($argument->name->getText($source) === 'uri') {
                            return $argument->expression instanceof Node ? $argument->expression : null;
                        }
                        continue;
                    }
                    $first ??= $argument->expression instanceof Node ? $argument->expression : null;
                }

                return $first;
            default:
                return null;
        }
    }

    private function attributeFqn(Attribute $attribute): ?string
    {
        return PhpAttributeName::resolve($attribute);
    }

    private function attributeArgument(
        ArgumentExpression $argument,
        string $source,
        ?ConstantEvaluation $evaluation = null,
    ): ResourceAttributeArgumentFact {
        $name = $argument->name instanceof Token ? $argument->name->getText($source) : null;
        if (!$argument->expression instanceof Node) {
            return new ResourceAttributeArgumentFact($name, 'dynamic', null);
        }
        if ($evaluation !== null) {
            return new ResourceAttributeArgumentFact(
                $name,
                'dynamic',
                null,
                $evaluation->string(),
                $this->refusal($evaluation),
                $this->expressionText($argument->expression),
            );
        }
        if ($argument->expression instanceof StringLiteral) {
            $value = $argument->expression->getStringContentsText();

            return strlen($value) <= self::MAX_ARGUMENT_LENGTH
                ? new ResourceAttributeArgumentFact($name, 'string', $value)
                : new ResourceAttributeArgumentFact($name, 'dynamic', null);
        }

        $raw = trim($argument->expression->getText());
        if ($raw === '' || strlen($raw) > self::MAX_ARGUMENT_LENGTH) {
            return new ResourceAttributeArgumentFact($name, 'dynamic', null);
        }
        if ($argument->expression instanceof NumericLiteral) {
            return new ResourceAttributeArgumentFact($name, 'number', $raw);
        }

        return match (strtolower($raw)) {
            'true' => new ResourceAttributeArgumentFact($name, 'boolean', true),
            'false' => new ResourceAttributeArgumentFact($name, 'boolean', false),
            'null' => new ResourceAttributeArgumentFact($name, 'null', null),
            default => new ResourceAttributeArgumentFact($name, 'dynamic', null),
        };
    }

    /** @return 'embed'|'link'|null */
    private function relationKind(Attribute $attribute): ?string
    {
        return match ($this->attributeFqn($attribute)) {
            self::EMBED_FQN => 'embed',
            self::LINK_FQN => 'link',
            default => null,
        };
    }

    /** Source text on one line, cut on a character boundary so that it stays valid UTF-8 */
    private function expressionText(Node $expression): string
    {
        $text = (string) preg_replace('/\s+/', ' ', trim($expression->getText()));
        if (strlen($text) <= self::MAX_EXPRESSION_LENGTH) {
            return $text;
        }

        return preg_match('/^.{0,' . self::MAX_EXPRESSION_LENGTH . '}/su', $text, $match) === 1
            ? rtrim($match[0]) . '…'
            : '';
    }

    private function targetUri(string $target, ResourceUri $source): ?ResourceUri
    {
        return ResourceTargetUri::resolve($target, $source);
    }
}
