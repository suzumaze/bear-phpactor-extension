<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use RuntimeException;

/**
 * リンクのクエリの変数が、parse_str() の上限 (max_input_vars の既定) を超える。
 *
 * 超えると parse_str() が警告を出して先頭だけを読むので、読まずに入力の誤りとして断る。
 */
final class LinkQueryTooLarge extends RuntimeException
{
}
