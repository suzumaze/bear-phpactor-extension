<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

final readonly class ResourceFacts
{
    /**
     * @param list<ResourceMethodFact>   $methods
     * @param list<ResourceRelationFact> $outgoingRelations
     * @param list<ResourceAttributeFact> $attributes
     * @param list<ResourceCallFact>     $outgoingReferences
     */
    public function __construct(
        public ResourceResolution $resource,
        public array $methods,
        public array $outgoingRelations,
        public array $attributes = [],
        public array $outgoingReferences = [],
        /** `@property ... $body` in the class's own docblock; null when it declares none */
        public ?ResourceDeclaredBody $declaredBody = null,
        /**
         * Link/Embed attributes left out of $outgoingRelations because their target could not be read
         *
         * @var list<ResourceUnresolvedRelationFact>
         */
        public array $unresolvedRelations = [],
        /**
         * Why the method list may lack methods PHP would call, or null when the class chain was read completely.
         * The first cause found, walking from the Resource class upwards.
         *
         * `parent_not_read`: a parent class that is not BEAR\Resource\ResourceObject could not be read from the
         * project's PSR-4 directories. `trait_not_read`: a used trait could not. `trait_declares_resource_method`:
         * a used trait declares an `on*` method, which replaces an inherited one and is not read here.
         * `trait_adaptation`: a `use T { ... }` block (`as`, `insteadof`) is not read, and `helper as onGet` gives the
         * class an `onGet()` the trait does not declare; `name` is the trait that is adapted.
         *
         * @var array{reason:string,name:string}|null
         */
        public ?array $methodsIncomplete = null,
        /** The layout the Resource declares as a class attribute, or null when it declares none */
        public ?ResourceLayoutFact $layout = null,
        /**
         * Class attributes whose class could not be read, so that it is not known whether they are layouts: fully
         * qualified names. Empty when every class attribute was read or is one the extension reads itself.
         *
         * @var list<string>
         */
        public array $classAttributesNotRead = [],
    ) {
    }
}
