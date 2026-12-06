<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node\MethodDeclaration;
use Microsoft\PhpParser\TokenKind;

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
     * @param string|null $missingParent ファイルにできなかった親の完全修飾名 (連鎖の深さの上限に達したときも)
     */
    public function __construct(
        public array $classes,
        public bool $parentNotRead,
        public ?string $missingParent = null,
    ) {
    }

    /**
     * リソースのメソッドか。BEAR.Resource はこれを `on` + 大文字で始まる公開メソッドとして呼ぶ
     * (qr-graph はもっと緩く、`on` で始まる公開メソッドをすべて拾う)。
     */
    public static function isResourceMethod(MethodDeclaration $method): bool
    {
        $name = $method->getName();
        if (
            strlen($name) < 3
            || !str_starts_with($name, 'on')
            || $name[2] < 'A'
            || $name[2] > 'Z'
        ) {
            return false;
        }

        return !$method->hasModifier(TokenKind::PrivateKeyword)
            && !$method->hasModifier(TokenKind::ProtectedKeyword);
    }

    /**
     * 子から順にたどって、各メソッド名 (大文字小文字を区別しない) の最初の宣言だけを取る。子が置き換えたメソッド
     * は親のものを隠す。名前を見たかどうかは可視性に関係なく数える (PHP は可視性を狭める置き換えを許さない)。
     *
     * @return list<ChainMethod> `on` + 大文字で始まる公開メソッドだけ。トレイトのメソッドは含まない
     */
    public function resourceMethods(): array
    {
        $seen = [];
        $methods = [];
        foreach ($this->classes as $class) {
            foreach ($class->declaration->classMembers->classMemberDeclarations as $member) {
                if (!$member instanceof MethodDeclaration) {
                    continue;
                }
                $lower = strtolower($member->getName());
                if (isset($seen[$lower])) {
                    continue;
                }
                $seen[$lower] = true;
                if (self::isResourceMethod($member)) {
                    $methods[] = new ChainMethod($class, $member);
                }
            }
        }

        return $methods;
    }

    /**
     * 連鎖のすべてのクラスにある、この名前のメソッドの宣言。子が先。
     *
     * @return list<ChainMethod>
     */
    public function declarationsOf(string $name): array
    {
        $wanted = strtolower($name);
        $found = [];
        foreach ($this->classes as $class) {
            foreach ($class->declaration->classMembers->classMemberDeclarations as $member) {
                if ($member instanceof MethodDeclaration && strtolower($member->getName()) === $wanted) {
                    $found[] = new ChainMethod($class, $member);
                    break;
                }
            }
        }

        return $found;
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
