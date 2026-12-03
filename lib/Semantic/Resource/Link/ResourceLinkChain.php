<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * `#link=` の連鎖をたどった結果。
 *
 * status は、URI が受け付けられたか (ok)、フラグメントが文法に合わないか (invalid_fragment) を言う。
 * 合わなければ連鎖は1ホップもたどらず、message と segment (合わなかったリンク) だけが付く。
 * ルートが決まらないなどの失敗は、SemanticResult の status で返す。
 */
final readonly class ResourceLinkChain
{
    public const STATUS_OK = 'ok';
    public const STATUS_INVALID_FRAGMENT = 'invalid_fragment';

    /**
     * @param array<string,mixed>|null $root ルートのリソース {uri, file, method}
     * @param list<array<string,mixed>> $links 読んだリンク
     * @param array<string,array<string,mixed>>|null $walks リンカーごとの {root, hops, end}
     * @param int|null $divergesAt default と declared が違う最初のホップ (ルートなら -1)。違わなければ null
     */
    private function __construct(
        public string $uri,
        public string $status,
        public ?string $message,
        public ?string $segment,
        public ?array $root,
        public array $links,
        public ?array $walks,
        public ?int $divergesAt,
    ) {
    }

    public static function invalidFragment(string $uri, string $message, string $segment): self
    {
        return new self($uri, self::STATUS_INVALID_FRAGMENT, $message, $segment, null, [], null, null);
    }

    /**
     * @param array<string,mixed> $root
     * @param list<array<string,mixed>> $links
     * @param array<string,array<string,mixed>>|null $walks
     */
    public static function followed(string $uri, array $root, array $links, ?array $walks, ?int $divergesAt): self
    {
        return new self($uri, self::STATUS_OK, null, null, $root, $links, $walks, $divergesAt);
    }
}
