<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

use Microsoft\PhpParser\Node\Expression\ArgumentExpression;
use Microsoft\PhpParser\Node\DelimitedList\ArgumentExpressionList;
use Microsoft\PhpParser\Node\Expression\BinaryExpression;
use Microsoft\PhpParser\Node\Expression\CallExpression;
use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\TokenKind;

/**
 * 'page://self/' . $name のように、/ で終わり後ろに連結が続く文字列リテラル。
 * str_starts_with($uri, 'page://self/') の接頭辞も同じ扱いにする。
 *
 * URIの前半にすぎないので、リソースURIとしては読まない。読むと
 * page://self/ が Page\Index への参照やリンクに化ける (末尾の / は index と読むため)。
 */
final class ResourceUriPrefixLiteral
{
    /** 第2引数に接頭辞を取る関数 */
    private const PREFIX_FUNCTIONS = ['str_starts_with', 'strpos', 'stripos', 'strncmp'];

    public static function is(StringLiteral $literal): bool
    {
        if (!str_ends_with($literal->getStringContentsText(), '/')) {
            return false;
        }

        $parent = $literal->parent;
        if ($parent instanceof BinaryExpression) {
            return $parent->leftOperand === $literal && $parent->operator->kind === TokenKind::DotToken;
        }

        return $parent instanceof ArgumentExpression
            && $parent->parent instanceof ArgumentExpressionList
            && $parent->parent->parent instanceof CallExpression
            && in_array(
                strtolower(ltrim($parent->parent->parent->callableExpression->getText(), '\\')),
                self::PREFIX_FUNCTIONS,
                true,
            );
    }
}
