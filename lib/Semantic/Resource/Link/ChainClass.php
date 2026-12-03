<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;

/**
 * リソースクラスとその継承元の1つ。構文解析済みのソースを持つ。
 */
final readonly class ChainClass
{
    public function __construct(
        public string $fqn,
        public string $file,
        public string $relative,
        public string $source,
        public ClassDeclaration $declaration,
        public bool $usesTraits,
    ) {
    }

    public function line(Node $node): int
    {
        return substr_count($this->source, "\n", 0, $node->getStartPosition()) + 1;
    }
}
