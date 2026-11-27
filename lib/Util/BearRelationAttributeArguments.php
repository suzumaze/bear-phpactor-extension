<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\ArrayElement;
use Microsoft\PhpParser\Node\Attribute;
use Microsoft\PhpParser\Node\DelimitedList;
use Microsoft\PhpParser\Node\Expression\ArgumentExpression;
use Microsoft\PhpParser\Node\Expression\ArrayCreationExpression;
use Microsoft\PhpParser\Node\NumericLiteral;
use Microsoft\PhpParser\Node\ReservedWord;
use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\Token;

/**
 * Reads `rel`, `src`, `href` and `method` of one `#[Embed]` or `#[Link]` attribute from its syntax.
 *
 * BEAR.Resource 1.36 removed the leading `array $values` parameter of both attributes, so the same
 * positional call means different things before and after it. The layout is decided once per
 * attribute from the syntax alone, because the installed version is not known without running PHP:
 *
 * - Pre-1.36 layout: the first unnamed argument is an array literal, a `values:` argument is named,
 *   or an Embed has three unnamed arguments (1.36 takes two). `rel`, `src`/`href` and `method` are
 *   the unnamed arguments 1, 2 and 3, and a string-keyed entry of `$values` wins over them, as
 *   `$values['rel'] ?? $rel` did.
 * - 1.36+ layout: everything else, including a first argument that is a constant or other expression.
 *   `rel`, `src`/`href` and `method` are the unnamed arguments 0, 1 and 2.
 *
 * Named arguments are read in both layouts. Only a string literal yields a value; any other
 * expression is present but unresolved, which {@see self::has()} and {@see self::expression()} tell
 * apart from an argument that is missing. When `$values` cannot be read completely (a spread, a key
 * that is not a literal, or an expression instead of an array literal), a name that no literal key
 * supplies is reported as unresolved with the `$values` expression, since a hidden key could supply it.
 */
final class BearRelationAttributeArguments
{
    /** Unnamed argument index of each name before BEAR.Resource 1.36, where `$values` came first */
    private const LEGACY_POSITIONS = ['rel' => 1, 'src' => 2, 'href' => 2, 'method' => 3];

    /** Unnamed argument index of each name since BEAR.Resource 1.36 */
    private const CURRENT_POSITIONS = ['rel' => 0, 'src' => 1, 'href' => 1, 'method' => 2];

    private const EMBED_NAMES = ['rel', 'src'];

    private const LINK_NAMES = ['rel', 'href', 'method'];

    /** @var array<string,Node|null> the expression of each argument that is present, null when it has none */
    private array $found = [];

    private bool $legacyLayout;

    /** @param list<string> $names */
    private function __construct(Attribute $attribute, string $source, array $names, bool $embed)
    {
        /** @var array<string,ArgumentExpression> $named */
        $named = [];
        /** @var list<ArgumentExpression> $unnamed */
        $unnamed = [];
        if ($attribute->argumentExpressionList instanceof DelimitedList) {
            foreach ($attribute->argumentExpressionList->getElements() as $argument) {
                if (!$argument instanceof ArgumentExpression) {
                    continue;
                }
                if ($argument->name instanceof Token) {
                    $named[$argument->name->getText($source)] = $argument;
                    continue;
                }
                $unnamed[] = $argument;
            }
        }

        $this->legacyLayout = ($unnamed[0]->expression ?? null) instanceof ArrayCreationExpression
            || isset($named['values'])
            || ($embed && count($unnamed) >= 3);

        $values = $this->legacyLayout ? ($named['values'] ?? $unnamed[0] ?? null)?->expression : null;
        [$entries, $complete] = $values instanceof Node ? $this->entries($values) : [[], true];
        $positions = $this->legacyLayout ? self::LEGACY_POSITIONS : self::CURRENT_POSITIONS;

        foreach ($names as $name) {
            if (isset($entries[$name])) {
                $this->found[$name] = $entries[$name];
                continue;
            }
            if ($this->legacyLayout && !$complete) {
                $this->found[$name] = $values;
                continue;
            }
            $argument = $named[$name] ?? $unnamed[$positions[$name]] ?? null;
            if ($argument instanceof ArgumentExpression) {
                $this->found[$name] = $argument->expression instanceof Node ? $argument->expression : null;
            }
        }
    }

    public static function forEmbed(Attribute $attribute, string $source): self
    {
        return new self($attribute, $source, self::EMBED_NAMES, true);
    }

    public static function forLink(Attribute $attribute, string $source): self
    {
        return new self($attribute, $source, self::LINK_NAMES, false);
    }

    /** True when the attribute reads as the layout with a leading `$values` array (BEAR.Resource before 1.36) */
    public function isLegacyLayout(): bool
    {
        return $this->legacyLayout;
    }

    /** True when the argument is written in any form, whether or not it can be read */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->found);
    }

    /** The expression given for the argument, or null when it is missing */
    public function expression(string $name): ?Node
    {
        return $this->found[$name] ?? null;
    }

    /** The argument as a string literal, or null when it is missing or not a literal */
    public function stringValue(string $name): ?string
    {
        $expression = $this->expression($name);

        return $expression instanceof StringLiteral ? $expression->getStringContentsText() : null;
    }

    /**
     * String-keyed entries of the `$values` array. An entry whose value is `null` does not count, as
     * `$values['rel'] ?? $rel` falls through to `$rel` for it.
     *
     * @return array{array<string,Node>,bool} the entries, and whether every element of the array was readable
     */
    private function entries(Node $values): array
    {
        if (!$values instanceof ArrayCreationExpression) {
            return [[], false];
        }
        if ($values->arrayElements === null) {
            return [[], true];
        }
        $entries = [];
        $complete = true;
        foreach ($values->arrayElements->getElements() as $element) {
            if (!$element instanceof ArrayElement || $element->dotDotDot instanceof Token) {
                $complete = false;
                continue;
            }
            $key = $element->elementKey;
            if ($key === null || $key instanceof NumericLiteral) {
                continue;
            }
            if (!$key instanceof StringLiteral) {
                $complete = false;
                continue;
            }

            $name = $key->getStringContentsText();
            $value = $element->elementValue;
            if ($value instanceof ReservedWord && strtolower(trim($value->getText())) === 'null') {
                unset($entries[$name]);
                continue;
            }
            $entries[$name] = $value;
        }

        return [$entries, $complete];
    }
}
