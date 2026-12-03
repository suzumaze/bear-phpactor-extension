<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Suzumaze\BearPhpactor\Semantic\Resource\ResourceQuery;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

/**
 * `#link=` の連鎖を、1つのリンカーの規則で、実行せずに1ホップずつたどる。
 *
 * default (BEAR\Resource\Linker):
 *   どのリンクも GET で要求する。次の rel は、最初のリンクではルートのリクエストのメソッド、
 *   self を1つたどったあとは get の on* メソッドの #[Link] から読む。new と crawl は今のリソースを変えない。
 *
 * declared (BEAR\Dev\DeclaredMethodLinker):
 *   各リンクを #[Link(method:)] が宣言したメソッドで要求する。ルートも self も new も、応答のあとに
 *   `located()` が働く: 303、または Location 付きの 201 なら、その Location (パス) を GET で1度だけ追い、
 *   次の rel はその GET の onGet から読む。追わなければ、要求したメソッドの on* から読む。
 *
 * 結果は応答にそのまま載せる形の配列。実行時にしか決まらない所は needs_runtime で止まる。
 *
 * @phpstan-type Lookup array{
 *     chain: ResourceClassChain,
 *     method: ?ChainMethod,
 *     links: list<DeclaredLink>,
 *     annotationsNotRead: bool
 * }
 */
final class LinkWalker
{
    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];
    private const NONE_DECLARES = 'none_declares_next_rel';
    /** #[ContextScheme] の既定値。相対パスの href は、これを前に付けた URI として要求される */
    private const CONTEXT_SCHEME = 'page://self';

    /** @var array<string,string|null> */
    private array $relative = [];

    /** @var array<string,Lookup> */
    private array $lookups = [];

    public function __construct(
        private WorkspaceContext $workspace,
        private ?string $contextPath,
        private ResourceQuery $resourceQuery,
        private ResourceClassChainReader $chains,
        private DeclaredLinkReader $linkReader,
        private LinkExitsReader $exitsReader,
        private bool $declared,
    ) {
    }

    /**
     * @param list<ChainLink> $links
     * @param string $method ルートのリクエストの HTTP メソッド (小文字)
     * @return array{root: array<string,mixed>, hops: list<array<string,mixed>>, end: array<string,mixed>}
     */
    public function walk(array $links, ResourceResolution $root, string $method): array
    {
        $rootPosition = new LinkPosition($root, $method);
        $rootLookup = $this->lookup($rootPosition);
        $rootData = [
            'request' => ['uri' => $root->uri->uri(), 'method' => strtoupper($method)],
            'status' => 'ok',
        ];
        $stopped = null;
        $current = null;
        $unmatched = [];
        $end = new LinkEnd();
        $hops = [];

        $problem = $this->methodProblem($rootPosition, $rootLookup);
        if ($problem !== null) {
            $rootData = [...$rootData, ...$problem];
            $stopped = ['index' => -1, 'status' => $rootData['status']];
        } else {
            $decision = $this->decide($rootPosition, $this->relevantNext($links, -1));
            $rootData = [...$rootData, ...$this->decisionData($decision), 'status' => $decision->status];
            $current = $decision->selected?->position;
            $end = $this->endOf($decision);
            $unmatched = $decision->inferred === self::NONE_DECLARES ? $decision->candidates : [];
            if ($decision->status !== LinkDecision::OK) {
                $stopped = ['index' => -1, 'status' => $decision->status];
            }
        }

        foreach ($links as $index => $link) {
            if ($stopped === null && $current === null && $unmatched !== []) {
                // どの候補にも次の rel が無いと分かっている。
                $hops[] = $this->missingRelAmong($index, $link, $unmatched);
                $stopped = ['index' => $index, 'status' => 'missing_rel'];
                continue;
            }
            if ($stopped !== null || $current === null) {
                $hops[] = $this->notReached($index, $link);
                continue;
            }
            $step = $this->hop($index, $link, $current, $this->relevantNext($links, $index));
            $hops[] = $step->hop;
            if ($step->stop) {
                $stopped = ['index' => $index, 'status' => $step->hop['status']];
            } elseif ($step->end !== null) {
                $current = $step->current;
                $end = $step->end;
                $unmatched = $step->unmatched;
            }
        }

        return ['root' => $rootData, 'hops' => $hops, 'end' => $this->endData($stopped, $current, $end)];
    }

    /**
     * @param array{index:int,status:mixed}|null $stopped
     * @return array<string,mixed>
     */
    private function endData(?array $stopped, ?LinkPosition $current, LinkEnd $end): array
    {
        if ($stopped !== null) {
            return [
                'status' => 'stopped',
                'stoppedAt' => $stopped['index'],
                'reason' => $stopped['status'],
                'candidates' => [],
                'unresolved' => [],
                'opaque' => [],
            ];
        }
        $candidates = $end->candidates;
        if ($candidates === [] && $current !== null) {
            $candidates = [$this->nextData(new LinkCandidate($current, null))];
        }
        $settled = count($candidates) === 1 && $end->unresolved === [] && $end->opaque === []
            && !($candidates[0]['mayRedirectAgain'] ?? false);

        return [
            'status' => $settled ? 'ok' : 'ambiguous',
            'stoppedAt' => null,
            'reason' => null,
            'candidates' => $candidates,
            'unresolved' => $end->unresolved,
            'opaque' => $end->opaque,
        ];
    }

    /**
     * 1つのリンクを要求して、次の rel の読み取り先を決める。
     *
     * @param ChainLink|null $next この後に読む self / new のリンク (crawl は読み取り先に影響しないので数えない)
     */
    private function hop(int $index, ChainLink $link, LinkPosition $from, ?ChainLink $next): LinkStep
    {
        $fromLookup = $this->lookup($from);
        $hop = [
            'index' => $index,
            'type' => $link->type,
            'rel' => $link->rel,
            'query' => $link->query,
            'templateQuery' => $link->templateQuery,
            'from' => $this->site($from),
            'status' => 'ok',
        ];
        $problem = $this->methodProblem($from, $fromLookup);
        if ($problem !== null) {
            return new LinkStep([...$hop, ...$problem], true);
        }

        if ($link->type === ChainLink::CRAWL) {
            // 上流は crawl の名前を #[Link(crawl:)] と突き合わせる。1つも無ければ何もしない (エラーにならない)。
            $matching = array_values(array_filter(
                $fromLookup['links'],
                static fn (DeclaredLink $declared): bool => $declared->crawl === $link->rel,
            ));

            return new LinkStep([
                ...$hop,
                'status' => 'not_followed',
                'detail' => 'A crawl link reads every matching #[Link(crawl:)] at run time, from the response body.',
                'matchingLinks' => array_map($this->linkData(...), $matching),
                'next' => $this->nextData(new LinkCandidate($from, null)),
            ]);
        }

        $declaredLink = null;
        $unreadable = false;
        foreach ($fromLookup['links'] as $candidate) {
            if ($candidate->rel === $link->rel) {
                $declaredLink = $candidate;
                break;
            }
            $unreadable = $unreadable || $candidate->rel === null;
        }
        if ($declaredLink === null) {
            $notFound = $this->relNotFound($from, $link, $fromLookup, $unreadable);

            return new LinkStep([...$hop, ...$notFound], true);
        }

        $hop['link'] = [
            ...$this->linkData($declaredLink),
            'hrefVariables' => $this->hrefVariables($declaredLink, $link),
        ];
        $problem = $this->requestProblem($declaredLink);
        if ($problem !== null) {
            return new LinkStep([...$hop, ...$problem], true);
        }
        $requestMethod = $this->declared ? (string) $declaredLink->method : 'get';
        $href = (string) $declaredLink->href;
        if ($this->relativePath($href)) {
            // 宣言どおりのリンカーは、相対パスの前に #[ContextScheme] (既定は page://self) を付けて要求する。
            $href = self::CONTEXT_SCHEME . $href;
            $hop['link']['contextSchemeAssumed'] = self::CONTEXT_SCHEME;
        }
        $hop['request'] = ['uri' => $href, 'method' => strtoupper($requestMethod)];

        $target = $this->resourceQuery->resolveInWorkspace($this->workspace, $href, $this->contextPath);
        if ($target->status !== SemanticStatus::Ok || $target->value === null) {
            return new LinkStep([
                ...$hop,
                'status' => 'unresolved_href',
                'detail' => sprintf(
                    'The href does not resolve to one resource class (%s).',
                    $target->status === SemanticStatus::NotFound ? 'no class for it' : $target->status->value,
                ),
            ], true);
        }
        $to = new LinkPosition($target->value, $requestMethod);
        $toLookup = $this->lookup($to);
        $hop['to'] = ['uri' => $target->value->uri->uri(), 'file' => $this->relativeFile($target->value->file)];
        $because = $this->declared ? null : 'the default linker requests every link with GET';
        $problem = $this->methodProblem($to, $toLookup, $because);
        if ($problem !== null) {
            return new LinkStep([...$hop, ...$problem], true);
        }

        $self = $link->type === ChainLink::SELF;
        $decision = $this->decide($to, $self ? $next : null);
        $hop = [...$hop, ...$this->decisionData($decision)];
        if (!$self) {
            // new: 今のリソースはそのまま。次の rel も今のリソースから読む。ただし応答が LinkException になることはある。
            unset($hop['inferred']);
            $fails = [LinkDecision::REDIRECT_WITHOUT_LOCATION, LinkDecision::REDIRECTS_AGAIN];
            if (in_array($decision->status, $fails, true)) {
                return new LinkStep([...$hop, 'status' => $decision->status], true);
            }
            $stay = $this->nextData(new LinkCandidate($from, null));

            return new LinkStep([...$hop, 'next' => $stay, 'nextCandidates' => [$stay]]);
        }
        $hop['status'] = $decision->status;
        if ($decision->status !== LinkDecision::OK) {
            return new LinkStep($hop, true);
        }

        return new LinkStep(
            $hop,
            false,
            $decision->selected?->position,
            $this->endOf($decision),
            $decision->inferred === self::NONE_DECLARES ? $decision->candidates : [],
        );
    }

    /**
     * 次に読む self / new のリンク。crawl は応答のボディに足すだけで、次の rel の読み取り先を変えず、
     * どの候補が正しいかの手がかりにもならないので飛ばす。
     *
     * @param list<ChainLink> $links
     */
    private function relevantNext(array $links, int $after): ?ChainLink
    {
        for ($i = $after + 1; $i < count($links); ++$i) {
            if ($links[$i]->type !== ChainLink::CRAWL) {
                return $links[$i];
            }
        }

        return null;
    }

    /**
     * どの候補にも次の rel が無いときの hop。候補はすべて決まっていて、読めない所が無い。
     *
     * @param list<LinkCandidate> $candidates
     * @return array<string,mixed>
     */
    private function missingRelAmong(int $index, ChainLink $link, array $candidates): array
    {
        $declared = [];
        $sites = [];
        foreach ($candidates as $candidate) {
            $rels = $this->declaredRels($this->lookup($candidate->position)['links']);
            $declared = [...$declared, ...array_diff($rels, $declared)];
            $sites[] = [...$this->site($candidate->position), 'via' => $candidate->via, 'declaredRels' => $rels];
        }

        return [
            'index' => $index,
            'type' => $link->type,
            'rel' => $link->rel,
            'query' => $link->query,
            'templateQuery' => $link->templateQuery,
            'from' => $sites[0] ?? null,
            'fromCandidates' => $sites,
            'status' => 'missing_rel',
            'declaredRels' => $declared,
            'detail' => sprintf(
                'None of the %d candidates declares a #[Link] with rel %s.',
                count($candidates),
                $link->rel,
            ),
        ];
    }

    /**
     * rel が見つからないときの hop の状態。
     *
     * @param Lookup $lookup
     * @return array<string,mixed>
     */
    private function relNotFound(LinkPosition $from, ChainLink $link, array $lookup, bool $unreadable): array
    {
        if ($lookup['annotationsNotRead']) {
            return [
                'status' => 'needs_runtime',
                'annotationsNotRead' => true,
                'detail' => sprintf(
                    'The docblock of %s has an @Link annotation, which is not read; the rel may come from it.',
                    $from->methodName(),
                ),
            ];
        }
        if ($unreadable) {
            return [
                'status' => 'needs_runtime',
                'detail' => sprintf('A #[Link] of %s has a rel that is not a string literal.', $from->methodName()),
            ];
        }

        return [
            'status' => 'missing_rel',
            'declaredRels' => $this->declaredRels($lookup['links']),
            'detail' => sprintf('%s declares no #[Link] with rel %s.', $from->methodName(), $link->rel),
        ];
    }

    /**
     * リンクの宣言からは要求を作れないとき、その hop の状態。
     *
     * @return array<string,mixed>|null
     */
    private function requestProblem(DeclaredLink $link): ?array
    {
        if ($this->declared) {
            if ($link->method === null) {
                return [
                    'status' => 'needs_runtime',
                    'detail' => sprintf(
                        'The method of the #[Link] is not a string literal: %s',
                        $link->methodExpression,
                    ),
                ];
            }
            if (!in_array($link->method, self::VERBS, true)) {
                return [
                    'status' => 'no_method',
                    'detail' => sprintf(
                        "The #[Link] declares the method '%s', which a resource does not take.",
                        $link->method,
                    ),
                ];
            }
        }
        if ($link->href === null) {
            return [
                'status' => 'unresolved_href',
                'reason' => 'not_literal',
                'detail' => sprintf(
                    'The href of the #[Link] is not a string literal: %s',
                    $link->hrefExpression ?? '(none)',
                ),
            ];
        }
        if ($link->href === '') {
            return ['status' => 'unresolved_href', 'reason' => 'no_href', 'detail' => 'The #[Link] has no href.'];
        }
        if ($link->hrefPathIsDynamic()) {
            return [
                'status' => 'unresolved_href',
                'reason' => 'template_in_path',
                'detail' => 'The href of the #[Link] has a template in its path.',
            ];
        }
        if (!$this->declared && $this->relativePath($link->href)) {
            // 既定のリンカーは、展開前の相対 href をそのまま new Uri() に渡し、UriException になる。
            return [
                'status' => 'unresolved_href',
                'reason' => 'relative_href',
                'detail' => 'A relative href makes BEAR\\Resource\\Linker throw UriException; '
                    . 'only DeclaredMethodLinker prepends the #[ContextScheme].',
            ];
        }

        return null;
    }

    /**
     * リクエストの応答のあと、次の rel をどこで読むか。
     *
     * 「必ずこのリソースから」と言えるのは、応答に影響する書き込みをすべて読めているときだけ。
     * 読み切れなければ、応答したリソース (stay) と Location の先を並べて、次の rel を宣言する候補が
     * ちょうど1つで読めない所が無ければそれを推測し、そうでなければ needs_runtime にする。
     */
    private function decide(LinkPosition $target, ?ChainLink $next): LinkDecision
    {
        if (!$this->declared) {
            $only = new LinkCandidate($target, null);

            return new LinkDecision(LinkDecision::OK, [$only], [], null, $only);
        }

        $lookup = $this->lookup($target);
        $exits = $lookup['method'] === null
            ? new MethodExits([], [])
            : $this->exitsReader->read($lookup['chain'], $lookup['method']);
        if ($exits->redirectWithoutLocation !== null) {
            $without = $exits->redirectWithoutLocation;

            return new LinkDecision(
                LinkDecision::REDIRECT_WITHOUT_LOCATION,
                [],
                [],
                $exits,
                null,
                null,
                sprintf(
                    '%s answers 303 (%s:%d) and no Location is ever written; LocationFollower throws LinkException.',
                    $target->resource->uri->uri(),
                    $without['file'],
                    $without['line'],
                ),
            );
        }

        $candidates = [];
        $unresolved = [];
        foreach ($exits->redirects as $exit) {
            if ($exit->path === null) {
                $unresolved[] = new UnresolvedExit($exit, $exit->reason);
                continue;
            }
            $located = $this->located($target, $exit->path);
            if ($located->status !== SemanticStatus::Ok || $located->value === null) {
                $unresolved[] = new UnresolvedExit($exit, 'target_' . $located->status->value);
                continue;
            }
            $position = new LinkPosition($located->value, 'get');
            $locatedLookup = $this->lookup($position);
            if ($locatedLookup['method'] === null && !$locatedLookup['chain']->incomplete()) {
                // その GET は MethodNotAllowed になる。行き先として読み続けない。
                $unresolved[] = new UnresolvedExit($exit, 'target_no_method');
                continue;
            }
            $candidates[] = new LinkCandidate(
                $position,
                LinkCandidate::LOCATION,
                $exit,
                $this->redirectsAgain($position) !== null,
            );
        }

        // リダイレクトせずにそのまま答える道もあるなら、stay も候補にする: 出口が無い、必ず通る出口が無い
        // (条件つき、コードが 303 / 201 と言い切れない)、読み切れない呼び出しや書き込みがある。
        $definite = false;
        $unreadable = false;
        foreach ($exits->redirects as $exit) {
            $definite = $definite || $exit->definite();
            $unreadable = $unreadable || $exit->unreadable();
        }
        if (!$definite || $unreadable || $exits->opaque !== []) {
            $candidates[] = new LinkCandidate($target, LinkCandidate::STAY);
        }
        // 読み切れない呼び出しの引数にあるパスは、Location になるかもしれない手がかり。確かではないので
        // opaque_path の候補として並べるだけで、次の rel を読む場所には選ばない。
        foreach ($exits->opaque as $call) {
            foreach ($call->paths as $path) {
                $located = $this->located($target, $path);
                if ($located->status === SemanticStatus::Ok && $located->value !== null) {
                    $candidates[] = new LinkCandidate(
                        new LinkPosition($located->value, 'get'),
                        LinkCandidate::OPAQUE_PATH,
                    );
                }
            }
        }
        $candidates = $this->unique($candidates);
        // Location の先の GET が条件つきでさらにリダイレクトするなら、LinkException になるかどうかは読めない。
        // コードと Location が別の関数に書かれ、組になるか読み切れない出口も、確かな推測の材料にしない。
        $unpaired = false;
        foreach ($exits->redirects as $exit) {
            $unpaired = $unpaired || $exit->conditionalBecause === 'split_writes';
        }
        $uncertain = $unresolved !== [] || $exits->opaque !== [] || $unpaired || $this->anyRedirectAgain($candidates);

        if ($unresolved === [] && $exits->opaque === [] && $candidates !== [] && $this->allRedirectAgain($candidates)) {
            return new LinkDecision(
                LinkDecision::REDIRECTS_AGAIN,
                $candidates,
                [],
                $exits,
                null,
                null,
                sprintf(
                    'The Location of %s is answered with another redirect; a link follows one Location '
                    . '(LinkException).',
                    $target->resource->uri->uri(),
                ),
            );
        }
        if (count($candidates) === 1 && !$uncertain) {
            return new LinkDecision(LinkDecision::OK, $candidates, [], $exits, $candidates[0]);
        }
        if ($next === null) {
            // 最後のリンク: 候補をすべて終点として返す。
            return new LinkDecision(LinkDecision::OK, $candidates, $unresolved, $exits, null);
        }

        $declares = array_map(
            fn (LinkCandidate $candidate): ?bool => $this->declaresRel($candidate->position, $next),
            $candidates,
        );
        $matching = array_keys(array_filter($declares, static fn (?bool $declared): bool => $declared === true));
        $known = !in_array(null, $declares, true);
        if (!$uncertain && $known && count($matching) === 1) {
            return new LinkDecision(LinkDecision::OK, $candidates, [], $exits, $candidates[$matching[0]], 'next_rel');
        }
        if (!$uncertain && $known && $matching === [] && $candidates !== []) {
            // どの候補も次の rel を宣言していない。次のホップは、どの候補から読んでも missing_rel になる。
            return new LinkDecision(LinkDecision::OK, $candidates, [], $exits, null, self::NONE_DECLARES);
        }

        return new LinkDecision(
            LinkDecision::NEEDS_RUNTIME,
            $candidates,
            $unresolved,
            $exits,
            null,
            null,
            $exits->opaque !== []
                ? 'A call that receives $this or the code decides the response (see exits.opaque), '
                    . 'so the next rel cannot be read statically.'
                : 'The next rel is read from a resource that depends on the response at run time.',
        );
    }

    /** @param list<LinkCandidate> $candidates */
    private function anyRedirectAgain(array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if ($candidate->mayRedirectAgain) {
                return true;
            }
        }

        return false;
    }

    /**
     * 候補がすべて Location の先で、どれも GET が必ずリダイレクトする (上流は LinkException にする)。
     *
     * @param list<LinkCandidate> $candidates
     */
    private function allRedirectAgain(array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            $again = $this->redirectsAgain($candidate->position);
            if ($candidate->via !== LinkCandidate::LOCATION || $again !== 'certain') {
                return false;
            }
        }

        return true;
    }

    /**
     * Location を GET で追った先が、さらにリダイレクトするか。必ず (certain)、かもしれない (possible)、しない (null)。
     *
     * @return 'certain'|'possible'|null
     */
    private function redirectsAgain(LinkPosition $position): ?string
    {
        $lookup = $this->lookup($position);
        $method = $lookup['method'];
        if ($method === null) {
            return null;
        }
        if ($method->shadowable) {
            return 'possible';
        }
        $exits = $this->exitsReader->read($lookup['chain'], $method);
        if ($exits->certainRedirect()) {
            return 'certain';
        }

        return $exits->redirects !== [] || $exits->opaque !== [] ? 'possible' : null;
    }

    /**
     * 応答したリソースと同じスキームとホストの、Location のパスが指すリソース。
     *
     * @return \Suzumaze\BearPhpactor\Semantic\Result\SemanticResult<ResourceResolution|null>
     */
    private function located(LinkPosition $target, string $path)
    {
        $uri = sprintf('%s://%s%s', $target->resource->uri->scheme(), $target->resource->uri->host(), $path);

        return $this->resourceQuery->resolveInWorkspace($this->workspace, $uri, $this->contextPath);
    }

    /**
     * @param list<LinkCandidate> $candidates
     * @return list<LinkCandidate>
     */
    private function unique(array $candidates): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate->position->key()] ??= $candidate;
        }

        return array_values($unique);
    }

    /**
     * 候補のメソッドが、次のリンクの rel を宣言しているか。読み切れないときは null。
     */
    private function declaresRel(LinkPosition $position, ChainLink $link): ?bool
    {
        $lookup = $this->lookup($position);
        $method = $lookup['method'];
        if ($method === null) {
            return $lookup['chain']->incomplete() ? null : false;
        }
        $unreadable = $method->shadowable || $lookup['annotationsNotRead'];
        foreach ($lookup['links'] as $declared) {
            if ($declared->rel === null) {
                $unreadable = true;
            }
            if ($link->type === ChainLink::CRAWL ? $declared->crawl === $link->rel : $declared->rel === $link->rel) {
                return true;
            }
        }

        return $unreadable ? null : false;
    }

    private function endOf(LinkDecision $decision): LinkEnd
    {
        $candidates = array_map(
            $this->nextData(...),
            $decision->selected !== null ? [$decision->selected] : $decision->candidates,
        );

        return new LinkEnd(
            $candidates,
            array_map(
                static fn (UnresolvedExit $item): array => [
                    'expression' => $item->exit->expression,
                    'reason' => $item->reason,
                    'file' => $item->exit->file,
                    'line' => $item->exit->line,
                ],
                $decision->unresolved,
            ),
            // 読み切れない呼び出し。1つに決まっているときは、すでに次の rel で絞り込んである。
            $decision->selected !== null || $decision->exits === null
                ? []
                : array_map($this->opaqueData(...), $decision->exits->opaque),
        );
    }

    /** @return array<string,mixed> */
    private function opaqueData(OpaqueCall $call): array
    {
        return [
            'call' => $call->call,
            'file' => $call->file,
            'line' => $call->line,
            ...($call->paths === [] ? [] : ['paths' => $call->paths]),
        ];
    }

    /** @return array<string,mixed> */
    private function decisionData(LinkDecision $decision): array
    {
        $data = [];
        if ($decision->exits !== null) {
            $data['exits'] = [
                'candidates' => [
                    ...$this->exitCandidates($decision, LinkCandidate::LOCATION),
                    ...array_map($this->unresolvedExitData(...), $decision->unresolved),
                    ...$this->exitCandidates($decision, LinkCandidate::STAY),
                ],
                'opaque' => array_map($this->opaqueData(...), $decision->exits->opaque),
                ...($decision->exits->errorCodes === [] ? [] : ['errorCodes' => $decision->exits->errorCodes]),
            ];
        }
        $data['next'] = $decision->selected === null ? null : $this->nextData($decision->selected);
        $data['nextCandidates'] = array_map($this->nextData(...), $decision->candidates);
        if ($decision->inferred !== null) {
            $data['inferred'] = $decision->inferred;
        }
        if ($decision->detail !== null) {
            $data['detail'] = $decision->detail;
        }

        return $data;
    }

    /**
     * 応答の出口として応答に載せる候補 (location か stay)。
     *
     * @return list<array<string,mixed>>
     */
    private function exitCandidates(LinkDecision $decision, string $via): array
    {
        $items = [];
        foreach ($decision->candidates as $candidate) {
            if ($candidate->via !== $via) {
                continue;
            }
            $exit = $candidate->exit;
            $items[] = [
                'via' => $via,
                'uri' => $candidate->position->resource->uri->uri(),
                'expression' => $exit?->expression,
                'file' => $exit?->file,
                'line' => $exit?->line,
                ...($exit?->codeUnknown === true ? ['codeUnknown' => true] : []),
                ...($exit?->conditional === true ? ['conditional' => true] : []),
                ...($exit?->conditionalBecause === null ? [] : ['conditionalBecause' => $exit->conditionalBecause]),
                // 追った先の GET が、さらにリダイレクトしうる (上流は LinkException にする)
                ...($exit !== null && $candidate->mayRedirectAgain ? ['redirectsAgain' => true] : []),
            ];
        }

        return $items;
    }

    /** @return array<string,mixed> */
    private function unresolvedExitData(UnresolvedExit $item): array
    {
        return [
            'via' => LinkCandidate::LOCATION,
            'uri' => null,
            'expression' => $item->exit->expression,
            'file' => $item->exit->file,
            'line' => $item->exit->line,
            'reason' => $item->reason,
            ...($item->exit->codeUnknown ? ['codeUnknown' => true] : []),
            ...($item->exit->conditional ? ['conditional' => true] : []),
            ...($item->exit->conditionalBecause === null
                ? []
                : ['conditionalBecause' => $item->exit->conditionalBecause]),
        ];
    }

    /** @return array<string,mixed> */
    private function nextData(LinkCandidate $candidate): array
    {
        return [
            'uri' => $candidate->position->resource->uri->uri(),
            'method' => $candidate->position->methodName(),
            ...($candidate->via === null ? [] : ['via' => $candidate->via]),
            ...($candidate->mayRedirectAgain ? ['mayRedirectAgain' => true] : []),
        ];
    }

    /**
     * 位置のメソッドを読めないときの hop の状態。無い (no_method)、無いと言い切れない (needs_runtime)、
     * トレイトが置き換えているかもしれない (needs_runtime)。問題が無ければ null。
     *
     * @param Lookup $lookup
     * @return array<string,mixed>|null
     */
    private function methodProblem(LinkPosition $position, array $lookup, ?string $because = null): ?array
    {
        $name = $position->methodName();
        $chain = $lookup['chain'];
        if ($lookup['method'] !== null) {
            if (!$lookup['method']->shadowable) {
                return null;
            }

            return [
                'status' => 'needs_runtime',
                'traitsNotRead' => true,
                'detail' => sprintf(
                    '%s is declared in %s, but a class between it and the resource uses traits, '
                    . 'and a trait method replaces an inherited one.',
                    $name,
                    $lookup['method']->class->relative,
                ),
            ];
        }
        if ($chain->incomplete()) {
            return [
                'status' => 'needs_runtime',
                'detail' => sprintf(
                    '%s is not declared in the classes read, and %s.',
                    $name,
                    $chain->usesTraits() ? 'the class uses traits' : 'a parent class could not be read',
                ),
                ...($chain->usesTraits() ? ['traitsNotRead' => true] : []),
                ...($chain->parentNotRead ? ['parentNotRead' => true] : []),
            ];
        }

        return [
            'status' => 'no_method',
            'detail' => sprintf(
                '%s has no %s%s.',
                $position->resource->uri->uri(),
                $name,
                $because === null ? '' : ' (' . $because . ')',
            ),
        ];
    }

    /** @return array<string,mixed> */
    private function notReached(int $index, ChainLink $link): array
    {
        return [
            'index' => $index,
            'type' => $link->type,
            'rel' => $link->rel,
            'query' => $link->query,
            'templateQuery' => $link->templateQuery,
            'status' => 'not_reached',
        ];
    }

    /**
     * @param list<DeclaredLink> $links
     * @return list<string>
     */
    private function declaredRels(array $links): array
    {
        $rels = [];
        foreach ($links as $link) {
            if ($link->rel !== null && $link->rel !== '' && !in_array($link->rel, $rels, true)) {
                $rels[] = $link->rel;
            }
        }

        return $rels;
    }

    /** @return array<string,mixed> */
    private function linkData(DeclaredLink $link): array
    {
        return [
            'rel' => $link->rel,
            'file' => $link->file,
            'line' => $link->line,
            'href' => $link->href ?? $link->hrefExpression,
            'method' => $link->method === null ? $link->methodExpression : strtoupper($link->method),
            ...($link->crawl === null ? [] : ['crawl' => $link->crawl]),
        ];
    }

    /**
     * href の変数が、どこから埋まるか。query はリンクのリテラルのクエリ、templateQuery はリンクの
     * `{?name}`、body は今のレスポンスの body (実行時に決まる。ここでは確かめられない)。
     *
     * @return list<array{name:string,source:string}>
     */
    private function hrefVariables(DeclaredLink $declared, ChainLink $link): array
    {
        return array_map(
            static fn (string $name): array => [
                'name' => $name,
                'source' => array_key_exists($name, $link->query)
                    ? 'query'
                    : (in_array($name, $link->templateQuery, true) ? 'templateQuery' : 'body'),
            ],
            $declared->hrefVariables(),
        );
    }

    /** `/path` だけの href か (スキームもホストも無い) */
    private function relativePath(string $href): bool
    {
        return preg_match('#\A/(?!/)#', $href) === 1;
    }

    /** @return array<string,mixed> */
    private function site(LinkPosition $position): array
    {
        $lookup = $this->lookup($position);

        return [
            'uri' => $position->resource->uri->uri(),
            'method' => $position->methodName(),
            'file' => $this->relativeFile($position->resource->file),
            'declaredIn' => $lookup['method']?->class->relative,
        ];
    }

    /**
     * @return Lookup
     */
    private function lookup(LinkPosition $position): array
    {
        $key = $position->key();
        if (isset($this->lookups[$key])) {
            return $this->lookups[$key];
        }
        $chain = $this->chains->chain($position->resource);
        $method = $chain->method($position->methodName());

        return $this->lookups[$key] = [
            'chain' => $chain,
            'method' => $method,
            'links' => $method === null ? [] : $this->linkReader->read($method),
            'annotationsNotRead' => $method !== null && $this->linkReader->annotationsNotRead($method),
        ];
    }

    private function relativeFile(string $absolute): ?string
    {
        if (!array_key_exists($absolute, $this->relative)) {
            $this->relative[$absolute] = $this->workspace->accessPolicy()->inspectExisting($absolute)->value?->relative;
        }

        return $this->relative[$absolute];
    }
}
