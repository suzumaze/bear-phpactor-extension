<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * 応答のあと、次の rel を読むかもしれない場所の1つ。
 */
final readonly class LinkCandidate
{
    public const LOCATION = 'location';
    public const STAY = 'stay';
    public const OPAQUE_PATH = 'opaque_path';

    /**
     * @param string|null $via location (Location が指すリソース) | stay (応答したリソースのまま) |
     *                         opaque_path (読み切れない呼び出しに渡されたパス。手がかり) | null (出口を読まない既定のリンカー)
     */
    /**
     * @param bool $mayRedirectAgain Location の先の GET が、さらにリダイレクトするかもしれない (上流は LinkException にする)
     */
    public function __construct(
        public LinkPosition $position,
        public ?string $via,
        public ?ExitLocation $exit = null,
        public bool $mayRedirectAgain = false,
    ) {
    }
}
