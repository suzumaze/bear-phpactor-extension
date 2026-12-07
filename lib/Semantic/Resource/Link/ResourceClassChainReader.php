<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node\ClassBaseClause;
use Microsoft\PhpParser\Node\DelimitedList;
use Microsoft\PhpParser\Node\MethodDeclaration;
use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\Statement\TraitDeclaration;
use Microsoft\PhpParser\Node\TraitUseClause;
use Microsoft\PhpParser\Parser;
use Suzumaze\BearPhpactor\Resource\Model\Project;
use Suzumaze\BearPhpactor\Semantic\Di\Composition\ParserNodes;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;
use Suzumaze\BearPhpactor\Util\ClassNameResolution;
use Suzumaze\BearPhpactor\Util\ConstantHolders;
use Suzumaze\BearPhpactor\Util\PhpClassDeclaration;
use Suzumaze\BearPhpactor\Util\ResourceObjectInheritance;

/**
 * リソースクラスの継承の連鎖を、プロジェクトの psr-4 対応表でファイルに解決しながら読む。
 *
 * 1回の問い合わせの間だけ使う。同じファイルは1度しか構文解析しない。読んだファイルは
 * すべて workspace の範囲内かを確かめ、`files()` に残す (出典として返すため)。
 *
 * 読もうとして見つからなかった名前 (`unresolvedNames()`) と、見つかったが使えなかったファイルも
 * 控えておく。結果を覚えておく側が、後からそのファイルが現れた・直ったことに気づくため
 * (`dependencies()`)。
 */
final class ResourceClassChainReader implements ConstantHolders
{
    private const MAX_PHP_BYTES = 2097152;
    private const MAX_DEPTH = 20;
    /** トレイトの中のトレイトを辿る深さの上限 */
    private const MAX_TRAIT_DEPTH = 8;
    private const RESOURCE_OBJECT = 'BEAR\Resource\ResourceObject';

    /** @var array<string,ChainClass|null> */
    private array $classes = [];

    /** @var array<string,ResourceClassChain> */
    private array $chains = [];

    /**
     * 連鎖として読んだクラス (Resource 自身とその親)。小文字の完全修飾名 => クラス。同じ名前を別のファイルが名乗った
     * (autoload-dev が同じ名前空間を tests/ のファイルに向ける、など) ときは false で、その名前は PSR-4 に任せる。
     *
     * @var array<string,ChainClass|false>
     */
    private array $chained = [];

    /** @var array<string,string> workspace からの相対パス => 絶対パス (構文解析できたもの) */
    private array $files = [];

    /** @var array<string,true> 絶対パス (見つかったが使えなかったものも含む) */
    private array $dependencies = [];

    /** @var array<string,true> ファイルに解決できなかった完全修飾名 */
    private array $unresolved = [];

    /** @var array<string,string> ファイルに解決できた完全修飾名 => 絶対パス (名前から引いたものだけ。連鎖の起点は含まない) */
    private array $resolved = [];

    /** @var array<string,array{reason:string,name:string}|null> トレイトの完全修飾名 => 問題 */
    private array $traits = [];

    /** @var array<string,TraitDeclaration|null> トレイトの完全修飾名 => 構文解析したトレイト (読めなければ null) */
    private array $traitDeclarations = [];

    private ResourceObjectInheritance $inheritance;

    public function __construct(
        private WorkspaceContext $workspace,
        ?Project $project,
        private Parser $parser = new Parser(),
    ) {
        $this->inheritance = new ResourceObjectInheritance(
            $project?->root() ?? $workspace->root(),
            $project?->psr4() ?? [],
        );
    }

    public function chain(ResourceResolution $resource): ResourceClassChain
    {
        $key = $resource->file . "\0" . $resource->fqn;
        if (isset($this->chains[$key])) {
            return $this->chains[$key];
        }

        return $this->chains[$key] = $this->walk($this->read($resource->file, $resource->fqn));
    }

    /**
     * 呼び出し側が先に読んで構文解析したリソースクラスから連鎖を作る。もう一度解析しないため。
     */
    public function startChain(
        string $fqn,
        string $file,
        string $relative,
        string $source,
        ClassDeclaration $declaration,
    ): ResourceClassChain {
        return $this->chainFrom(new ChainClass(
            $fqn,
            $file,
            $relative,
            $source,
            $declaration,
            $this->traitNames($declaration) !== [],
        ));
    }

    /**
     * 構文解析済みのリソースクラスから連鎖を作る。呼び出し側が先にそのファイルを読んでいて、
     * もう一度解析したくないとき。
     */
    public function chainFrom(ChainClass $first): ResourceClassChain
    {
        $this->classes[$first->file] = $first;
        $this->files[$first->relative] = $first->file;
        $this->dependencies[$first->file] = true;

        return $this->walk($first);
    }

    private function chained(ChainClass $class): void
    {
        $name = strtolower($class->fqn);
        $known = $this->chained[$name] ?? null;
        if ($known === null) {
            $this->chained[$name] = $class;
        } elseif ($known !== false && $known->file !== $class->file) {
            $this->chained[$name] = false;
        }
    }

    /**
     * 読んだファイルの workspace からの相対パス。
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = array_keys($this->files);
        sort($files);

        return $files;
    }

    /**
     * 結果の元になったファイルの絶対パス。結果を覚えておくなら、これらの変更を見張る。
     *
     * @return list<string>
     */
    public function dependencies(): array
    {
        $files = array_keys($this->dependencies);
        sort($files);

        return $files;
    }

    /**
     * ファイルに解決できなかった親クラス・トレイトの完全修飾名。後から psr-4 の下に現れるかもしれない。
     *
     * @return list<string>
     */
    public function unresolvedNames(): array
    {
        $names = array_keys($this->unresolved);
        sort($names);

        return $names;
    }

    /**
     * 名前から引いてファイルに解決できた親クラス・トレイト・定数のクラスの、完全修飾名 => 絶対パス。
     * 後から psr-4 のより長いプレフィックスの下に同じ名前のファイルができると、Composer はそちらを読む。
     * 結果を覚えておく側が、今も同じファイルに解決されるかを確かめるために使う。
     *
     * @return array<string,string>
     */
    public function resolvedNames(): array
    {
        $names = $this->resolved;
        ksort($names);

        return $names;
    }

    /** 解決できなかった名前が、今はファイルになっているか確かめるために使う */
    public function inheritance(): ResourceObjectInheritance
    {
        return $this->inheritance;
    }

    /**
     * クラスが使うトレイトの完全修飾名。
     *
     * @return list<string>
     */
    public function traitNames(ClassDeclaration|TraitDeclaration $class): array
    {
        $names = [];
        foreach ($this->useClauses($class) as $clause) {
            array_push($names, ...$this->clauseNames($clause));
        }

        return $names;
    }

    /** @return list<TraitUseClause> */
    private function useClauses(ClassDeclaration|TraitDeclaration $class): array
    {
        $members = $class instanceof ClassDeclaration
            ? $class->classMembers->classMemberDeclarations
            : $class->traitMembers->traitMemberDeclarations;

        return array_values(array_filter($members, static fn ($member): bool => $member instanceof TraitUseClause));
    }

    /** @return list<string> */
    private function clauseNames(TraitUseClause $clause): array
    {
        $list = ParserNodes::optional($clause->traitNameList);
        if (!$list instanceof DelimitedList) {
            return [];
        }
        $names = [];
        foreach ($list->getElements() as $name) {
            $resolved = $name instanceof QualifiedName ? ClassNameResolution::resolve($name) : null;
            if ($resolved !== null) {
                $names[] = $resolved;
            }
        }

        return $names;
    }

    /** `use T { ... }`: `as` and `insteadof` can give a trait's method any name, `onGet` included */
    private function hasAdaptation(TraitUseClause $clause): bool
    {
        return ParserNodes::text($clause->semicolonOrOpenBrace, $clause->getFileContents()) === '{';
    }

    /**
     * 連鎖のクラスが使うトレイトのうち、`on*` メソッドの一覧が信用できなくなる理由があれば最初の1つ。
     *
     * `trait_not_read`: トレイトをファイルにできなかった。`trait_declares_resource_method`: トレイトが
     * `on*` メソッドを宣言している (使うクラスのメソッドとして働くが、ここでは読まない)。
     * `trait_adaptation`: `use T { helper as onGet; }` のように `as` / `insteadof` の組み換えがある。
     * トレイトのメソッドに `on*` の名前を付けられるので、トレイトが `on*` を宣言していなくても、
     * 使うクラスの `onGet()` が何かは分からない (組み換えの中身までは読まない)。名前は組み換えられたトレイト。
     * 注入のためのトレイトのように `on*` を持たず、組み換えもないものは問題にならない。
     *
     * @return array{reason:string,name:string}|null
     */
    public function traitProblem(ChainClass $class): ?array
    {
        return $this->useProblem($class->declaration, 0);
    }

    /**
     * クラスまたはトレイトの `use` のうち、最初の問題。トレイトの問題はトレイトごとに覚えるが、`use` の組み換えは
     * それを書いた側のものなので、ここで見る。
     *
     * @return array{reason:string,name:string}|null
     */
    private function useProblem(ClassDeclaration|TraitDeclaration $holder, int $depth): ?array
    {
        foreach ($this->useClauses($holder) as $clause) {
            $names = $this->clauseNames($clause);
            foreach ($names as $name) {
                $problem = $this->traitState($name, $depth);
                if ($problem !== null) {
                    return $problem;
                }
            }
            if ($this->hasAdaptation($clause)) {
                return ['reason' => 'trait_adaptation', 'name' => $names[0] ?? ''];
            }
        }

        return null;
    }

    /**
     * @return array{reason:string,name:string}|null
     */
    private function traitState(string $fqn, int $depth): ?array
    {
        if (array_key_exists($fqn, $this->traits)) {
            return $this->traits[$fqn];
        }
        $this->traits[$fqn] = null;
        $problem = $this->readTrait($fqn, $depth);

        return $this->traits[$fqn] = $problem;
    }

    /**
     * @return array{reason:string,name:string}|null
     */
    private function readTrait(string $fqn, int $depth): ?array
    {
        $trait = $this->traitNamed($fqn);
        if (!$trait instanceof TraitDeclaration) {
            return ['reason' => 'trait_not_read', 'name' => $fqn];
        }

        foreach ($trait->traitMembers->traitMemberDeclarations as $member) {
            if ($member instanceof MethodDeclaration && ResourceClassChain::isResourceMethod($member)) {
                return ['reason' => 'trait_declares_resource_method', 'name' => $fqn];
            }
        }
        if ($depth >= self::MAX_TRAIT_DEPTH) {
            return ['reason' => 'trait_not_read', 'name' => $fqn];
        }

        return $this->useProblem($trait, $depth + 1);
    }

    /** トレイトを PSR-4 / Composer のマップでファイルにして構文解析する。読めなければ null */
    public function traitNamed(string $fqn): ?TraitDeclaration
    {
        if (array_key_exists($fqn, $this->traitDeclarations)) {
            return $this->traitDeclarations[$fqn];
        }
        $this->traitDeclarations[$fqn] = null;

        $file = $this->fileFor($fqn);
        if ($file === null) {
            return null;
        }
        $path = $this->workspace->accessPolicy()->inspectExisting($file);
        if ($path->value === null) {
            return null;
        }
        $this->dependencies[$path->value->absolute] = true;
        $source = @file_get_contents($path->value->absolute, false, null, 0, self::MAX_PHP_BYTES + 1);
        if ($source === false || strlen($source) > self::MAX_PHP_BYTES) {
            return null;
        }
        $trait = PhpClassDeclaration::findTraitInSource($source, $path->value->absolute, $this->parser);
        if (!$trait instanceof TraitDeclaration || !ResourceObjectInheritance::declares($trait, $fqn)) {
            return null;
        }
        $this->files[$path->value->relative] = $path->value->absolute;

        return $this->traitDeclarations[$fqn] = $trait;
    }

    /**
     * クラスを読む。親の連鎖は辿らない。読めなければ null (インターフェースや enum のファイルも、クラスではないので null)。
     *
     * 連鎖として読んだクラス (Resource 自身とその親) は、そのとき読んだファイルのまま答える。名前から PSR-4 で
     * 引き直すと、autoload-dev が同じ名前空間を tests/ に向けているときに別のファイルのクラスが返り、Resource
     * の `self::SRC` がテスト用の複製の値になる。それ以外のクラスは PSR-4 / Composer のマップでファイルにする。
     */
    public function readClass(string $fqn): ?ChainClass
    {
        $fqn = ltrim($fqn, '\\');
        $chained = $this->chained[strtolower($fqn)] ?? null;
        if ($chained instanceof ChainClass) {
            return $chained;
        }
        $file = $this->fileFor($fqn);
        if ($file === null) {
            return null;
        }

        return $this->read($file, $fqn, true);
    }

    /** 名前をファイルにする。引けた先も引けなかったことも、結果を覚える側のために控える */
    private function fileFor(string $fqn): ?string
    {
        $file = $this->inheritance->fileForFqn($fqn);
        if ($file === null) {
            $this->unresolved[$fqn] = true;
        } else {
            $this->resolved[$fqn] = $file;
        }

        return $file;
    }

    public function classNamed(string $fqn): ?ClassDeclaration
    {
        return $this->readClass($fqn)?->declaration;
    }

    private function walk(?ChainClass $first): ResourceClassChain
    {
        $classes = [];
        $missingParent = null;
        $visited = [];
        $class = $first;
        while ($class !== null) {
            $classes[] = $class;
            $this->chained($class);
            $visited[strtolower($class->fqn)] = true;
            $parent = $this->parentName($class->declaration);
            if ($parent === null || $parent === self::RESOURCE_OBJECT) {
                break;
            }
            if (count($classes) >= self::MAX_DEPTH) {
                $missingParent = $parent;
                break;
            }
            $cycle = isset($visited[strtolower($parent)]);
            $file = $cycle ? null : $this->fileFor($parent);
            $class = $file === null ? null : $this->read($file, $parent, true);
            if ($class === null) {
                $missingParent = $parent;
            }
        }

        return new ResourceClassChain($classes, $missingParent !== null || $classes === [], $missingParent);
    }

    /**
     * @param bool $mustDeclare the file was found for this name, so it has to declare that class
     */
    private function read(string $file, string $fqn, bool $mustDeclare = false): ?ChainClass
    {
        $path = $this->workspace->accessPolicy()->inspectExisting($file);
        if ($path->value === null) {
            return null;
        }
        $key = $path->value->absolute;
        $this->dependencies[$key] = true;
        if (array_key_exists($key, $this->classes)) {
            $cached = $this->classes[$key];
            if ($cached !== null && $mustDeclare && strcasecmp($cached->fqn, $fqn) !== 0) {
                return null;
            }

            return $cached;
        }

        $source = @file_get_contents($key, false, null, 0, self::MAX_PHP_BYTES + 1);
        if ($source === false || strlen($source) > self::MAX_PHP_BYTES) {
            return $this->classes[$key] = null;
        }
        $declaration = PhpClassDeclaration::findInSource($source, $key, $this->parser);
        if (!$declaration instanceof ClassDeclaration) {
            return $this->classes[$key] = null;
        }
        if ($mustDeclare && !ResourceObjectInheritance::declares($declaration, $fqn)) {
            // The file stands where PSR-4 says the class is, yet declares another one.
            return null;
        }
        $this->files[$path->value->relative] = $key;

        return $this->classes[$key] = new ChainClass(
            $fqn,
            $key,
            $path->value->relative,
            $source,
            $declaration,
            $this->traitNames($declaration) !== [],
        );
    }

    /** 親クラスの完全修飾名。親が無ければ null */
    public function parentName(ClassDeclaration $class): ?string
    {
        $clause = ParserNodes::optional($class->classBaseClause);
        $base = $clause instanceof ClassBaseClause ? ParserNodes::optional($clause->baseClass) : null;
        if (!$base instanceof QualifiedName) {
            return null;
        }
        return ClassNameResolution::resolve($base);
    }
}
