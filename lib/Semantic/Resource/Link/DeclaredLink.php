<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * リソースメソッドに宣言された #[Link] 1つ。
 *
 * rel / href / method / crawl は文字列リテラルのときだけ値を持つ。定数や式で書かれていれば
 * null で、式のテキストを *Expression に残す。
 */
final readonly class DeclaredLink
{
    public const DEFAULT_METHOD = 'get';

    public function __construct(
        public ?string $rel,
        public ?string $href,
        public ?string $hrefExpression,
        public ?string $method,
        public ?string $methodExpression,
        public ?string $crawl,
        public string $file,
        public int $line,
    ) {
    }

    /**
     * href の URI テンプレート (RFC 6570) の変数名。`{?a,b*}` → a, b、`{/id}` → id。
     *
     * @return list<string>
     */
    public function hrefVariables(): array
    {
        if ($this->href === null || preg_match_all('/\{([^{}]*)\}/', $this->href, $found) === false) {
            return [];
        }
        $names = [];
        foreach ($found[1] as $expression) {
            foreach (explode(',', ltrim($expression, '+#./;?&')) as $spec) {
                $name = (string) preg_replace('/(?:\*|:[0-9]+)\z/', '', $spec);
                if ($name !== '' && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * href のパスの途中にテンプレートが入っていて (`{id}`、`{/id}`)、行き先を1つに決められないか。
     * `{?a}` `{&a}` `{#a}` はパスの外に展開され、文字の `?` か `#` より後ろ (`?id={id}`) は
     * もうパスではないので、行き先は変わらない。`{?a}` は a が無ければ消えるので、その後ろはまだパスとみなす。
     */
    public function hrefPathIsDynamic(): bool
    {
        return $this->href !== null
            && preg_match('/\A(?:[^?#{]|\{[?&#][^{}]*\})*+\{/', $this->href) === 1;
    }
}
