<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;

/**
 * A `#[Link]` or `#[Embed]` whose `rel` or target could not be read from source, kept so that
 * callers can see what was left out instead of getting a silently shorter relation list.
 *
 * `reason` is `not_literal` when the argument is an expression that could not be evaluated (a call, a
 * variable, a constant that is not read, ...; `detail` says which), `missing` when the attribute has no target
 * argument, and `invalid_uri` when the target is a string, written or evaluated, that is not a Resource URI.
 */
final readonly class ResourceUnresolvedRelationFact
{
    public function __construct(
        public string $kind,
        public string $rel,
        public ResourceUri $sourceUri,
        public string $sourceMethod,
        /**
         * The argument that could not be read: `rel` (the relation is then unnamed: `rel` is `''`, and its target is
         * not looked at), else `src` for an embed and `href` for a link; `EMBED` for a layout
         */
        public string $argument,
        /** 'not_literal'|'missing'|'invalid_uri' */
        public string $reason,
        /** Source text of the target, cut to a bounded length; null when the argument is missing */
        public ?string $expression,
        public string $sourceFile,
        public int $byteOffset,
        /** 1-based line of $byteOffset */
        public int $line,
        /** The class that declares the attribute: the Resource, or the ancestor whose method it is inherited from */
        public string $declaringClass = '',
        /** Why `not_literal`: what stopped the evaluation, as `reason: about`; null when not applicable */
        public ?string $detail = null,
        /** @var ResourceRelationFact::ORIGIN_LAYOUT|null */
        public ?string $origin = null,
    ) {
    }
}
