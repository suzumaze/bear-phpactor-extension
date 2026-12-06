<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;

/** One entry of a layout's `EMBED` constant: a `rel` and the resource it embeds */
final readonly class ResourceLayoutPartFact
{
    public function __construct(
        public string $rel,
        /** Null when the entry could not be read as a resource URI; `detail` says why */
        public ?ResourceUri $targetUri,
        /** The entry's value as evaluated, with its `{?id}`; null when it is not a string */
        public ?string $template,
        /** Why the entry is not a relation, as `reason: about`; null when it is */
        public ?string $detail,
        /** Workspace-relative path of the file the entry is written in */
        public string $file,
        /** Absolute path of the same file */
        public string $absoluteFile,
        public int $byteStart,
        public int $byteEnd,
        /** 1-based line of $byteStart */
        public int $line,
        /** The class whose `EMBED` the entry is written in (a parent layout's, when it is inherited) */
        public string $declaringClass,
    ) {
    }
}
