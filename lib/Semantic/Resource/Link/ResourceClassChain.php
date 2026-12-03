<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node\MethodDeclaration;

/**
 * リソースクラスから継承元をたどった連鎖 (子が先)。
 *
 * 実行時は ReflectionMethod がオブジェクトに対して属性を読むので、継承した on* メソッドも
 * 数える。連鎖が途中で切れる (親がファイルに解決できない) 場合や、トレイトを使う場合は、
 * 「メソッドが無い」と言い切れないので、その事実を持つ。
 */
final readonly class ResourceClassChain
{
    /**
     * @param list<ChainClass> $classes 子が先
     * @param bool $parentNotRead BEAR\Resource\ResourceObject 以外の親をファイルにできなかった
     */
    public function __construct(
        public array $classes,
        public bool $parentNotRead,
    ) {
    }

    public function usesTraits(): bool
    {
        foreach ($this->classes as $class) {
            if ($class->usesTraits) {
                return true;
            }
        }

        return false;
    }

    /** 連鎖を読み切れていないために、メソッドが無いと言い切れない */
    public function incomplete(): bool
    {
        return $this->parentNotRead || $this->usesTraits();
    }

    /** 子から順に探して、最初に宣言しているクラスのメソッド */
    public function method(string $name): ?ChainMethod
    {
        return $this->methodFrom($name, 0);
    }

    /** `parent::name()` のために、$from の親から上を探す */
    public function methodAbove(ChainClass $from, string $name): ?ChainMethod
    {
        foreach ($this->classes as $index => $class) {
            if ($class === $from) {
                return $this->methodFrom($name, $index + 1);
            }
        }

        return null;
    }

    /**
     * @param int $start 探し始めるクラスの位置。トレイトの置き換えは、そのさらに子 (start 以降) の分だけ数える
     */
    private function methodFrom(string $name, int $start): ?ChainMethod
    {
        $wanted = strtolower($name);
        $traits = false;
        foreach (array_slice($this->classes, $start, null, true) as $class) {
            $traits = $traits || $class->usesTraits;
            foreach ($class->declaration->classMembers->classMemberDeclarations as $member) {
                if ($member instanceof MethodDeclaration && strtolower($member->getName()) === $wanted) {
                    return new ChainMethod($class, $member, $traits);
                }
            }
        }

        return null;
    }
}
