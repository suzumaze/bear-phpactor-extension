<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * たどった先の終点 (応答に載せる形の配列)。
 */
final readonly class LinkEnd
{
    /**
     * @param list<array<string,mixed>> $candidates
     * @param list<array<string,mixed>> $unresolved
     * @param list<array<string,mixed>> $opaque
     */
    public function __construct(
        public array $candidates = [],
        public array $unresolved = [],
        public array $opaque = [],
    ) {
    }
}
