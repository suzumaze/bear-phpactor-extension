<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

final readonly class ResourceMethodFact
{
    /**
     * @param list<ResourceParameterFact> $parameters
     * @param list<array{line: int, earlyExit: bool, rels: list<string>}> $embedReplacements
     * @param string $declaringClass the class that declares the method PHP calls: the Resource, or an ancestor
     *                               when the Resource inherits it
     * @param string $file workspace-relative path of the file that declares it; empty when not recorded
     */
    public function __construct(
        public string $name,
        public array $parameters,
        public ResourceResponseShape $responseShape,
        /** full `$this->body = ...` assignments in a method whose `#[Embed]` keys they replace */
        public array $embedReplacements = [],
        public string $declaringClass = '',
        public string $file = '',
    ) {
    }
}
