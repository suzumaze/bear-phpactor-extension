<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Microsoft\PhpParser\Node\Attribute;
use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ChainClass;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceClassChain;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceClassChainReader;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;
use Suzumaze\BearPhpactor\Util\ClassNameResolution;
use Suzumaze\BearPhpactor\Util\PhpAttributes;
use Suzumaze\BearPhpactor\Util\StaticConstantExpression;

/**
 * Reads the layout of a Resource the way BEAR.Resource's `ResourceLayoutInterceptor` and qr-graph do.
 *
 * A layout is an attribute on the Resource class itself (class attributes are not inherited) whose class extends
 * `BEAR\Resource\Annotation\AbstractResourceLayout`, directly or through other classes. It is bound to `onGet()`,
 * which may be inherited, and embeds each entry of its `EMBED` constant there. PHP and qr-graph look `EMBED` up in the
 * layout class and its parents; a layout whose lookup reaches `AbstractResourceLayout` itself declares none of its own.
 *
 * Whether an attribute is a layout is known only by reading its class. An attribute whose class (or a parent of it)
 * cannot be read is reported in `attributesNotRead`; it is never taken for "not a layout".
 */
final class ResourceLayoutReader
{
    public const ABSTRACT_LAYOUT = 'BEAR\\Resource\\Annotation\\AbstractResourceLayout';

    private const MAX_PARENTS = 20;
    private const MAX_DETAIL_LENGTH = 200;

    /** PHP's own attributes: classes of the language, never layouts */
    private const BUILT_IN_ATTRIBUTES = [
        'allowdynamicproperties',
        'attribute',
        'deprecated',
        'nodiscard',
        'override',
        'returntypewillchange',
        'sensitiveparameter',
    ];

    /**
     * @param list<string> $knownAttributes fully qualified names of attributes that are known not to be layouts
     * @param list<string> $methodEmbedRels the `rel`s of the `#[Embed]`s on the effective `onGet()`, as written
     * @param array{reason:string,name:string}|null $methodsIncomplete why the Resource's methods may be incomplete
     */
    public function read(
        WorkspaceContext $workspace,
        ChainClass $own,
        ResourceClassChain $chain,
        ResourceResolution $resource,
        ResourceClassChainReader $reader,
        StaticConstantExpression $evaluator,
        array $knownAttributes,
        array $methodEmbedRels,
        ?array $methodsIncomplete,
    ): ResourceLayoutReading {
        $known = array_fill_keys(array_map('strtolower', [...$knownAttributes, ...self::BUILT_IN_ATTRIBUTES]), true);
        /** @var list<array{string,Attribute}> $layouts */
        $layouts = [];
        $notRead = [];
        foreach (PhpAttributes::of($own->declaration) as $attribute) {
            $fqn = $attribute->name instanceof QualifiedName ? ClassNameResolution::resolve($attribute->name) : null;
            if ($fqn === null || isset($known[strtolower($fqn)])) {
                continue;
            }
            $isLayout = $this->isLayout($fqn, $reader);
            if ($isLayout === true) {
                $layouts[] = [$fqn, $attribute];
            } elseif ($isLayout === null) {
                $notRead[$fqn] = true;
            }
        }
        $notRead = array_keys($notRead);
        sort($notRead);
        if ($layouts === []) {
            return new ResourceLayoutReading(null, [], [], $notRead);
        }

        [$class, $attribute] = $layouts[0];
        $onGet = $chain->declarationsOf('onGet');
        // BEAR.Resource binds a layout to onGet(): a Resource without one embeds nothing through it.
        $applies = $onGet !== [] ? true : ($methodsIncomplete === null ? false : null);
        $onGetName = $onGet === [] ? 'onGet' : $onGet[0]->node->getName();

        $problems = [];
        if (count($layouts) > 1) {
            $problems[] = [
                'reason' => ResourceLayoutFact::PROBLEM_MULTIPLE_LAYOUTS,
                'detail' => implode(', ', array_map(static fn (array $layout): string => $layout[0], $layouts)),
            ];
        }

        $declared = $reader->readClass($class);
        $evaluation = $evaluator->constantOf($class, 'EMBED', self::ABSTRACT_LAYOUT);
        $parts = [];
        $embedUnresolved = null;
        $embedDeclaredIn = null;
        if (!$evaluation->resolved()) {
            if ($evaluation->notFound) {
                $problems[] = ['reason' => ResourceLayoutFact::PROBLEM_NO_OWN_EMBED, 'detail' => $class];
            } else {
                $embedUnresolved = (string) $evaluation->refusal;
            }
        } elseif ($evaluation->array() === null) {
            $embedUnresolved = 'not_an_array';
        } else {
            $embedDeclaredIn = $evaluation->declaredIn;
            foreach ($evaluation->array() as $rel => $value) {
                $parts[] = $this->part(
                    $workspace,
                    (string) $rel,
                    $value,
                    $evaluation->origins[(string) $rel] ?? null,
                    $embedDeclaredIn ?? $class,
                    $resource,
                );
            }
        }

        if ($applies !== false) {
            foreach ($parts as $part) {
                if (in_array($part->rel, $methodEmbedRels, true)) {
                    $problems[] = [
                        'reason' => ResourceLayoutFact::PROBLEM_REL_IN_LAYOUT_AND_METHOD,
                        'detail' => $part->rel,
                    ];
                }
            }
        } else {
            // a layout nothing is bound to cannot be rejected
            $problems = [];
        }

        $attributeLine = $own->line($attribute);
        $layout = new ResourceLayoutFact(
            $this->shortName($class),
            $class,
            $declared === null ? '' : $declared->relative,
            $declared === null ? 0 : $this->declarationLine($declared),
            $own->relative,
            $attribute->getStartPosition(),
            $attribute->getEndPosition(),
            $attributeLine,
            $applies,
            $parts,
            $problems,
            $embedDeclaredIn,
            $embedUnresolved,
        );

        $relations = [];
        $unresolved = [];
        // Nothing is embedded when BEAR.Resource would reject the layout before it embeds, or when it is not known
        // that there is an onGet() to bind it to.
        $embeds = $applies === true && count($layouts) === 1;
        if ($embeds && $embedUnresolved !== null) {
            $unresolved[] = new ResourceUnresolvedRelationFact(
                'embed',
                '',
                $resource->uri,
                $onGetName,
                'EMBED',
                'not_literal',
                null,
                $own->file,
                $attribute->getStartPosition(),
                $attributeLine,
                $own->fqn,
                $embedUnresolved,
                ResourceRelationFact::ORIGIN_LAYOUT,
            );
        }
        if ($embeds) {
            foreach ($parts as $part) {
                if ($part->targetUri === null) {
                    $unresolved[] = new ResourceUnresolvedRelationFact(
                        'embed',
                        $part->rel,
                        $resource->uri,
                        $onGetName,
                        'src',
                        $part->template === null ? 'not_literal' : 'invalid_uri',
                        $part->template === null ? null : $this->cut($part->template),
                        $part->absoluteFile,
                        $part->byteStart,
                        $part->line,
                        $part->declaringClass,
                        $part->detail,
                        ResourceRelationFact::ORIGIN_LAYOUT,
                    );
                    continue;
                }
                $relations[] = new ResourceRelationFact(
                    'embed',
                    $part->rel,
                    $resource->uri,
                    $onGetName,
                    $part->targetUri,
                    'onGet',
                    $part->absoluteFile,
                    $part->byteStart,
                    $part->line,
                    $part->declaringClass,
                    ResourceRelationFact::ORIGIN_LAYOUT,
                    template: $part->template !== $part->targetUri->uri() ? $part->template : null,
                );
            }
        }

        return new ResourceLayoutReading($layout, $relations, $unresolved, $notRead);
    }

    /**
     * Whether an attribute's class extends AbstractResourceLayout: true or false once the classes up to the base
     * (or the top of the chain) have been read, null when one of them could not be.
     */
    private function isLayout(string $fqn, ResourceClassChainReader $reader): ?bool
    {
        $seen = [];
        $current = $fqn;
        for ($step = 0; $step < self::MAX_PARENTS; $step++) {
            if (strcasecmp($current, self::ABSTRACT_LAYOUT) === 0) {
                return true;
            }
            if (isset($seen[strtolower($current)])) {
                return null;
            }
            $seen[strtolower($current)] = true;
            $declaration = $reader->classNamed($current);
            if (!$declaration instanceof ClassDeclaration) {
                return null;
            }
            $parent = $reader->parentName($declaration);
            if ($parent === null) {
                return false;
            }
            $current = $parent;
        }

        return null;
    }

    /**
     * @param array{class:string,file:string,byteStart:int,byteEnd:int,line:int}|null $origin where the entry is written
     */
    private function part(
        WorkspaceContext $workspace,
        string $rel,
        mixed $value,
        ?array $origin,
        string $declaringClass,
        ResourceResolution $resource,
    ): ResourceLayoutPartFact {
        $template = is_string($value) ? $value : null;
        $target = $template === null ? null : ResourceTargetUri::resolve($template, $resource->uri);
        $detail = match (true) {
            $template === null => 'not_a_string',
            $target === null => 'evaluated_not_a_resource_uri: ' . $this->cut($template),
            default => null,
        };
        $file = $origin === null ? null : $workspace->accessPolicy()->inspectExisting($origin['file'])->value;

        return new ResourceLayoutPartFact(
            $rel,
            $target,
            $template,
            $detail,
            $file === null ? '' : $file->relative,
            $file === null ? '' : $file->absolute,
            $origin['byteStart'] ?? 0,
            $origin['byteEnd'] ?? 0,
            $origin['line'] ?? 0,
            $origin['class'] ?? $declaringClass,
        );
    }

    private function shortName(string $class): string
    {
        $separator = strrpos($class, '\\');

        return $separator === false ? $class : substr($class, $separator + 1);
    }

    private function declarationLine(ChainClass $class): int
    {
        $start = $class->declaration->classKeyword->getStartPosition();

        return substr_count($class->source, "\n", 0, $start) + 1;
    }

    private function cut(string $text): string
    {
        return strlen($text) <= self::MAX_DETAIL_LENGTH ? $text : substr($text, 0, self::MAX_DETAIL_LENGTH) . '…';
    }
}
