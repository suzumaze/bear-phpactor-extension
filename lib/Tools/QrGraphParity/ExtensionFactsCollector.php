<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

use ReflectionClassConstant;
use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFacts;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

use function Amp\Promise\wait;

/**
 * Reads what the extension reports about every resource of an application, through the requests an MCP client
 * calls: the resource list (`bear/resource/list`) and, for each resource, the attributes with their written
 * arguments exactly as `bear/resource/attributes` serialises them (SemanticQueryHandler::describeResourceAttributes).
 * Nothing here reads the application's source itself.
 *
 * Two things are not in the attributes response and come from the facts query the handler is built on, the same
 * ResourceFactsQuery and the same parse (it is shared with the handler, so the second read is a cache hit): the
 * method list, and the Link/Embed relations the extension resolved or could not (`relationsOut`). Those two are
 * only serialised by `bear/resource/describe`, which also resolves templates and schemas and so composes the
 * application's DI contexts on every call: about a second per resource on a small application and over ten on a
 * large one, for nothing the check compares.
 *
 * Shape of the result (what ExtensionProjection reads):
 *
 *   supportedAttributes  the attribute names the extension reports at all
 *   resources[]          uri, fqn, path, methods[], attributes[], relations[], unresolved[], layout, and the class
 *                        attributes whose class was not read (so whether they are layouts is not known)
 *   duplicates[]         a class the list names under a second URI: uri, of
 *   errors[]             a resource a request failed for: uri, stage, status
 *
 * Every declaration carries the workspace-relative `file` it is written in and its byte offset or range there: for a
 * method the Resource inherits that is the parent's file, so a declaration is identified by file and offset together.
 *
 * @phpstan-type AttributeFacts array{target:string,method:?string,name:string,fqn:string,
 *     arguments:list<array{name:?string,type:string,value:mixed,evaluated?:array{value:string,resolvedFrom:string},
 *     detail?:string,expression?:string}>,byteRange:array{start:int,end:int},
 *     file:string,line:int,declaringClass:string,origin?:string}
 * @phpstan-type RelationFacts array{kind:string,rel:string,method:string,targetUri:?string,file:string,
 *     byteOffset:int,line:int,origin?:?string}
 * @phpstan-type UnresolvedFacts array{kind:string,rel:string,method:string,argument:string,reason:string,
 *     file:string,byteOffset:int,line:int,origin?:?string}
 * @phpstan-type LayoutFacts array{class:string,name:string,appliesToOnGet:?bool,
 *     parts:list<array{rel:string,uri:?string,detail:?string}>,embedUnresolved:?string,
 *     problems:list<array{reason:string,detail:string}>}
 * @phpstan-type ResourceEntry array{uri:string,fqn:string,path:?string,methods:list<string>,
 *     attributes:list<AttributeFacts>,relations:list<RelationFacts>,unresolved:list<UnresolvedFacts>,
 *     layout?:?LayoutFacts,classAttributesNotRead?:list<string>}
 */
final class ExtensionFactsCollector
{
    private const SCHEMES = ['app', 'page'];
    private const PAGE = 200;

    /** @var (callable(int,int):void)|null */
    private $progress;
    private readonly ResourceFactsQuery $facts;

    /**
     * @param (callable(int,int):void)|null $progress called with (done, total) after each resource
     * @param ResourceFactsQuery|null $facts the query the handler was built with, so both read one parse
     */
    public function __construct(
        private readonly SemanticQueryHandler $handler,
        private readonly string $appRoot,
        ?callable $progress = null,
        ?ResourceFactsQuery $facts = null,
    ) {
        $this->progress = $progress;
        $this->facts = $facts ?? new ResourceFactsQuery();
    }

    /**
     * @return array{supportedAttributes:list<string>,resources:list<ResourceEntry>,
     *     duplicates:list<array{uri:string,of:string}>,
     *     errors:list<array{uri:string,stage:string,status:string}>}
     */
    public function collect(): array
    {
        $errors = [];
        $duplicates = [];
        $listed = $this->listed($errors, $duplicates);
        $workspace = WorkspaceContext::fromRoot($this->appRoot)->value;

        $resources = [];
        $total = count($listed);
        $done = 0;
        foreach ($listed as $item) {
            if ($workspace === null) {
                $errors[] = ['uri' => $item['uri'], 'stage' => 'workspace', 'status' => 'unavailable'];
            } else {
                $resource = $this->resource($workspace, $item, $errors);
                if ($resource !== null) {
                    $resources[] = $resource;
                }
            }
            if ($this->progress !== null) {
                ($this->progress)(++$done, $total);
            }
        }

        return [
            'supportedAttributes' => self::supportedAttributes(),
            'resources' => $resources,
            'duplicates' => $duplicates,
            'errors' => $errors,
        ];
    }

    /**
     * The attribute names the extension reports, from its own list: an attribute it does not report cannot be
     * compared, and must not be mistaken for one the application does not declare.
     *
     * @return list<string>
     */
    public static function supportedAttributes(): array
    {
        $names = (new ReflectionClassConstant(ResourceFactsQuery::class, 'SUPPORTED_ATTRIBUTES'))->getValue();

        return is_array($names) ? array_values(array_map('strval', $names)) : [];
    }

    /**
     * @param list<array{uri:string,stage:string,status:string}> $errors
     * @param list<array{uri:string,of:string}> $duplicates
     * @return list<array{uri:string,fqn:string,path:?string}>
     */
    private function listed(array &$errors, array &$duplicates): array
    {
        $listed = [];
        $seen = [];
        foreach (self::SCHEMES as $scheme) {
            for ($offset = 0;; $offset += self::PAGE) {
                $page = wait($this->handler->listResources($scheme, '', self::PAGE, $offset));
                if (($page['status'] ?? null) !== 'ok') {
                    $status = (string) ($page['status'] ?? '');
                    $errors[] = ['uri' => $scheme . '://', 'stage' => 'list', 'status' => $status];
                    break;
                }
                foreach ($page['data']['resources'] ?? [] as $item) {
                    $fqn = (string) $item['fqn'];
                    if (isset($seen[$fqn])) {
                        $duplicates[] = ['uri' => (string) $item['uri'], 'of' => $seen[$fqn]];
                        continue;
                    }
                    $seen[$fqn] = (string) $item['uri'];
                    $listed[] = ['uri' => (string) $item['uri'], 'fqn' => $fqn, 'path' => $item['path'] ?? null];
                }
                if (($page['data']['truncated'] ?? false) !== true) {
                    break;
                }
            }
        }

        return $listed;
    }

    /**
     * @param array{uri:string,fqn:string,path:?string} $item
     * @param list<array{uri:string,stage:string,status:string}> $errors
     * @return ResourceEntry|null
     */
    private function resource(WorkspaceContext $workspace, array $item, array &$errors): ?array
    {
        $uri = $item['uri'];
        $described = wait($this->handler->describeResourceAttributes($uri));
        if (($described['status'] ?? null) !== 'ok') {
            $errors[] = ['uri' => $uri, 'stage' => 'attributes', 'status' => (string) ($described['status'] ?? '')];

            return null;
        }
        $result = $this->facts->describeInWorkspace($workspace, $uri);
        $facts = $result->value;
        if ($result->status !== SemanticStatus::Ok || !$facts instanceof ResourceFacts) {
            $errors[] = ['uri' => $uri, 'stage' => 'facts', 'status' => $result->status->value];

            return null;
        }
        $policy = $workspace->accessPolicy();
        $relative = static fn (string $file): string => $policy->inspectExisting($file)->value->relative ?? $file;

        return [
            'uri' => $uri,
            'fqn' => $item['fqn'],
            'path' => $item['path'],
            'methods' => array_map(static fn ($method): string => $method->name, $facts->methods),
            'attributes' => $described['data']['attributes'],
            'relations' => array_map(
                static fn ($relation): array => [
                    'kind' => $relation->kind,
                    'rel' => $relation->rel,
                    'method' => $relation->sourceMethod,
                    'targetUri' => $relation->targetUri->uri(),
                    'file' => $relative($relation->sourceFile),
                    'byteOffset' => $relation->byteOffset,
                    'line' => $relation->line,
                    'origin' => $relation->origin,
                ],
                $facts->outgoingRelations,
            ),
            'unresolved' => array_map(
                static fn ($relation): array => [
                    'kind' => $relation->kind,
                    'rel' => $relation->rel,
                    'method' => $relation->sourceMethod,
                    'argument' => $relation->argument,
                    'reason' => $relation->reason,
                    'file' => $relative($relation->sourceFile),
                    'byteOffset' => $relation->byteOffset,
                    'line' => $relation->line,
                    'origin' => $relation->origin,
                ],
                $facts->unresolvedRelations,
            ),
            'layout' => $facts->layout === null ? null : [
                'class' => $facts->layout->class,
                'name' => $facts->layout->name,
                'appliesToOnGet' => $facts->layout->appliesToOnGet,
                'parts' => array_map(
                    static fn ($part): array => [
                        'rel' => $part->rel,
                        'uri' => $part->targetUri?->uri(),
                        'detail' => $part->detail,
                    ],
                    $facts->layout->parts,
                ),
                'embedUnresolved' => $facts->layout->embedUnresolved,
                'problems' => $facts->layout->problems,
            ],
            'classAttributesNotRead' => $facts->classAttributesNotRead,
        ];
    }
}
