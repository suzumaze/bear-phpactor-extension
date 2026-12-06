<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;

final readonly class ResourceRelationFact
{
    public function __construct(
        public string $kind,
        public string $rel,
        public ResourceUri $sourceUri,
        public string $sourceMethod,
        public ResourceUri $targetUri,
        public ?string $targetMethod,
        public string $sourceFile,
        public int $byteOffset,
        /** 1-based line of $byteOffset */
        public int $line,
        /** The class that declares the attribute: the Resource, or the ancestor whose method it is inherited from */
        public string $declaringClass = '',
    ) {
    }
}
