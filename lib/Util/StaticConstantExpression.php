<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\ArrayElement;
use Microsoft\PhpParser\Node\ClassBaseClause;
use Microsoft\PhpParser\Node\ClassConstDeclaration;
use Microsoft\PhpParser\Node\Expression\ArrayCreationExpression;
use Microsoft\PhpParser\Node\Expression\BinaryExpression;
use Microsoft\PhpParser\Node\Expression\ParenthesizedExpression;
use Microsoft\PhpParser\Node\Expression\ScopedPropertyAccessExpression;
use Microsoft\PhpParser\Node\Expression\UnaryOpExpression;
use Microsoft\PhpParser\Node\NumericLiteral;
use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\Statement\TraitDeclaration;
use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\Node\TraitUseClause;
use Microsoft\PhpParser\Token;
use Microsoft\PhpParser\TokenKind;
use Suzumaze\BearPhpactor\Semantic\Di\Composition\ParserNodes;

/**
 * Evaluates the expression of an attribute argument or a class constant, by reading its syntax: nothing runs.
 *
 * Accepted: a single-quoted string, or a double-quoted one with no escape and no interpolation; a decimal int
 * (optionally negative); `.` between strings and ints; parentheses; `self::X`, `parent::X` and `Fqcn::X`, looked
 * up in that class and then its parents, with the initializer evaluated in the class that declares the constant
 * (so `self::` inside it means that class); an array literal whose keys are strings (literal or constant); `+` of
 * two arrays, which PHP does natively here: the left array wins, in its own order, and keeps its first
 * occurrence of a key.
 *
 * Refused, with a reason that names what stopped it and is never a guess: floats, hex, octal, underscored and
 * overflowing numbers; true, false and null; `::class`; enum cases; `static::`; spreads and keyless entries; any
 * call, `new`, variable or global constant; a constant of an interface or an enum, or one that a trait supplies;
 * a constant that is private or protected where it is not visible; and anything in a file that was not read.
 * Evaluation stops at {@see self::MAX_DEPTH} nested constants, and a constant that reaches itself is refused.
 */
final class StaticConstantExpression
{
    public const MAX_DEPTH = 16;
    private const MAX_NODES = 1024;
    private const MAX_CLASS_CHAIN = 20;
    private const MAX_TRAIT_DEPTH = 8;

    /** @var list<string> `class::NAME` of the constants being evaluated, outermost first */
    private array $stack = [];

    private int $nodes = 0;

    public function __construct(private readonly ConstantHolders $holders)
    {
    }

    /**
     * @param string $selfClass the class `self::` means where the expression is written
     */
    public function evaluate(Node $expression, string $selfClass): ConstantEvaluation
    {
        $this->stack = [];
        $this->nodes = 0;

        return $this->expression($expression, $selfClass);
    }

    /**
     * The value of a public constant of a class, which may be declared in a parent.
     *
     * @param string|null $stopAt a class whose own constants are not wanted: reaching it means "not declared"
     *                            (`notFound`), without reading it
     */
    public function constantOf(string $class, string $name, ?string $stopAt = null): ConstantEvaluation
    {
        $this->stack = [];
        $this->nodes = 0;

        return $this->lookup($class, $name, '', false, $stopAt);
    }

    private function expression(?Node $node, string $self): ConstantEvaluation
    {
        if (!$node instanceof Node) {
            return ConstantEvaluation::refused('unsupported_expression: missing');
        }
        if (++$this->nodes > self::MAX_NODES) {
            return ConstantEvaluation::refused('expression_too_large');
        }

        return match (true) {
            $node instanceof ParenthesizedExpression => $this->expression($node->expression, $self),
            $node instanceof StringLiteral => $this->string($node),
            $node instanceof NumericLiteral => $this->number(trim($node->getText())),
            $node instanceof UnaryOpExpression => $this->negative($node, $self),
            $node instanceof BinaryExpression => $this->binary($node, $self),
            $node instanceof ArrayCreationExpression => $this->array($node, $self),
            $node instanceof ScopedPropertyAccessExpression => $this->access($node, $self),
            default => ConstantEvaluation::refused('unsupported_expression: ' . $this->kind($node)),
        };
    }

    private function string(StringLiteral $node): ConstantEvaluation
    {
        $token = $node->children;
        if (!$token instanceof Token || $node->startQuote !== null) {
            return ConstantEvaluation::refused('unsupported_string: interpolated_or_heredoc');
        }
        $text = $token->getText($node->getFileContents());
        $length = strlen($text);
        if ($length >= 2 && $text[0] === "'" && $text[$length - 1] === "'") {
            // The only escapes of a single-quoted string are `\\` and `\'`.
            return ConstantEvaluation::of(strtr(substr($text, 1, -1), ['\\\\' => '\\', "\\'" => "'"]));
        }
        if ($length >= 2 && $text[0] === '"' && $text[$length - 1] === '"') {
            $body = substr($text, 1, -1);

            return strpbrk($body, '\\$') === false
                ? ConstantEvaluation::of($body)
                : ConstantEvaluation::refused('unsupported_string: escaped_or_interpolated');
        }

        return ConstantEvaluation::refused('unsupported_string: not_a_plain_literal');
    }

    private function number(string $text): ConstantEvaluation
    {
        // Decimal only, and only when it is an int: `1_000`, `007`, `0x1F`, `1.5`, `1e3` and a number past
        // PHP_INT_MAX (a float in PHP) are not read.
        if (preg_match('/^(?:0|[1-9][0-9]*)$/', $text) === 1 && (string) (int) $text === $text) {
            return ConstantEvaluation::of((int) $text);
        }

        return ConstantEvaluation::refused('unsupported_number: ' . $text);
    }

    private function negative(UnaryOpExpression $node, string $self): ConstantEvaluation
    {
        if ($node->operator->kind !== TokenKind::MinusToken) {
            return ConstantEvaluation::refused('unsupported_expression: unary_operator');
        }
        $operand = $this->expression($node->operand, $self);
        if (!$operand->resolved()) {
            return $operand;
        }

        return is_int($operand->value)
            ? ConstantEvaluation::of(-$operand->value)
            : ConstantEvaluation::refused('unsupported_expression: unary_operator');
    }

    private function binary(BinaryExpression $node, string $self): ConstantEvaluation
    {
        $kind = $node->operator->kind;
        if ($kind !== TokenKind::DotToken && $kind !== TokenKind::PlusToken) {
            return ConstantEvaluation::refused('unsupported_operator: ' . $this->operatorText($node));
        }
        $left = $this->expression($node->leftOperand, $self);
        if (!$left->resolved()) {
            return $left;
        }
        $right = $this->expression($node->rightOperand, $self);
        if (!$right->resolved()) {
            return $right;
        }
        $a = $left->value;
        $b = $right->value;

        if ($kind === TokenKind::DotToken) {
            return (is_string($a) || is_int($a)) && (is_string($b) || is_int($b))
                ? ConstantEvaluation::of($a . $b)
                : ConstantEvaluation::refused('unsupported_expression: array_in_concatenation');
        }
        if (is_array($a) && is_array($b)) {
            // PHP's own union: the left array wins, its order stays, a key is kept where it first appears.
            return ConstantEvaluation::of($a + $b, ($left->origins ?? []) + ($right->origins ?? []));
        }

        return ConstantEvaluation::refused('unsupported_expression: arithmetic');
    }

    private function array(ArrayCreationExpression $node, string $self): ConstantEvaluation
    {
        $value = [];
        $origins = [];
        foreach (ParserNodes::elements($node->arrayElements) as $element) {
            if (!$element instanceof ArrayElement) {
                return ConstantEvaluation::refused('unsupported_expression: array_element');
            }
            if ($element->dotDotDot instanceof Token) {
                return ConstantEvaluation::refused('unsupported_expression: spread');
            }
            if ($element->byRef instanceof Token) {
                return ConstantEvaluation::refused('unsupported_expression: reference');
            }
            if (!$element->elementKey instanceof Node) {
                return ConstantEvaluation::refused('unsupported_array_key: implicit');
            }
            $key = $this->expression($element->elementKey, $self);
            if (!$key->resolved()) {
                return $key;
            }
            $name = $key->string();
            // `'5'` is the int key 5 in PHP, and an int key is not a `rel`: not read rather than read differently.
            if ($name === null || preg_match('/^(?:0|-?[1-9][0-9]*)$/', $name) === 1) {
                return ConstantEvaluation::refused('unsupported_array_key: ' . ($name ?? 'not_a_string'));
            }
            $item = $this->expression($element->elementValue, $self);
            if (!$item->resolved()) {
                return $item;
            }
            $value[$name] = $item->value;
            $origins[$name] = [
                'class' => $self,
                'file' => (string) $element->getRoot()->getUri(),
                'byteStart' => $element->getStartPosition(),
                'byteEnd' => $element->getEndPosition(),
                'line' => substr_count($element->getFileContents(), "\n", 0, $element->getStartPosition()) + 1,
            ];
        }

        return ConstantEvaluation::of($value, $origins);
    }

    private function access(ScopedPropertyAccessExpression $node, string $self): ConstantEvaluation
    {
        $qualifier = $node->scopeResolutionQualifier;
        $member = $node->memberName;
        if (!$qualifier instanceof QualifiedName) {
            return ConstantEvaluation::refused('unsupported_expression: dynamic_class');
        }
        if (!$member instanceof Token) {
            return ConstantEvaluation::refused('unsupported_expression: static_property');
        }
        $name = $member->getText($node->getFileContents());
        if (strcasecmp($name, 'class') === 0) {
            return ConstantEvaluation::refused('unsupported_expression: class_name');
        }
        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $name) !== 1) {
            return ConstantEvaluation::refused('unsupported_expression: class_member');
        }

        $class = ClassNameResolution::resolve($qualifier);
        if ($class === null) {
            return ConstantEvaluation::refused('unsupported_expression: dynamic_class');
        }
        $viaSelf = false;
        switch (strtolower($class)) {
            case 'static':
                return ConstantEvaluation::refused('unsupported_expression: late_static_binding');
            case 'self':
                $class = $self;
                $viaSelf = true;
                break;
            case 'parent':
                $declaration = $node->getFirstAncestor(ClassDeclaration::class);
                $parent = $declaration instanceof ClassDeclaration ? $this->parentName($declaration) : null;
                if ($parent === null) {
                    return ConstantEvaluation::refused('constant_not_read: parent::' . $name);
                }
                $class = $parent;
                $viaSelf = true;
                break;
        }

        return $this->lookup($class, $name, $self, $viaSelf);
    }

    private function lookup(
        string $class,
        string $name,
        string $context,
        bool $viaSelf,
        ?string $stopAt = null,
    ): ConstantEvaluation {
        $reference = $class . '::' . $name;
        $fqn = $class;
        $seen = [];
        for ($step = 0; $step < self::MAX_CLASS_CHAIN; $step++) {
            if ($stopAt !== null && strcasecmp($fqn, $stopAt) === 0) {
                return ConstantEvaluation::refused('constant_not_found: ' . $reference, true);
            }
            if (isset($seen[strtolower($fqn)])) {
                return ConstantEvaluation::refused('constant_not_read: ' . $reference . ' (class cycle)');
            }
            $seen[strtolower($fqn)] = true;

            $declaration = $this->holders->classNamed($fqn);
            if (!$declaration instanceof ClassDeclaration) {
                return ConstantEvaluation::refused(
                    'constant_not_read: ' . $reference . ($fqn === $class ? '' : ' (class ' . $fqn . ' not read)'),
                );
            }
            $element = $this->constantIn($declaration->classMembers->classMemberDeclarations, $name);
            if ($element !== null) {
                return $this->declared($fqn, $name, $element, $context, $viaSelf, $reference);
            }
            $fromTrait = $this->traitDeclaring($declaration, $name, 0);
            if ($fromTrait !== null) {
                return $fromTrait;
            }

            $parent = $this->parentName($declaration);
            if ($parent === null) {
                return ConstantEvaluation::refused('constant_not_found: ' . $reference, true);
            }
            $fqn = $parent;
        }

        return ConstantEvaluation::refused('depth_limit: ' . $reference);
    }

    private function declared(
        string $declaring,
        string $name,
        Node\ConstElement $element,
        string $context,
        bool $viaSelf,
        string $reference,
    ): ConstantEvaluation {
        $declaration = $element->getFirstAncestor(ClassConstDeclaration::class);
        $private = false;
        $protected = false;
        foreach ($declaration instanceof ClassConstDeclaration ? $declaration->modifiers : [] as $modifier) {
            $private = $private || $modifier->kind === TokenKind::PrivateKeyword;
            $protected = $protected || $modifier->kind === TokenKind::ProtectedKeyword;
        }
        if (($private && strcasecmp($declaring, $context) !== 0) || ($protected && !$viaSelf)) {
            return ConstantEvaluation::refused('constant_not_visible: ' . $reference);
        }

        $key = strtolower($declaring) . '::' . $name;
        if (in_array($key, $this->stack, true)) {
            return ConstantEvaluation::refused('constant_cycle: ' . $declaring . '::' . $name);
        }
        if (count($this->stack) >= self::MAX_DEPTH) {
            return ConstantEvaluation::refused('depth_limit: ' . $reference);
        }
        $this->stack[] = $key;
        $result = $this->expression($element->assignment, $declaring);
        array_pop($this->stack);

        if (!$result->resolved()) {
            // Whatever the initializer could not reach is not "this constant is not declared".
            return ConstantEvaluation::refused((string) $result->refusal);
        }

        return $result->withDeclaredIn($declaring);
    }

    /**
     * @param iterable<Node|Token> $members
     */
    private function constantIn(iterable $members, string $name): ?Node\ConstElement
    {
        foreach ($members as $member) {
            if (!$member instanceof ClassConstDeclaration) {
                continue;
            }
            foreach (ParserNodes::elements($member->constElements) as $element) {
                if ($element instanceof Node\ConstElement && $element->getName() === $name) {
                    return $element;
                }
            }
        }

        return null;
    }

    /**
     * A refusal when a trait the class or trait uses declares the constant, or cannot be read: PHP gives the
     * using class the trait's constants, so neither can be skipped. Null when none of them declares it.
     */
    private function traitDeclaring(
        ClassDeclaration|TraitDeclaration $holder,
        string $name,
        int $depth,
    ): ?ConstantEvaluation {
        $members = $holder instanceof ClassDeclaration
            ? $holder->classMembers->classMemberDeclarations
            : $holder->traitMembers->traitMemberDeclarations;
        foreach ($members as $member) {
            if (!$member instanceof TraitUseClause) {
                continue;
            }
            foreach (ParserNodes::elements($member->traitNameList) as $traitName) {
                $trait = $traitName instanceof QualifiedName ? ClassNameResolution::resolve($traitName) : null;
                $declaration = $trait === null ? null : $this->holders->traitNamed($trait);
                if ($trait === null || !$declaration instanceof TraitDeclaration) {
                    return ConstantEvaluation::refused('trait_not_read: ' . ($trait ?? 'unnamed'));
                }
                if ($this->constantIn($declaration->traitMembers->traitMemberDeclarations, $name) !== null) {
                    return ConstantEvaluation::refused('constant_in_trait: ' . $trait . '::' . $name);
                }
                if ($depth < self::MAX_TRAIT_DEPTH) {
                    $nested = $this->traitDeclaring($declaration, $name, $depth + 1);
                    if ($nested !== null) {
                        return $nested;
                    }
                }
            }
        }

        return null;
    }

    private function parentName(ClassDeclaration $class): ?string
    {
        $clause = ParserNodes::optional($class->classBaseClause);
        $base = $clause instanceof ClassBaseClause ? ParserNodes::optional($clause->baseClass) : null;

        return $base instanceof QualifiedName ? ClassNameResolution::resolve($base) : null;
    }

    private function operatorText(BinaryExpression $node): string
    {
        return $node->operator->getText($node->getFileContents());
    }

    private function kind(Node $node): string
    {
        return match (true) {
            $node instanceof QualifiedName => 'global_constant',
            $node instanceof Node\Expression\Variable => 'variable',
            $node instanceof Node\Expression\CallExpression => 'function_call',
            $node instanceof Node\Expression\ObjectCreationExpression => 'new',
            $node instanceof Node\Expression\MemberAccessExpression => 'member_access',
            $node instanceof Node\Expression\TernaryExpression => 'ternary',
            $node instanceof Node\Expression\CastExpression => 'cast',
            $node instanceof Node\ReservedWord => 'keyword_constant',
            default => (new \ReflectionClass($node))->getShortName(),
        };
    }
}
