<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use RuntimeException;

/**
 * `#link=` フラグメントが LinkType::listFromUri() の文法に合わない。
 *
 * 上流は URI 全体を1つの文法で検証してから辿るので、どのリンクも辿る前に分かる。
 */
final class InvalidLinkFragment extends RuntimeException
{
    public function __construct(string $message, private readonly string $segment)
    {
        parent::__construct($message);
    }

    /** 文法に合わなかった部分 (リンク1つ、またはフラグメント全体) */
    public function segment(): string
    {
        return $this->segment;
    }
}
