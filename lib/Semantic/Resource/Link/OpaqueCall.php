<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * `$this` やレスポンスコードを受け取る呼び出し。中で Location が書かれるかは、読んでも分からない。
 */
final readonly class OpaqueCall
{
    /** @param list<string> $paths 引数に書かれた、パスらしい文字列リテラル (Location になるかもしれない値) */
    public function __construct(
        public string $call,
        public string $file,
        public int $line,
        public array $paths = [],
    ) {
    }
}
