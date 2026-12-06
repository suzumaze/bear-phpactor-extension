<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

use Microsoft\PhpParser\NamespacedNameInterface;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Parser;

/**
 * クラスが BEAR\Resource\ResourceObject を (間接的に) 継承しているかの判定。
 *
 * 継承の連鎖を、プロジェクトの psr-4 対応表 (composer.json の「名前空間 →
 * ディレクトリ」の対応) を使って自分で辿る。phpactor の Reflector (クラス階層
 * を解決する仕組み) は使わない。参照検索 (ResourceReferenceFinder) と URI補完
 * (Project::resourceClasses()) の2経路が同じ判定を共有するための共通部品。
 *
 * 既知の限界:
 * - 親クラスはディスクから読む。エディタの未保存の編集は、判定の起点となる
 *   ドキュメントには反映されるが、親クラス側には反映されない (PLAN.md §2.11
 *   と同じ種類の限界)。
 * - vendor のクラスは、vendor/composer/autoload_classmap.php と autoload_psr4.php を文字として
 *   読んだ結果でファイルにする (fileForFqn)。生成されていない・読めない形の行は解決できない。
 *   BEAR\Resource\ResourceObject 自身は直接比較で拾う。
 */
final class ResourceObjectInheritance
{
    /** 継承の連鎖を辿る深さの上限。壊れたコードで止まらなくならないための安全弁 */
    private const MAX_DEPTH = 20;

    /** @var array<string, bool> 完全修飾名 → リソースか (メモ化) */
    private array $memo = [];

    /** @var list<string>|null */
    private ?array $sortedPrefixes = null;

    /**
     * @param array<string, list<string>> $psr4 psr-4プレフィックス → ディレクトリ一覧
     */
    public function __construct(
        private string $root,
        private array $psr4,
        private Parser $parser = new Parser(),
    ) {
    }

    /**
     * クラス宣言が BEAR\Resource\ResourceObject を (間接的に) 継承しているか。
     */
    public function extendsResourceObject(ClassDeclaration $class): bool
    {
        if ($class->classBaseClause === null || $class->classBaseClause->baseClass === null) {
            return false;
        }
        $resolved = ClassNameResolution::resolve($class->classBaseClause->baseClass);
        if ($resolved === null) {
            return false;
        }

        return $this->isResourceFqn($resolved, [], 0);
    }

    /**
     * 完全修飾名が BEAR\Resource\ResourceObject に (間接的に) 行き着くか。
     *
     * @param list<string> $chain 現在の連鎖 (循環の検出用)
     */
    private function isResourceFqn(string $fqn, array $chain, int $depth): bool
    {
        if ($fqn === 'BEAR\Resource\ResourceObject') {
            return true;
        }
        if (isset($this->memo[$fqn])) {
            return $this->memo[$fqn];
        }
        if ($depth >= self::MAX_DEPTH) {
            return false;
        }
        if (in_array($fqn, $chain, true)) {
            // 循環 (A extends B かつ B extends A)。編集途中の壊れたコードは
            // エディタの中に日常的に存在する。止まらないと参照検索が固まる
            // (このリポジトリで25分ハングした過去がある)。
            return false;
        }

        $file = $this->fileForFqn($fqn);
        if ($file === null) {
            return false;
        }
        $class = PhpClassDeclaration::find($file, $this->parser);
        if (
            $class === null
            || !self::declares($class, $fqn)
            || $class->classBaseClause === null
            || $class->classBaseClause->baseClass === null
        ) {
            return false;
        }
        $parent = ClassNameResolution::resolve($class->classBaseClause->baseClass);
        if ($parent === null) {
            return false;
        }
        $result = $this->isResourceFqn($parent, [...$chain, $fqn], $depth + 1);
        $this->memo[$fqn] = $result;

        return $result;
    }

    /**
     * 完全修飾名をファイルパスに変換する。解決できなければ null。
     *
     * リンクをたどる問い合わせ (Semantic\Resource\Link) が、継承元のクラスやトレイトのファイルを
     * 探すために使う。探す順は次のとおり。
     *
     * 1. プロジェクトの composer.json の psr-4。前方一致するプレフィックスを長い順にすべて試し、最初に
     *    存在したファイルを返す (Composer と同じ。autoload-dev の
     *    `App\Resource\Page\ => tests/Fake/Resource/Page` が、`App\ => src/` の下にある本物の親クラスを
     *    隠してしまわないようにするため)。
     * 2. vendor/composer/autoload_classmap.php (クラス名 → ファイル)。
     * 3. vendor/composer/autoload_psr4.php (インストール済みパッケージの psr-4。複数ディレクトリもある)。
     *
     * Composer の実行時は classmap が先だが、ここでは composer.json の psr-4 を先にする。composer.json は
     * 今ディスクにあるソースの置き場所を言い、classmap は最後の `composer dump-autoload` 時点の写しで、
     * 古くなりうる。両方に載るクラスは普通は同じファイルで、食い違うのは壊れたプロジェクトだけ。
     * 2・3 は 1 で見つからなかった vendor のクラス (注入用のトレイトなど) を拾うための補い。
     * 生成されたマップは文字として読むだけで、include しない。
     *
     * どの経路でも、realpath を取り、プロジェクトのルートの内側にあるものだけを返す。見つけたファイルが
     * そのクラスを宣言しているかは確かめない (Composer も include してから class_exists で気づく)。
     * 確かめたい呼び出し側は {@see self::declares()} を使う。
     */
    public function fileForFqn(string $fqn): ?string
    {
        $canonicalRoot = realpath($this->root);
        if ($canonicalRoot === false) {
            return null;
        }
        $fqn = ltrim($fqn, '\\');
        $file = $this->inPsr4($canonicalRoot, $this->psr4, $this->prefixesLongestFirst(), $fqn);
        if ($file !== null) {
            return $file;
        }

        $mapped = ComposerAutoloadMaps::classFile($this->root, $fqn);
        if ($mapped !== null) {
            $file = $this->existingInside($canonicalRoot, $mapped);
            if ($file !== null) {
                return $file;
            }
        }

        $vendor = ComposerAutoloadMaps::psr4($this->root);

        return $this->inPsr4($canonicalRoot, $vendor, self::longestFirst($vendor), $fqn);
    }

    /**
     * @param array<string,list<string>> $psr4 prefix => directories
     * @param list<string> $prefixes the keys of $psr4, in the order to try them
     */
    private function inPsr4(string $canonicalRoot, array $psr4, array $prefixes, string $fqn): ?string
    {
        foreach ($prefixes as $prefix) {
            if (!str_starts_with($fqn, $prefix)) {
                continue;
            }
            $relative = substr($fqn, strlen($prefix));
            foreach ($psr4[$prefix] as $dir) {
                $base = PathGuard::isAbsolutePath($dir) ? $dir : $this->root . '/' . $dir;
                $canonicalBase = realpath($base);
                if ($canonicalBase === false || !$this->contains($canonicalRoot, $canonicalBase)) {
                    continue;
                }
                $file = PathGuard::resolveInside($canonicalBase, str_replace('\\', '/', $relative) . '.php');
                if ($file === null) {
                    continue;
                }
                $found = $this->existingInside($canonicalRoot, $file);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** The real path of an existing file that lies inside the project, or null */
    private function existingInside(string $canonicalRoot, string $file): ?string
    {
        $canonicalFile = realpath($file);

        return $canonicalFile !== false
            && is_file($canonicalFile)
            && $this->contains($canonicalRoot, $canonicalFile)
                ? $canonicalFile
                : null;
    }

    /**
     * 構文解析したクラスが、探していた完全修飾名のものか。PHP のクラス名は大文字小文字を区別しない。
     */
    public static function declares(NamespacedNameInterface $class, string $fqn): bool
    {
        return strcasecmp(ltrim((string) $class->getNamespacedName(), '\\'), ltrim($fqn, '\\')) === 0;
    }

    /** @return list<string> psr-4 プレフィックスを長い順に (同じ長さは対応表の順) */
    private function prefixesLongestFirst(): array
    {
        return $this->sortedPrefixes ??= self::longestFirst($this->psr4);
    }

    /**
     * @param array<string,list<string>> $psr4
     * @return list<string>
     */
    private static function longestFirst(array $psr4): array
    {
        $prefixes = array_map('strval', array_keys($psr4));
        $order = array_flip($prefixes);
        usort(
            $prefixes,
            static fn (string $a, string $b): int => [strlen($b), $order[$a]] <=> [strlen($a), $order[$b]],
        );

        return $prefixes;
    }

    private function contains(string $root, string $path): bool
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $root = $root === '' ? '/' : $root;
        $path = str_replace('\\', '/', $path);

        return $root === '/'
            ? str_starts_with($path, '/')
            : $path === $root || str_starts_with($path, $root . '/');
    }
}
