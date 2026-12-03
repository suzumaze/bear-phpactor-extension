<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * `#link=` の1つ分のリンク (`self:goX?a=1` や `self:goY{?b,c}`)。
 *
 * BEAR\Resource\LinkType と同じく type / rel / リテラルのクエリを持つ。ソースコード中の
 * URI は展開前のテンプレートなので、`{?b,c}` の変数名も templateQuery として残す。
 */
final readonly class ChainLink
{
    public const SELF = 'self';
    public const NEW = 'new';
    public const CRAWL = 'crawl';

    /**
     * @param 'self'|'new'|'crawl' $type
     * @param array<array-key,mixed> $query リテラルのクエリ (parse_str した結果)
     * @param list<string> $templateQuery `{?a,b*}` の変数名 (`*` や `:3` は落とす)
     * @param string $text フラグメントに書かれていたとおりのリンク
     */
    public function __construct(
        public string $type,
        public string $rel,
        public array $query,
        public array $templateQuery,
        public string $text,
    ) {
    }

    /** @return array{type:string,rel:string,query:array<array-key,mixed>,templateQuery:list<string>,text:string} */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'rel' => $this->rel,
            'query' => $this->query,
            'templateQuery' => $this->templateQuery,
            'text' => $this->text,
        ];
    }
}
