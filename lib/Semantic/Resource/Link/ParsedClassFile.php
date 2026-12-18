<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\Statement\TraitDeclaration;
use Suzumaze\BearPhpactor\Util\PhpClassDeclaration;

/**
 * ある時点のファイルの中身と、その構文解析の結果。
 *
 * 宣言は最初に聞かれたときに探して覚える。クラスのファイルがトレイトを探されることはほとんどなく、逆も同じ。
 */
final class ParsedClassFile
{
    private ?ClassDeclaration $class = null;
    private bool $classSought = false;
    private ?TraitDeclaration $trait = null;
    private bool $traitSought = false;

    public function __construct(
        public readonly string $source,
        private readonly Node $root,
    ) {
    }

    /** ファイルの最初のクラス宣言。クラスが無ければ null */
    public function class(): ?ClassDeclaration
    {
        if (!$this->classSought) {
            $this->class = PhpClassDeclaration::firstClass($this->root);
            $this->classSought = true;
        }

        return $this->class;
    }

    /** ファイルの最初のトレイト宣言。トレイトが無ければ null */
    public function trait(): ?TraitDeclaration
    {
        if (!$this->traitSought) {
            $this->trait = PhpClassDeclaration::firstTrait($this->root);
            $this->traitSought = true;
        }

        return $this->trait;
    }
}
