<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node\MethodDeclaration;

/**
 * 継承の連鎖のどこかで宣言されているメソッド。
 */
final readonly class ChainMethod
{
    /**
     * @param bool $shadowable 子から宣言したクラスまでのどれかがトレイトを使う。トレイトのメソッドは継承した
     *                         メソッドを置き換えるので、実行時に使われるのがこのメソッドとは言い切れない
     */
    public function __construct(
        public ChainClass $class,
        public MethodDeclaration $node,
        public bool $shadowable = false,
    ) {
    }
}
