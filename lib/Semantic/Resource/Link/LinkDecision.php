<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * リクエストの応答のあと、次のリンクの rel をどこで読むか。
 */
final readonly class LinkDecision
{
    public const OK = 'ok';
    public const NEEDS_RUNTIME = 'needs_runtime';
    /** 303 なのに Location が書かれない。実行時は LinkException */
    public const REDIRECT_WITHOUT_LOCATION = 'redirect_without_location';
    /** Location の先の GET がさらにリダイレクトする。実行時は LinkException */
    public const REDIRECTS_AGAIN = 'redirects_again';

    /**
     * @param list<LinkCandidate> $candidates 読み取り先として決められたもの (重複なし)
     * @param list<UnresolvedExit> $unresolved Location はあるが、行き先のリソースを決められないもの
     * @param string|null $inferred 候補が複数のときに1つへ絞った理由 (next_rel | none_declares_next_rel)
     */
    public function __construct(
        public string $status,
        public array $candidates,
        public array $unresolved,
        public ?MethodExits $exits,
        public ?LinkCandidate $selected,
        public ?string $inferred = null,
        public ?string $detail = null,
    ) {
    }
}
