<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\ArrayElement;
use Microsoft\PhpParser\Node\Attribute;
use Microsoft\PhpParser\Node\DelimitedList;
use Microsoft\PhpParser\Node\Expression\ArgumentExpression;
use Microsoft\PhpParser\Node\Expression\ArrayCreationExpression;
use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\Token;
use Suzumaze\BearPhpactor\Semantic\Di\Composition\ParserNodes;
use Suzumaze\BearPhpactor\Util\PhpAttributeName;

/**
 * リソースメソッドの #[Link] を、宣言された順に読む。
 *
 * 引数は名前付き (rel: 'x') か、位置 (BEAR.Resource 1.36 以降は rel=0, href=1, method=2, title=3, crawl=4)。
 * 最初の無名引数が配列なら旧い形 (`#[Link(['rel' => 'x', 'href' => '/y'])]`) として、配列のキーからも読む
 * (rel 以降の位置は1つずれる)。rel を書かない #[Link] の rel は、実行時の既定と同じ空文字。
 */
final class DeclaredLinkReader
{
    private const LINK_FQN = 'BEAR\Resource\Annotation\Link';
    private const MAX_EXPRESSION_LENGTH = 200;

    /** @return list<DeclaredLink> */
    public function read(ChainMethod $method): array
    {
        $links = [];
        $groups = is_array($method->node->attributes) ? $method->node->attributes : [];
        foreach ($groups as $group) {
            foreach ($group->getChildNodes() as $list) {
                if (!$list instanceof DelimitedList) {
                    continue;
                }
                foreach ($list->getElements() as $attribute) {
                    if ($attribute instanceof Attribute && PhpAttributeName::resolve($attribute) === self::LINK_FQN) {
                        $links[] = $this->link($attribute, $method->class);
                    }
                }
            }
        }

        return $links;
    }

    /**
     * docblock に旧い `@Link` アノテーションがあるか。属性ではないので読めない (実行時は読まれるかもしれない)。
     */
    public function annotationsNotRead(ChainMethod $method): bool
    {
        $doc = $method->node->getDocCommentText() ?? '';

        return preg_match('/@Link\b/', $doc) === 1;
    }

    private function link(Attribute $attribute, ChainClass $class): DeclaredLink
    {
        $arguments = $attribute->argumentExpressionList instanceof DelimitedList
            ? array_values(array_filter(
                iterator_to_array($attribute->argumentExpressionList->getElements(), false),
                static fn (mixed $argument): bool => $argument instanceof ArgumentExpression,
            ))
            : [];
        $first = $arguments[0] ?? null;
        $legacy = $first instanceof ArgumentExpression
            && !$first->name instanceof Token
            && $first->expression instanceof ArrayCreationExpression
            ? $first->expression
            : null;
        $offset = $legacy === null ? 0 : 1;

        $rel = $this->argument($arguments, 'rel', $offset, $class, $legacy);
        $href = $this->argument($arguments, 'href', $offset + 1, $class, $legacy);
        $method = $this->argument($arguments, 'method', $offset + 2, $class, $legacy);
        $crawl = $this->argument($arguments, 'crawl', $offset + 4, $class, $legacy);

        $declaredMethod = match (true) {
            $method['expression'] !== null => null,
            $method['value'] === null => DeclaredLink::DEFAULT_METHOD,
            default => strtolower($method['value']),
        };

        return new DeclaredLink(
            $rel['expression'] !== null ? null : ($rel['value'] ?? ''),
            $href['expression'] !== null ? null : ($href['value'] ?? ''),
            $href['expression'],
            $declaredMethod,
            $method['expression'],
            $crawl['value'],
            $class->relative,
            $class->line($attribute),
        );
    }

    /**
     * 名前で渡された引数、無ければ位置で渡された引数、無ければ旧い形の配列のキー。
     *
     * @param list<ArgumentExpression> $arguments
     * @return array{value:?string,expression:?string}
     *         文字列リテラルなら value、そうでなければ式のテキスト。引数が無ければ両方 null
     */
    private function argument(
        array $arguments,
        string $name,
        int $position,
        ChainClass $class,
        ?ArrayCreationExpression $legacy,
    ): array {
        $found = null;
        foreach ($arguments as $argument) {
            if ($argument->name instanceof Token && $argument->name->getText($class->source) === $name) {
                $found = $argument;
                break;
            }
        }
        if ($found === null) {
            $candidate = $arguments[$position] ?? null;
            $found = $candidate instanceof ArgumentExpression && !$candidate->name instanceof Token ? $candidate : null;
        }
        $expression = $found?->expression;
        if ($found === null && $legacy !== null) {
            $expression = $this->arrayValue($legacy, $name, $class);
        }
        if (!$expression instanceof Node) {
            return ['value' => null, 'expression' => null];
        }
        if ($expression instanceof StringLiteral && !$this->interpolates($expression)) {
            return ['value' => $expression->getStringContentsText(), 'expression' => null];
        }

        return ['value' => null, 'expression' => $this->text($expression)];
    }

    /** 旧い形 `['rel' => 'x']` の配列から、キーに対応する値の式 */
    private function arrayValue(ArrayCreationExpression $array, string $key, ChainClass $class): ?Node
    {
        foreach (ParserNodes::elements($array->arrayElements) as $element) {
            if (
                $element instanceof ArrayElement
                && $element->elementKey instanceof StringLiteral
                && $element->elementKey->getStringContentsText() === $key
            ) {
                return ParserNodes::optional($element->elementValue);
            }
        }

        return null;
    }

    /** "page://self/$x" のように変数を埋め込んだ文字列か */
    private function interpolates(StringLiteral $literal): bool
    {
        foreach ($literal->getChildNodes() as $child) {
            return true;
        }

        return false;
    }

    private function text(Node $expression): string
    {
        $text = (string) preg_replace('/\s+/', ' ', trim($expression->getText()));
        if (strlen($text) <= self::MAX_EXPRESSION_LENGTH) {
            return $text;
        }

        return preg_match('/^.{0,' . self::MAX_EXPRESSION_LENGTH . '}/su', $text, $match) === 1
            ? rtrim($match[0]) . '…'
            : '';
    }
}
