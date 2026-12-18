<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

/**
 * A supported class- or Resource-method attribute with bounded arguments.
 *
 * The byte range, line and `file` are those of the declaration the attribute is written on. For a method the
 * Resource inherits that is the parent's file, and `declaringClass` names the class that declares it; a method of
 * the Resource's own class has `file` equal to the Resource's file.
 */
final readonly class ResourceAttributeFact
{
    /** `#[DependsOn]` of an `onGet()` that a subclass overrides: PHP still applies it, so it is reported */
    public const ORIGIN_OVERRIDDEN = 'overridden';

    /**
     * @param 'class'|'method'                     $target
     * @param list<ResourceAttributeArgumentFact> $arguments
     * @param string                               $file workspace-relative path of the declaring file
     * @param string                               $declaringClass fully qualified name of the declaring class
     * @param int                                  $line 1-based line of $byteStart in $file
     * @param self::ORIGIN_*|null                  $origin null for the declaration PHP reflection reads on the
     *                                             Resource itself
     */
    public function __construct(
        public string $target,
        public ?string $methodName,
        public string $name,
        public string $fqn,
        public array $arguments,
        public int $byteStart,
        public int $byteEnd,
        public string $file = '',
        public string $declaringClass = '',
        public int $line = 0,
        public ?string $origin = null,
    ) {
    }
}
