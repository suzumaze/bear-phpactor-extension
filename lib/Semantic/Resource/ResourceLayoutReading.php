<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

/** What {@see ResourceLayoutReader} found in the class attributes of one Resource */
final readonly class ResourceLayoutReading
{
    /**
     * @param list<ResourceRelationFact> $relations the layout's parts, as `onGet()` embeds them
     * @param list<ResourceUnresolvedRelationFact> $unresolved the parts, or the whole `EMBED`, that could not be read
     * @param list<string> $attributesNotRead class attributes whose class could not be read, so that it is not known
     *                                        whether they are layouts
     */
    public function __construct(
        public ?ResourceLayoutFact $layout,
        public array $relations,
        public array $unresolved,
        public array $attributesNotRead,
    ) {
    }

    public static function none(): self
    {
        return new self(null, [], [], []);
    }
}
