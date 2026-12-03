<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Suzumaze\BearPhpactor\Semantic\Resource\ResourceQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Result\Provenance;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticResult;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

/**
 * `page://self/#link=self:goX,self:doY{?form*}` の各ホップが、どの #[Link] を使い、どこに着き、
 * どこで壊れるか (LinkRelException など) を、アプリを動かさずに答える。
 *
 * BEAR\Resource\Linker (default) と BEAR\Dev\DeclaredMethodLinker (declared) の両方の規則で
 * たどる。応答のボディや実行時の分岐に依存する所は、推測せず needs_runtime で止まる。
 */
final class ResourceLinkChainQuery
{
    public const LINKER_DEFAULT = 'default';
    public const LINKER_DECLARED = 'declared';
    public const MAX_LINKS = 100;
    private const MAX_URI_LENGTH = 8192;
    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];

    public function __construct(
        private ResourceQuery $resourceQuery = new ResourceQuery(),
        private DeclaredLinkReader $linkReader = new DeclaredLinkReader(),
        private LinkExitsReader $exitsReader = new LinkExitsReader(),
    ) {
    }

    /**
     * @param string $method ルートのリクエストの HTTP メソッド
     * @param string|null $linker default | declared。null なら両方
     * @return SemanticResult<ResourceLinkChain|null>
     */
    public function followInWorkspace(
        WorkspaceContext $workspace,
        string $uri,
        ?string $contextPath = null,
        string $method = 'get',
        ?string $linker = null,
    ): SemanticResult {
        $verb = strtolower($method);
        if (
            !in_array($verb, self::VERBS, true)
            || !in_array($linker, [null, self::LINKER_DEFAULT, self::LINKER_DECLARED], true)
            || $uri === ''
            || strlen($uri) > self::MAX_URI_LENGTH
        ) {
            return SemanticResult::invalidInput();
        }

        try {
            $chain = LinkChainUri::parse($uri);
        } catch (LinkQueryTooLarge) {
            return SemanticResult::invalidInput();
        } catch (InvalidLinkFragment $exception) {
            return SemanticResult::ok(
                ResourceLinkChain::invalidFragment($uri, $exception->getMessage(), $exception->segment()),
                [Provenance::derived()],
            );
        }
        if (count($chain->links) > self::MAX_LINKS) {
            return SemanticResult::invalidInput();
        }

        $project = $workspace->project($contextPath);
        if ($project->value === null) {
            return SemanticResult::failure($project->status);
        }
        $resolved = $this->resourceQuery->resolveInWorkspace($workspace, $chain->resourcePart, $contextPath);
        if ($resolved->status === SemanticStatus::Ambiguous) {
            $links = array_map(static fn (ChainLink $link): array => $link->toArray(), $chain->links);

            return SemanticResult::ambiguous(array_map(
                fn (ResourceResolution $candidate): ResourceLinkChain => ResourceLinkChain::followed(
                    $uri,
                    $this->rootData($workspace, $candidate, $verb),
                    $links,
                    null,
                    null,
                ),
                $resolved->candidates,
            ));
        }
        if ($resolved->status !== SemanticStatus::Ok || $resolved->value === null) {
            return SemanticResult::failure($resolved->status);
        }
        $root = $resolved->value;

        $reader = new ResourceClassChainReader($workspace, $project->value);
        $walks = [];
        foreach ([self::LINKER_DEFAULT, self::LINKER_DECLARED] as $name) {
            if ($linker !== null && $linker !== $name) {
                continue;
            }
            $walks[$name] = (new LinkWalker(
                $workspace,
                $contextPath,
                $this->resourceQuery,
                $reader,
                $this->linkReader,
                $this->exitsReader,
                $name === self::LINKER_DECLARED,
            ))->walk($chain->links, $root, $verb);
        }

        $provenance = [Provenance::derived()];
        foreach ($reader->files() as $file) {
            $provenance[] = Provenance::savedFile($file);
        }

        return SemanticResult::ok(
            ResourceLinkChain::followed(
                $uri,
                $this->rootData($workspace, $root, $verb),
                array_map(static fn (ChainLink $link): array => $link->toArray(), $chain->links),
                $walks,
                count($walks) === 2
                    ? $this->divergesAt($walks[self::LINKER_DEFAULT], $walks[self::LINKER_DECLARED])
                    : null,
            ),
            $provenance,
        );
    }

    /** @return array<string,mixed> */
    private function rootData(WorkspaceContext $workspace, ResourceResolution $root, string $verb): array
    {
        return [
            'uri' => $root->uri->uri(),
            'file' => $workspace->accessPolicy()->inspectExisting($root->file)->value?->relative,
            'method' => 'on' . ucfirst($verb),
        ];
    }

    /**
     * default と declared で、次の rel を読む場所か状態が違う最初のホップ。ルートの応答が違うなら -1。
     * 要求するメソッド (GET か宣言されたメソッドか) の違いだけでは、分かれたとは数えない。
     *
     * @param array{root: array<string,mixed>, hops: list<array<string,mixed>>, end: array<string,mixed>} $default
     * @param array{root: array<string,mixed>, hops: list<array<string,mixed>>, end: array<string,mixed>} $declared
     */
    private function divergesAt(array $default, array $declared): ?int
    {
        if ($this->place($default['root']) !== $this->place($declared['root'])) {
            return -1;
        }
        foreach ($default['hops'] as $index => $hop) {
            if ($this->place($hop) !== $this->place($declared['hops'][$index] ?? [])) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $hop
     * @return array<string,mixed>
     */
    private function place(array $hop): array
    {
        // 次の rel を読む場所。1つに決まっていればそれ、決まっていなければ候補すべて。
        $next = [];
        $places = isset($hop['next']) ? [$hop['next']] : ($hop['nextCandidates'] ?? []);
        foreach ($places as $place) {
            $next[] = [$place['uri'], $place['method']];
        }

        return [
            'status' => $hop['status'] ?? null,
            'to' => $hop['to']['uri'] ?? null,
            'next' => $next,
        ];
    }
}
