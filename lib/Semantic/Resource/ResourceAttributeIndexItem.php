<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Suzumaze\BearPhpactor\Semantic\Result\SemanticStatus;

final readonly class ResourceAttributeIndexItem
{
    /** @param list<ResourceAttributeFact> $attributes */
    public function __construct(
        public ResourceResolution $resource,
        public SemanticStatus $status,
        public array $attributes,
        /** The layout the Resource declares (a class attribute that is not in `attributes`), or null */
        public ?ResourceLayoutFact $layout = null,
        /** @var list<string> class attributes whose class was not read, so whether they are layouts is not known */
        public array $classAttributesNotRead = [],
    ) {
    }
}
