<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * リダイレクトの出口だが、行き先のリソースを決められないもの。
 */
final readonly class UnresolvedExit
{
    /** @param string $reason ExitLocation::$reason、または target_not_found / target_no_method など */
    public function __construct(
        public ExitLocation $exit,
        public string $reason,
    ) {
    }
}
