<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

/**
 * The layout a Resource declares: a class attribute whose class extends BEAR.Resource's `AbstractResourceLayout`.
 * Each entry of the layout's `EMBED` constant is embedded by the Resource's `onGet()`.
 *
 * Problems are reported, not thrown: BEAR.Resource rejects them when `onGet()` runs, and qr-graph when it dumps.
 */
final readonly class ResourceLayoutFact
{
    /** The class has more than one layout attribute; the facts describe the first, `detail` names them all */
    public const PROBLEM_MULTIPLE_LAYOUTS = 'multiple_layouts';

    /** The layout, and every class between it and `AbstractResourceLayout`, declares no `EMBED` of its own */
    public const PROBLEM_NO_OWN_EMBED = 'no_own_embed';

    /** A part and an `#[Embed]` of the effective `onGet()` use the same `rel`; `detail` is the `rel` */
    public const PROBLEM_REL_IN_LAYOUT_AND_METHOD = 'rel_in_layout_and_method';

    /**
     * @param string $name short name of the layout class
     * @param string $class fully qualified name of the layout class
     * @param string $file workspace-relative path of the file that declares the layout class
     * @param int $line 1-based line of the layout class declaration
     * @param string $attributeFile workspace-relative path of the file the layout attribute is written in
     * @param int $attributeByteStart offset of the layout attribute in $attributeFile
     * @param int $attributeByteEnd end offset of the layout attribute in $attributeFile
     * @param int $attributeLine 1-based line of $attributeByteStart
     * @param bool|null $appliesToOnGet whether the Resource has an `onGet()`, which is what a layout is bound to: true
     *                                  when one was found, false when the class chain was read completely and has
     *                                  none (the layout embeds nothing), null when it could not be read completely
     *                                  and none was found
     * @param list<ResourceLayoutPartFact> $parts in the order the constant lists them
     * @param list<array{reason:string,detail:string}> $problems
     * @param string|null $embedDeclaredIn the class whose `EMBED` the parts are read from
     * @param string|null $embedUnresolved why `EMBED` could not be evaluated, as `reason: about`; no parts then
     */
    public function __construct(
        public string $name,
        public string $class,
        public string $file,
        public int $line,
        public string $attributeFile,
        public int $attributeByteStart,
        public int $attributeByteEnd,
        public int $attributeLine,
        public ?bool $appliesToOnGet,
        public array $parts,
        public array $problems,
        public ?string $embedDeclaredIn = null,
        public ?string $embedUnresolved = null,
    ) {
    }
}
