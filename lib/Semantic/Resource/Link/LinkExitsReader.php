<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\ArrayElement;
use Microsoft\PhpParser\Node\CaseStatementNode;
use Microsoft\PhpParser\Node\CatchClause;
use Microsoft\PhpParser\Node\DefaultStatementNode;
use Microsoft\PhpParser\Node\DelimitedList;
use Microsoft\PhpParser\Node\ElseClauseNode;
use Microsoft\PhpParser\Node\ElseIfClauseNode;
use Microsoft\PhpParser\Node\Expression\AnonymousFunctionCreationExpression;
use Microsoft\PhpParser\Node\Expression\ArgumentExpression;
use Microsoft\PhpParser\Node\Expression\ArrayCreationExpression;
use Microsoft\PhpParser\Node\Expression\ArrowFunctionCreationExpression;
use Microsoft\PhpParser\Node\Expression\AssignmentExpression;
use Microsoft\PhpParser\Node\Expression\BinaryExpression;
use Microsoft\PhpParser\Node\Expression\CallExpression;
use Microsoft\PhpParser\Node\Expression\ExitIntrinsicExpression;
use Microsoft\PhpParser\Node\Expression\MatchExpression;
use Microsoft\PhpParser\Node\Expression\MemberAccessExpression;
use Microsoft\PhpParser\Node\Expression\ObjectCreationExpression;
use Microsoft\PhpParser\Node\Expression\ParenthesizedExpression;
use Microsoft\PhpParser\Node\Expression\ScopedPropertyAccessExpression;
use Microsoft\PhpParser\Node\Expression\SubscriptExpression;
use Microsoft\PhpParser\Node\Expression\TernaryExpression;
use Microsoft\PhpParser\Node\Expression\ThrowExpression;
use Microsoft\PhpParser\Node\Expression\Variable;
use Microsoft\PhpParser\Node\NumericLiteral;
use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\Node\Statement\CompoundStatementNode;
use Microsoft\PhpParser\Node\Statement\DoStatement;
use Microsoft\PhpParser\Node\Statement\ForeachStatement;
use Microsoft\PhpParser\Node\Statement\ForStatement;
use Microsoft\PhpParser\Node\Statement\IfStatementNode;
use Microsoft\PhpParser\Node\Statement\ReturnStatement;
use Microsoft\PhpParser\Node\Statement\SwitchStatementNode;
use Microsoft\PhpParser\Node\Statement\TryStatement;
use Microsoft\PhpParser\Node\Statement\UnsetStatement;
use Microsoft\PhpParser\Node\Statement\WhileStatement;
use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\TokenKind;
use Suzumaze\BearPhpactor\Semantic\Di\Composition\ParserNodes;
use WeakMap;

/**
 * リソースメソッドが応答を別のリソースへ送るか (303 か、Location 付きの 201) を、実行せずに読む。
 *
 * BEAR\Dev\DeclaredMethodLinker は、応答が 303 か Location 付きの 201 なら、その Location を
 * GET で1度だけ追う。ここでは、メソッドと、そこから `$this->name()` / `self::` / `static::` / `parent::` で呼ぶ
 * 同じクラス (と親) のメソッド (深さ4まで。以下「呼び出しの網」) を読み、次を集める。
 *
 * - `$this->code = 式` と、`$this->headers['Location'] = 式` (大文字小文字を問わない、`X::LOCATION` 定数、
 *   `$this->headers = ['Location' => 式]` も)。コードと Location は、呼び出しの網の全体で対にする。
 * - 読めない `$this->headers` への書き込み (キーが変数、配列を作る式を代入しない、unset、参照など)。
 *   Location になるかもしれないので「読めない書き込み」として残す。
 * - `$this` やコード (`$this->code`、`$this->headers`) を引数に受け取る、ほかの呼び出し。
 *   中で何が書かれるか読めないので opaque として呼び出しのテキストと行を残す。
 *
 * 出口が「必ず通る」と言えるのは、コードと Location が同じ関数の最上位の文で、前にその関数 (と呼び出し元) の
 * 最上位の文で return / throw / exit しうるものが無く、try や条件の中でもなく、呼び出しの網に他の書き込みが
 * 無いときだけ。それ以外は条件つき (stay も候補になる)。
 */
final class LinkExitsReader
{
    private const MAX_DEPTH = 4;
    /** 最上位の文だけをたどる経路の展開数の上限。超えたらたどり切れないとして条件つきにする */
    private const SPINE_BUDGET = 5000;
    private const MAX_EXPRESSION_LENGTH = 200;
    /** BEAR\Resource\Code の 4xx / 5xx */
    private const ERROR_CONSTANTS = [
        'BAD_REQUEST' => 400,
        'UNAUTHORIZED' => 401,
        'FORBIDDEN' => 403,
        'NOT_FOUND' => 404,
        'ERROR' => 500,
        'SERVICE_UNAVAILABLE' => 503,
    ];

    /** @var WeakMap<ResourceClassChain, array<string,MethodExits>> */
    private WeakMap $reads;

    /** @var WeakMap<ResourceClassChain, array<string,array<string,mixed>>> */
    private WeakMap $summaries;

    public function __construct()
    {
        $this->reads = new WeakMap();
        $this->summaries = new WeakMap();
    }

    public function read(ResourceClassChain $chain, ChainMethod $method): MethodExits
    {
        $key = $this->key($method);
        $reads = $this->reads[$chain] ?? [];
        if (isset($reads[$key])) {
            return $reads[$key];
        }
        $exits = $this->analyze($chain, $method);
        $reads[$key] = $exits;
        $this->reads[$chain] = $reads;

        return $exits;
    }

    private function key(ChainMethod $method): string
    {
        return $method->class->file . '::' . strtolower($method->node->getName());
    }

    // ---------------------------------------------------------------------------------------------
    // 呼び出しの網 (到達できる関数) の集計
    // ---------------------------------------------------------------------------------------------

    private function analyze(ResourceClassChain $chain, ChainMethod $entry): MethodExits
    {
        $summary = $this->summary($chain, $entry);

        // 深さ4までに到達できる関数をすべて集める (同じ関数は1度だけ)。
        $functions = [$summary['key'] => $summary];
        $queue = [[$summary, 0]];
        $opaque = [];
        while ($queue !== []) {
            [$function, $depth] = array_shift($queue);
            foreach ($function['statements'] as $statement) {
                foreach ($statement['events'] as $event) {
                    if ($event['type'] === 'opaque') {
                        $this->addOpaque($opaque, $event['opaque']);
                    } elseif ($event['type'] === 'call') {
                        $helper = $this->summary($chain, $event['helper']);
                        if ($depth >= self::MAX_DEPTH) {
                            $this->addOpaque($opaque, $event['fallback']);
                        } elseif (!isset($functions[$helper['key']])) {
                            $functions[$helper['key']] = $helper;
                            $queue[] = [$helper, $depth + 1];
                        }
                    }
                }
            }
        }

        $codes = [];
        $locations = [];
        $unknown = [];
        $replaces = [];
        foreach ($functions as $function) {
            foreach ($function['statements'] as $statement) {
                foreach ($statement['events'] as $event) {
                    match ($event['type']) {
                        'code' => $codes[] = $event,
                        'location' => $locations[] = $event,
                        'unknown' => $unknown[] = $event,
                        'replace' => $replaces[] = $event,
                        default => null,
                    };
                }
            }
        }
        // Location がどこかで書かれるなら、Location の無い配列で headers を置き換える書き込みが、それを消しうる。
        if ($locations !== []) {
            array_push($unknown, ...$replaces);
        }

        $spine = $this->spine($summary, $chain);
        $errorCodes = [];
        foreach ($codes as $code) {
            foreach ($code['errors'] as $error) {
                $errorCodes[] = [
                    'code' => $error,
                    'expression' => $code['expression'],
                    'file' => $code['file'],
                    'line' => $code['line'],
                ];
            }
        }

        $redirects = [];
        $mayRedirect = false;
        foreach ($codes as $code) {
            $mayRedirect = $mayRedirect || $this->mayRedirect($code['kinds']);
        }
        $withoutLocation = null;
        if ($mayRedirect) {
            $redirects = $this->exits($codes, $locations, $unknown, $spine);
            $withoutLocation = $this->withoutLocation($codes, $locations, $unknown, $opaque, $spine, $redirects);
        }

        return new MethodExits($redirects, array_values($opaque), $errorCodes, $withoutLocation);
    }

    /**
     * @param list<array<string,mixed>> $codes
     * @param list<array<string,mixed>> $locations
     * @param list<array<string,mixed>> $unknown
     * @param array{events: array<int,array<string,mixed>>, complete: bool} $spine
     * @return list<ExitLocation>
     */
    private function exits(array $codes, array $locations, array $unknown, array $spine): array
    {
        $onSpine = $spine['events'];
        $definite = false;
        foreach ($codes as $code) {
            $definite = $definite || $this->definiteRedirect($code['kinds']);
        }
        // 「きれい」: 書き込みがすべて最上位の文で、読めない書き込みも無い。最後に書かれた値だけが効く。
        $clean = $spine['complete'] && $unknown === [];
        foreach ([...$codes, ...$locations] as $event) {
            $clean = $clean && isset($onSpine[$event['id']]);
        }
        $finalCode = null;
        $finalLocation = null;
        if ($clean) {
            foreach ($codes as $code) {
                if ($finalCode === null || $this->seq($onSpine, $code) > $this->seq($onSpine, $finalCode)) {
                    $finalCode = $code;
                }
            }
            foreach ($locations as $location) {
                if ($finalLocation === null || $this->seq($onSpine, $location) > $this->seq($onSpine, $finalLocation)) {
                    $finalLocation = $location;
                }
            }
        }

        if ($clean && $finalCode !== null && !$this->mayRedirect($finalCode['kinds'])) {
            // 最後に効くコードは、リダイレクトではない値。
            return [];
        }

        $redirects = [];
        foreach ($locations as $location) {
            if ($clean && $location !== $finalLocation) {
                continue;
            }
            $because = null;
            if ($clean) {
                $placed = $onSpine[$location['id']];
                $codePlaced = $finalCode === null ? null : $onSpine[$finalCode['id']];
                if ($finalCode === null || !$this->definiteRedirect($finalCode['kinds'])) {
                    $because = 'unreadable_code';
                } elseif ($placed['blocked'] || $codePlaced['blocked']) {
                    $because = 'earlier_exit';
                } elseif ($placed['instance'] !== $codePlaced['instance']) {
                    $because = 'split_writes';
                }
            } else {
                $because = $location['conditional'] ?? match (true) {
                    !isset($onSpine[$location['id']]) => 'branch',
                    $onSpine[$location['id']]['blocked'] => 'earlier_exit',
                    default => 'other_writes',
                };
            }
            foreach ($location['alternatives'] as $alternative) {
                $redirects[] = new ExitLocation(
                    $alternative['path'],
                    $alternative['expression'],
                    $alternative['reason'],
                    $location['file'],
                    $location['line'],
                    !$definite,
                    $because !== null,
                    $because,
                );
            }
        }
        foreach ($unknown as $write) {
            $redirects[] = new ExitLocation(
                null,
                $write['expression'],
                ExitLocation::UNREADABLE_WRITE,
                $write['file'],
                $write['line'],
                false,
                true,
                'unreadable_header_write',
            );
        }

        return $redirects;
    }

    /**
     * 303 なのに Location がどこにも書かれない (実行時は LinkException) を、確かなときだけ返す。
     * 確かでなければ、`redirect_without_location` の読めない出口として $redirects に足す。
     *
     * @param list<array<string,mixed>> $codes
     * @param list<array<string,mixed>> $locations
     * @param list<array<string,mixed>> $unknown
     * @param array<string,OpaqueCall> $opaque
     * @param array{events: array<int,array<string,mixed>>, complete: bool} $spine
     * @param list<ExitLocation> $redirects
     * @return array{expression:string,file:string,line:int}|null
     */
    private function withoutLocation(
        array $codes,
        array $locations,
        array $unknown,
        array $opaque,
        array $spine,
        array &$redirects,
    ): ?array {
        if ($locations !== [] || $unknown !== [] || $opaque !== []) {
            return null;
        }
        $seeOther = [];
        foreach ($codes as $code) {
            if (in_array('see_other', $code['kinds'], true)) {
                $seeOther[] = $code;
            }
        }
        if ($seeOther === []) {
            return null;
        }
        // 最後に効くコードが、最上位の文で、前に抜けうる文が無い 303 のとき
        $final = null;
        $clean = $spine['complete'];
        foreach ($codes as $code) {
            $clean = $clean && isset($spine['events'][$code['id']]);
            $later = $final === null || $this->seq($spine['events'], $code) > $this->seq($spine['events'], $final);
            if ($clean && $later) {
                $final = $code;
            }
        }
        if (
            $clean
            && $final !== null
            && $final['kinds'] === ['see_other']
            && !$spine['events'][$final['id']]['blocked']
        ) {
            return ['expression' => $final['expression'], 'file' => $final['file'], 'line' => $final['line']];
        }
        foreach ($seeOther as $code) {
            $redirects[] = new ExitLocation(
                null,
                $code['expression'],
                ExitLocation::REDIRECT_WITHOUT_LOCATION,
                $code['file'],
                $code['line'],
                false,
                true,
                'redirect_without_location',
            );
        }

        return null;
    }

    /**
     * 条件を通らず必ず実行される書き込み (最上位の文だけをたどった経路) を、実行順に並べる。
     *
     * 各イベントは seq (実行順)、instance (どの関数の呼び出しか)、blocked (前に return / throw / exit しうる文が
     * あるか) を持つ。経路をたどり切れなければ complete は false。
     *
     * @param array<string,mixed> $summary
     * @return array{events: array<int,array<string,mixed>>, complete: bool}
     */
    private function spine(array $summary, ResourceClassChain $chain): array
    {
        $state = [
            'events' => [],
            'seq' => 0,
            'instance' => 0,
            'blocked' => false,
            'budget' => self::SPINE_BUDGET,
            'complete' => true,
        ];
        $this->walkSpine($summary, $chain, 0, [$summary['key'] => true], $state);

        return ['events' => $state['events'], 'complete' => $state['complete']];
    }

    /**
     * @param array<string,mixed> $function
     * @param array<string,true> $stack
     * @param array<string,mixed> $state
     * @return bool 関数が throw / exit しうるか (呼び出し元の以後の文が実行されないかもしれない)
     */
    private function walkSpine(
        array $function,
        ResourceClassChain $chain,
        int $depth,
        array $stack,
        array &$state,
    ): bool {
        $instance = ++$state['instance'];
        $mayThrow = false;
        foreach ($function['statements'] as $statement) {
            foreach ($statement['events'] as $event) {
                if ($event['conditional'] !== null) {
                    continue;
                }
                if ($event['type'] === 'call') {
                    $helper = $this->summary($chain, $event['helper']);
                    if ($depth >= self::MAX_DEPTH || isset($stack[$helper['key']]) || --$state['budget'] < 0) {
                        $state['complete'] = false;
                        continue;
                    }
                    $saved = $state['blocked'];
                    $inner = [...$stack, $helper['key'] => true];
                    $throws = $this->walkSpine($helper, $chain, $depth + 1, $inner, $state);
                    $state['blocked'] = $saved || $throws;
                    $mayThrow = $mayThrow || $throws;
                } elseif (isset($event['id'])) {
                    $state['events'][$event['id']] = [
                        'seq' => ++$state['seq'],
                        'instance' => $instance,
                        'blocked' => $state['blocked'],
                    ];
                }
            }
            if (($statement['canReturn'] || $statement['canThrow']) && !$statement['isReturn']) {
                $state['blocked'] = true;
            }
            $mayThrow = $mayThrow || $statement['canThrow'];
        }

        return $mayThrow;
    }

    // ---------------------------------------------------------------------------------------------
    // 関数ごとの要約 (チェーンごとに1度だけ作る)
    // ---------------------------------------------------------------------------------------------

    /**
     * メソッド本体を、最上位の文ごとのイベント (コード / Location / 読めない書き込み / 呼び出し / opaque) にする。
     *
     * @return array<string,mixed>
     */
    private function summary(ResourceClassChain $chain, ChainMethod $method): array
    {
        $key = $this->key($method);
        $summaries = $this->summaries[$chain] ?? [];
        if (isset($summaries[$key])) {
            return $summaries[$key];
        }
        $summary = ['key' => $key, 'statements' => $this->statements($chain, $method)];
        $summaries[$key] = $summary;
        $this->summaries[$chain] = $summaries;

        return $summary;
    }

    /** @return list<array<string,mixed>> */
    private function statements(ResourceClassChain $chain, ChainMethod $method): array
    {
        $body = $method->node->compoundStatementOrSemicolon;
        if (!$body instanceof CompoundStatementNode) {
            return [];
        }
        $statements = [];
        foreach ($body->statements as $statement) {
            $events = [];
            $canReturn = false;
            $canThrow = false;
            foreach ($this->flatten($statement) as $node) {
                $conditional = $this->conditionKind($node, $body);
                $nested = $node !== $statement && !$this->insideClosure($node, $statement);
                if ($node instanceof ReturnStatement && $nested) {
                    $canReturn = true;
                }
                if (
                    ($node instanceof ThrowExpression || $node instanceof ExitIntrinsicExpression)
                    && !$this->insideClosure($node, $statement)
                ) {
                    $canThrow = true;
                }
                foreach ($this->events($chain, $method, $node, $conditional) as $event) {
                    $events[] = $event;
                }
            }
            $statements[] = [
                'events' => $events,
                'canReturn' => $canReturn,
                'canThrow' => $canThrow,
                'isReturn' => $statement instanceof ReturnStatement,
            ];
        }

        return $statements;
    }

    /**
     * @return list<Node> 文そのものと、その子孫 (ソースの順)
     */
    private function flatten(Node $statement): array
    {
        $nodes = [$statement];
        foreach ($statement->getDescendantNodes() as $node) {
            $nodes[] = $node;
        }

        return $nodes;
    }

    private int $nextId = 0;

    /**
     * 1つのノードが表すイベント。
     *
     * @return list<array<string,mixed>>
     */
    private function events(ResourceClassChain $chain, ChainMethod $method, Node $node, ?string $conditional): array
    {
        $class = $method->class;
        $base = ['conditional' => $conditional, 'file' => $class->relative, 'line' => $class->line($node)];

        if ($node instanceof AssignmentExpression) {
            return $this->assignment($node, $class, $base);
        }
        if ($node instanceof BinaryExpression) {
            return $this->compoundAssignment($node, $class, $base);
        }
        if ($node instanceof UnsetStatement) {
            foreach (ParserNodes::elements($node->expressions) as $target) {
                if ($this->isHeadersTarget($target, $class)) {
                    return [$this->unknownEvent($base, 'unset', $this->text($node))];
                }
            }

            return [];
        }
        if ($node instanceof CallExpression) {
            return $this->call($chain, $method, $node, $base);
        }
        if ($node instanceof ObjectCreationExpression && $this->leaks($node->argumentExpressionList, $class)) {
            return [[...$base, 'type' => 'opaque', 'opaque' => $this->opaqueCall($node, $class)]];
        }

        return [];
    }

    /**
     * @param array<string,mixed> $base
     * @return list<array<string,mixed>>
     */
    private function assignment(AssignmentExpression $node, ChainClass $class, array $base): array
    {
        $left = $node->leftOperand;
        $plain = $node->operator->kind === TokenKind::EqualsToken;

        // `$h = &$this->headers;` のような参照は、以後の書き込みを読めない
        if (
            ParserNodes::text($node->byRef, $class->source) !== null
            && (
                $this->isHeadersTarget($node->rightOperand, $class)
                || $this->isThisMember($node->rightOperand, 'code', $class)
            )
        ) {
            return [$this->unknownEvent($base, 'reference', $this->text($node))];
        }

        if ($this->isThisMember($left, 'code', $class)) {
            $kinds = $plain ? $this->codeKinds($node->rightOperand, $class) : ['unknown'];

            return [[
                ...$base,
                'id' => ++$this->nextId,
                'type' => 'code',
                'kinds' => $kinds,
                'errors' => $plain ? $this->errorCodes($node->rightOperand, $class) : [],
                'expression' => $this->text($node->rightOperand),
            ]];
        }
        if ($left instanceof SubscriptExpression && $this->isThisMember($left->postfixExpression, 'headers', $class)) {
            if (!$plain) {
                return [$this->unknownEvent($base, 'compound_assignment', $this->text($node))];
            }
            $key = $this->headerKey($left->accessExpression, $class);
            if ($key === 'location') {
                return [$this->locationEvent($base, $node->rightOperand, $class)];
            }
            if ($key === 'unknown') {
                return [$this->unknownEvent($base, 'non_literal_key', $this->text($node))];
            }

            return [];
        }
        if ($this->isThisMember($left, 'headers', $class)) {
            return $this->headersAssignment($node, $class, $base, $plain);
        }

        return [];
    }

    /**
     * `.=` `+=` `??=` などの複合代入。パーサは AssignmentExpression ではなく BinaryExpression にする。
     * 書かれる値は読めない。
     *
     * @param array<string,mixed> $base
     * @return list<array<string,mixed>>
     */
    private function compoundAssignment(BinaryExpression $node, ChainClass $class, array $base): array
    {
        $operator = $node->operator->getText($class->source);
        if (preg_match('/\A(?:\*\*|<<|>>|\?\?|[.+\-*\/%&|^])=\z/', $operator) !== 1) {
            return [];
        }
        if ($this->isThisMember($node->leftOperand, 'code', $class)) {
            return [[
                ...$base,
                'id' => ++$this->nextId,
                'type' => 'code',
                'kinds' => ['unknown'],
                'errors' => [],
                'expression' => $this->text($node->rightOperand),
            ]];
        }
        if ($this->isHeadersTarget($node->leftOperand, $class)) {
            return [$this->unknownEvent($base, 'compound_assignment', $this->text($node))];
        }

        return [];
    }

    /**
     * `$this->headers = ...` (全体の置き換え)。
     *
     * @param array<string,mixed> $base
     * @return list<array<string,mixed>>
     */
    private function headersAssignment(AssignmentExpression $node, ChainClass $class, array $base, bool $plain): array
    {
        $right = $node->rightOperand;
        if (!$plain || !$right instanceof ArrayCreationExpression) {
            return [$this->unknownEvent($base, 'unreadable_headers_assignment', $this->text($node))];
        }
        $events = [];
        foreach (ParserNodes::elements($right->arrayElements) as $element) {
            if (!$element instanceof ArrayElement) {
                continue;
            }
            if (ParserNodes::text($element->dotDotDot, $class->source) !== null) {
                return [$this->unknownEvent($base, 'spread', $this->text($node))];
            }
            $keyNode = ParserNodes::optional($element->elementKey);
            if ($keyNode === null) {
                continue;
            }
            $key = $this->headerKey($keyNode, $class);
            if ($key === 'unknown') {
                return [$this->unknownEvent($base, 'non_literal_key', $this->text($node))];
            }
            if ($key === 'location') {
                $events[] = $this->locationEvent($base, $element->elementValue, $class);
            }
        }
        if ($events === []) {
            // Location の無い配列で置き換える。Location が別に書かれていれば、それを消しうる。
            return [[
                ...$base,
                'id' => ++$this->nextId,
                'type' => 'replace',
                'reason' => 'replace',
                'expression' => $this->text($node),
            ]];
        }

        return $events;
    }

    /**
     * @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    private function unknownEvent(array $base, string $reason, string $expression): array
    {
        return [
            ...$base,
            'id' => ++$this->nextId,
            'type' => 'unknown',
            'reason' => $reason,
            'expression' => $expression,
        ];
    }

    /**
     * @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    private function locationEvent(array $base, mixed $value, ChainClass $class): array
    {
        $alternatives = [];
        foreach ($this->alternatives($value) as $alternative) {
            [$path, $reason] = $this->path($alternative, $class);
            $alternatives[] = ['path' => $path, 'reason' => $reason, 'expression' => $this->text($alternative)];
        }
        if ($alternatives === []) {
            $alternatives[] = ['path' => null, 'reason' => 'not_literal', 'expression' => ''];
        }

        return [...$base, 'id' => ++$this->nextId, 'type' => 'location', 'alternatives' => $alternatives];
    }

    /**
     * ヘッダ名の式: 'location' (大文字小文字を問わない文字列、`X::LOCATION` 定数)、'other' (別の文字列)、
     * 'unknown' (それ以外の式)。添字を省いた `$this->headers[] = ...` は 'other'。
     *
     * @return 'location'|'other'|'unknown'
     */
    private function headerKey(mixed $key, ChainClass $class): string
    {
        if (!$key instanceof Node) {
            return 'other';
        }
        $literal = $this->literal($key);
        if ($literal !== null) {
            return strtolower($literal) === 'location' ? 'location' : 'other';
        }
        if ($key instanceof ScopedPropertyAccessExpression) {
            $name = ParserNodes::text($key->memberName, $class->source);

            return $name !== null && strtolower($name) === 'location' ? 'location' : 'unknown';
        }

        return 'unknown';
    }

    /** `$this->headers` そのもの、または `$this->headers[...]` */
    private function isHeadersTarget(mixed $node, ChainClass $class): bool
    {
        if ($node instanceof SubscriptExpression) {
            return $this->isThisMember($node->postfixExpression, 'headers', $class);
        }

        return $this->isThisMember($node, 'headers', $class);
    }

    /**
     * 呼び出しが、読める同じクラス (や親) のメソッドなら call、`$this` やコードを渡す読めない呼び出しなら opaque。
     *
     * @param array<string,mixed> $base
     * @return list<array<string,mixed>>
     */
    private function call(ResourceClassChain $chain, ChainMethod $method, CallExpression $call, array $base): array
    {
        $class = $method->class;
        $callee = $call->callableExpression;
        $helper = null;
        $helperCall = false;
        $name = null;
        if ($callee instanceof MemberAccessExpression && $this->isThis($callee->dereferencableExpression)) {
            $name = ParserNodes::text($callee->memberName, $class->source);
            $helperCall = $name !== null;
            $helper = $helperCall ? $chain->method((string) $name) : null;
        } elseif (
            $callee instanceof ScopedPropertyAccessExpression
            && $callee->scopeResolutionQualifier instanceof QualifiedName
            && in_array(strtolower($callee->scopeResolutionQualifier->getText()), ['parent', 'self', 'static'], true)
        ) {
            $name = ParserNodes::text($callee->memberName, $class->source);
            $helperCall = $name !== null;
            if ($helperCall) {
                $helper = strtolower($callee->scopeResolutionQualifier->getText()) === 'parent'
                    ? $chain->methodAbove($class, (string) $name)
                    : $chain->method((string) $name);
            }
        }

        $opaque = fn (): array => [[...$base, 'type' => 'opaque', 'opaque' => $this->opaqueCall($call, $class)]];
        if (!$helperCall) {
            return $this->leaks($call->argumentExpressionList, $class) ? $opaque() : [];
        }
        if ($helper === null) {
            // 連鎖を読み切れていないとき、親やトレイトのメソッドが Location を書くかもしれない。
            return $chain->incomplete() || $this->leaks($call->argumentExpressionList, $class) ? $opaque() : [];
        }
        if ($helper->shadowable) {
            // トレイトのメソッドが、このメソッドを置き換えているかもしれない。
            return $opaque();
        }

        return [[
            ...$base,
            'type' => 'call',
            'helper' => $helper,
            'fallback' => $this->opaqueCall($call, $class),
        ]];
    }

    private function opaqueCall(Node $call, ChainClass $class): OpaqueCall
    {
        return new OpaqueCall($this->text($call), $class->relative, $class->line($call), $this->paths($call, $class));
    }

    /** @param array<string,OpaqueCall> $opaque */
    private function addOpaque(array &$opaque, OpaqueCall $call): void
    {
        $opaque[$call->file . ':' . $call->line . ':' . $call->call] ??= $call;
    }

    // ---------------------------------------------------------------------------------------------
    // 条件の判定
    // ---------------------------------------------------------------------------------------------

    /**
     * ノードが、メソッド本体の最上位の文から見て条件つきで実行されるなら、その種類。
     *
     * @return 'branch'|'try'|'closure'|null
     */
    private function conditionKind(Node $node, CompoundStatementNode $body): ?string
    {
        $kind = null;
        for ($parent = $node->getParent(); $parent !== null && $parent !== $body; $parent = $parent->getParent()) {
            if ($parent instanceof TryStatement) {
                return 'try';
            }
            if ($this->isClosure($parent)) {
                $kind = 'closure';
            } elseif (
                $kind === null && (
                    $parent instanceof IfStatementNode
                    || $parent instanceof ElseIfClauseNode
                    || $parent instanceof ElseClauseNode
                    || $parent instanceof SwitchStatementNode
                    || $parent instanceof CaseStatementNode
                    || $parent instanceof DefaultStatementNode
                    || $parent instanceof TernaryExpression
                    || $parent instanceof MatchExpression
                    || $parent instanceof ForStatement
                    || $parent instanceof ForeachStatement
                    || $parent instanceof WhileStatement
                    || $parent instanceof DoStatement
                    || $parent instanceof CatchClause
                    || ($parent instanceof BinaryExpression
                        && !$parent instanceof AssignmentExpression
                        && in_array($parent->operator->kind, [
                            TokenKind::AmpersandAmpersandToken,
                            TokenKind::BarBarToken,
                            TokenKind::QuestionQuestionToken,
                            TokenKind::AndKeyword,
                            TokenKind::OrKeyword,
                        ], true))
                )
            ) {
                $kind = 'branch';
            }
        }

        return $kind;
    }

    private function isClosure(Node $node): bool
    {
        return $node instanceof AnonymousFunctionCreationExpression || $node instanceof ArrowFunctionCreationExpression;
    }

    /**
     * 経路上のイベントの実行順。
     *
     * @param array<int,array<string,mixed>> $onSpine
     * @param array<string,mixed> $event
     */
    private function seq(array $onSpine, array $event): int
    {
        return $onSpine[$event['id']]['seq'];
    }

    /** クロージャの中にあるか (文 $statement の内側で) */
    private function insideClosure(Node $node, Node $statement): bool
    {
        for ($parent = $node->getParent(); $parent !== null && $parent !== $statement; $parent = $parent->getParent()) {
            if ($this->isClosure($parent)) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------------------------------
    // 式の読み取り
    // ---------------------------------------------------------------------------------------------

    /**
     * 呼び出しの引数に書かれた、パスと読める式 (`'/cart'`、`'/x?a=' . $id`、`sprintf('/x?a=%s', $id)`)。
     * 中で Location になるかは分からないが、手がかりとして残す。
     *
     * @return list<string>
     */
    private function paths(Node $call, ChainClass $class): array
    {
        $paths = [];
        $arguments = $call instanceof CallExpression || $call instanceof ObjectCreationExpression
            ? $call->argumentExpressionList
            : null;
        if ($arguments === null) {
            return [];
        }
        foreach ($arguments->getElements() as $argument) {
            if (!$argument instanceof ArgumentExpression) {
                continue;
            }
            [$path] = $this->path($argument->expression, $class);
            if ($path !== null && !in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** 引数のどれかが `$this` そのもの、または `$this->code` / `$this->headers` を含むか */
    private function leaks(?DelimitedList $arguments, ChainClass $class): bool
    {
        if ($arguments === null) {
            return false;
        }
        foreach ($arguments->getElements() as $argument) {
            if (!$argument instanceof ArgumentExpression || !$argument->expression instanceof Node) {
                continue;
            }
            $nodes = [$argument->expression];
            foreach ($argument->expression->getDescendantNodes() as $descendant) {
                $nodes[] = $descendant;
            }
            foreach ($nodes as $node) {
                if (!$node instanceof Variable || !$this->isThis($node)) {
                    continue;
                }
                $parent = $node->getParent();
                if (!$parent instanceof MemberAccessExpression || $parent->dereferencableExpression !== $node) {
                    return true;
                }
                $member = strtolower(ParserNodes::text($parent->memberName, $class->source) ?? '');
                if (in_array($member, ['code', 'headers'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isThis(?Node $node): bool
    {
        return $node instanceof Variable && $node->getName() === 'this';
    }

    private function isThisMember(mixed $node, string $name, ChainClass $class): bool
    {
        return $node instanceof MemberAccessExpression
            && $this->isThis($node->dereferencableExpression)
            && strtolower(ParserNodes::text($node->memberName, $class->source) ?? '') === $name;
    }

    /**
     * `$this->code = 式` が取りうる値の種類。see_other (303)、created (201)、other (ほかの値)、unknown (読めない)。
     * 三項演算子は枝の和。
     *
     * @return list<'see_other'|'created'|'other'|'unknown'>
     */
    private function codeKinds(mixed $expression, ChainClass $class): array
    {
        $kinds = [];
        foreach ($this->alternatives($expression) as $alternative) {
            $kinds[] = $this->codeKind($alternative, $class);
        }
        $kinds = array_values(array_unique($kinds === [] ? ['unknown'] : $kinds));
        sort($kinds);

        return $kinds;
    }

    /** @return 'see_other'|'created'|'other'|'unknown' */
    private function codeKind(Node $expression, ChainClass $class): string
    {
        if ($expression instanceof NumericLiteral) {
            return match (trim($expression->getText())) {
                '303' => 'see_other',
                '201' => 'created',
                default => 'other',
            };
        }
        if ($expression instanceof ScopedPropertyAccessExpression) {
            $constant = ParserNodes::text($expression->memberName, $class->source);
            if ($constant === 'SEE_OTHER') {
                return 'see_other';
            }
            if ($constant === 'CREATED') {
                return 'created';
            }
            $scope = $expression->scopeResolutionQualifier;

            // BEAR\Resource\Code の定数なら、SEE_OTHER と CREATED 以外は値が決まっていて、リダイレクトではない。
            $isCode = $constant !== null && $scope instanceof QualifiedName && $this->isCodeClass($scope);

            return $isCode ? 'other' : 'unknown';
        }

        return 'unknown';
    }

    /** @param list<string> $kinds */
    private function mayRedirect(array $kinds): bool
    {
        return array_intersect($kinds, ['see_other', 'created', 'unknown']) !== [];
    }

    /** @param list<string> $kinds */
    private function definiteRedirect(array $kinds): bool
    {
        return $kinds !== [] && array_diff($kinds, ['see_other', 'created']) === [];
    }

    /**
     * `a ? b : c` の枝 (入れ子や括弧も)。三項演算子でなければ式そのもの。
     *
     * @return list<Node>
     */
    private function alternatives(mixed $expression): array
    {
        if ($expression instanceof ParenthesizedExpression) {
            return $this->alternatives($expression->expression);
        }
        if ($expression instanceof TernaryExpression) {
            // `a ?: b` は if の枝が無く、条件そのものが値になる
            $then = ParserNodes::optional($expression->ifExpression) ?? $expression->condition;

            return [...$this->alternatives($then), ...$this->alternatives($expression->elseExpression)];
        }

        return $expression instanceof Node ? [$expression] : [];
    }

    /**
     * `$this->code = 式` が4xx / 5xx になりうる値 (リテラル、Code の定数、三項演算子の枝)。
     *
     * @return list<int>
     */
    private function errorCodes(mixed $expression, ChainClass $class): array
    {
        $codes = [];
        foreach ($this->alternatives($expression) as $alternative) {
            if ($alternative instanceof NumericLiteral && (int) trim($alternative->getText()) >= 400) {
                $codes[] = (int) trim($alternative->getText());
            } elseif (
                $alternative instanceof ScopedPropertyAccessExpression
                && $alternative->scopeResolutionQualifier instanceof QualifiedName
                && $this->isCodeClass($alternative->scopeResolutionQualifier)
                && isset(self::ERROR_CONSTANTS[ParserNodes::text($alternative->memberName, $class->source) ?? ''])
            ) {
                $codes[] = self::ERROR_CONSTANTS[(string) ParserNodes::text($alternative->memberName, $class->source)];
            }
        }

        return $codes;
    }

    private function isCodeClass(QualifiedName $name): bool
    {
        $resolved = ltrim((string) ($name->getResolvedName() ?? $name->getText()), '\\');

        return $resolved === 'BEAR\Resource\Code' || $resolved === 'Code';
    }

    /**
     * Location の式から、リダイレクト先のパスを読む。
     *
     * - 文字列リテラル `'/cart'`、`'/x?y=1'` → `?` の手前
     * - `.` で連結していて、左から数えて最初に `?` を含むリテラルまでが読める → `?` の手前
     * - `sprintf('/admin/member?id=%s', ...)` で `?` が最初の `%` より前 → `?` の手前
     * - それ以外 (変数、ヘルパーの呼び出し、`%` や変数でパスが途切れる) → 読めない
     *
     * @return array{?string,string} [パス, 理由]
     */
    private function path(mixed $expression, ChainClass $class): array
    {
        if ($expression instanceof ParenthesizedExpression) {
            return $this->path($expression->expression, $class);
        }
        $literal = $this->literal($expression);
        if ($literal !== null) {
            return $this->cut($literal, 'literal');
        }
        if ($expression instanceof BinaryExpression && $expression->operator->kind === TokenKind::DotToken) {
            $prefix = '';
            foreach ($this->operands($expression) as $operand) {
                $text = $this->literal($operand);
                if ($text === null) {
                    // `?` に届く前に変数が来た。パスの続きが分からない。
                    return [null, 'cut_by_placeholder'];
                }
                $prefix .= $text;
                if (str_contains($text, '?')) {
                    break;
                }
            }

            return $this->cut($prefix, 'concat');
        }
        if (
            $expression instanceof CallExpression && $expression->callableExpression instanceof QualifiedName
            && strtolower(ltrim($expression->callableExpression->getText(), '\\')) === 'sprintf'
        ) {
            $first = null;
            if ($expression->argumentExpressionList !== null) {
                foreach ($expression->argumentExpressionList->getElements() as $argument) {
                    $first = $argument instanceof ArgumentExpression ? $this->literal($argument->expression) : null;
                    break;
                }
            }
            if ($first === null) {
                return [null, 'not_literal'];
            }
            $question = strpos($first, '?');
            $percent = strpos($first, '%');
            if ($percent === false || ($question !== false && $question < $percent)) {
                return $this->cut($first, 'sprintf');
            }

            return [null, 'cut_by_placeholder'];
        }

        return [null, 'not_literal'];
    }

    /**
     * @return array{?string,string}
     */
    private function cut(string $text, string $reason): array
    {
        $path = substr($text, 0, strcspn($text, '?#'));

        return preg_match('#\A/(?!/)#', $path) === 1 ? [$path, $reason] : [null, 'not_a_path'];
    }

    /**
     * `a . b . c` の項を左から順に。
     *
     * @return list<mixed>
     */
    private function operands(BinaryExpression $expression): array
    {
        $left = $expression->leftOperand;
        $operands = $left instanceof BinaryExpression && $left->operator->kind === TokenKind::DotToken
            && !$left instanceof AssignmentExpression
            ? $this->operands($left)
            : [$left];
        $operands[] = $expression->rightOperand;

        return $operands;
    }

    /** 変数を埋め込まない文字列リテラルの中身。そうでなければ null */
    private function literal(mixed $expression): ?string
    {
        if (!$expression instanceof StringLiteral) {
            return null;
        }
        foreach ($expression->getChildNodes() as $child) {
            return null;
        }

        return $expression->getStringContentsText();
    }

    private function text(Node $node): string
    {
        $text = (string) preg_replace('/\s+/', ' ', trim($node->getText()));
        if (strlen($text) <= self::MAX_EXPRESSION_LENGTH) {
            return $text;
        }

        return preg_match('/^.{0,' . self::MAX_EXPRESSION_LENGTH . '}/su', $text, $match) === 1
            ? rtrim($match[0]) . '…'
            : '';
    }
}
