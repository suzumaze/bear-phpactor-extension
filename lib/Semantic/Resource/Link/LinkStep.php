<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * 1ホップの結果。
 *
 * $end があれば、このホップで「今のリソース」が移った (self リンク)。$current はその次の rel の読み取り先で、
 * 決まらなければ (最後のリンクで候補が複数) null。
 */
final readonly class LinkStep
{
    /**
     * @param array<string,mixed> $hop
     * @param list<LinkCandidate> $unmatched 次の rel をどの候補も宣言していない (次のホップは missing_rel になる)
     */
    public function __construct(
        public array $hop,
        public bool $stop = false,
        public ?LinkPosition $current = null,
        public ?LinkEnd $end = null,
        public array $unmatched = [],
    ) {
    }
}
