<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;

final readonly class ResourceRelationFact
{
    /** The relation is a part of the Resource's layout, read from the layout's EMBED constant */
    public const ORIGIN_LAYOUT = 'layout';

    /** The `src` or `href` is an expression of constants that was evaluated */
    public const RESOLVED_FROM_CONSTANTS = 'constant_expression';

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
        /** @var self::ORIGIN_LAYOUT|null null for an `#[Embed]` or `#[Link]` attribute */
        public ?string $origin = null,
        /** @var self::RESOLVED_FROM_CONSTANTS|null */
        public ?string $resolvedFrom = null,
        /** The `src` or `href` as evaluated, when it was written as an expression of constants (not the `rel`) */
        public ?string $template = null,
    ) {
    }
}
