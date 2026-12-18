<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

/**
 * One bounded static argument, or an explicit dynamic argument marker.
 *
 * `valueType` and `value` are what is written. For the argument that names a URI (`src`, `href`, `uri`) written as
 * an expression of constants, `evaluated` is the string it evaluates to (`valueType` stays `dynamic`), and `detail`
 * says why it could not be evaluated when it could not.
 */
final readonly class ResourceAttributeArgumentFact
{
    /** How an argument that is not written as a literal was evaluated */
    public const EVALUATED_FROM_CONSTANTS = 'constant_expression';

    /** @param 'string'|'number'|'boolean'|'null'|'dynamic' $valueType */
    public function __construct(
        public ?string $name,
        public string $valueType,
        public string|bool|null $value,
        public ?string $evaluated = null,
        public ?string $detail = null,
        /** Source text of the expression, cut to a bounded length; set where `evaluated` or `detail` is */
        public ?string $expression = null,
    ) {
    }
}
