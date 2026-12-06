<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Node\ClassBaseClause;
use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\Node\Statement\ClassDeclaration;
use Microsoft\PhpParser\Node\TraitUseClause;
use Microsoft\PhpParser\Parser;
use Suzumaze\BearPhpactor\Resource\Model\Project;
use Suzumaze\BearPhpactor\Semantic\Di\Composition\ParserNodes;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;
use Suzumaze\BearPhpactor\Util\PhpClassDeclaration;
use Suzumaze\BearPhpactor\Util\ResourceObjectInheritance;

/**
 * リソースクラスの継承の連鎖を、プロジェクトの psr-4 対応表でファイルに解決しながら読む。
 *
 * 1回の問い合わせの間だけ使う。同じファイルは1度しか構文解析しない。読んだファイルは
 * すべて workspace の範囲内かを確かめ、`files()` に残す (出典として返すため)。
 */
final class ResourceClassChainReader
{
    private const MAX_PHP_BYTES = 2097152;
    private const MAX_DEPTH = 20;
    private const RESOURCE_OBJECT = 'BEAR\Resource\ResourceObject';

    /** @var array<string,ChainClass|null> */
    private array $classes = [];

    /** @var array<string,ResourceClassChain> */
    private array $chains = [];

    /** @var array<string,true> workspace からの相対パス */
    private array $files = [];

    private ResourceObjectInheritance $inheritance;

    public function __construct(
        private WorkspaceContext $workspace,
        Project $project,
        private Parser $parser = new Parser(),
    ) {
        $this->inheritance = new ResourceObjectInheritance($project->root(), $project->psr4());
    }

    public function chain(ResourceResolution $resource): ResourceClassChain
    {
        $key = $resource->file . "\0" . $resource->fqn;
        if (isset($this->chains[$key])) {
            return $this->chains[$key];
        }

        $classes = [];
        $parentNotRead = false;
        $visited = [];
        $class = $this->read($resource->file, $resource->fqn);
        while ($class !== null && count($classes) < self::MAX_DEPTH) {
            $classes[] = $class;
            $visited[$class->fqn] = true;
            $parent = $this->parentName($class->declaration);
            if ($parent === null || $parent === self::RESOURCE_OBJECT) {
                break;
            }
            $file = isset($visited[$parent]) ? null : $this->inheritance->fileForFqn($parent);
            $class = $file === null ? null : $this->read($file, $parent, true);
            if ($class === null) {
                $parentNotRead = true;
            }
        }

        return $this->chains[$key] = new ResourceClassChain($classes, $parentNotRead || $classes === []);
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
     * @param bool $mustDeclare the file was found for this name, so it has to declare that class
     */
    private function read(string $file, string $fqn, bool $mustDeclare = false): ?ChainClass
    {
        $path = $this->workspace->accessPolicy()->inspectExisting($file);
        if ($path->value === null) {
            return null;
        }
        $key = $path->value->absolute;
        if (array_key_exists($key, $this->classes)) {
            return $this->classes[$key];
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
            // The file stands where PSR-4 says the class is, yet declares another one. Not cached by file: the
            // same file read for its own name below is fine.
            return null;
        }
        $this->files[$path->value->relative] = true;

        return $this->classes[$key] = new ChainClass(
            $fqn,
            $key,
            $path->value->relative,
            $source,
            $declaration,
            $this->usesTraits($declaration),
        );
    }

    private function parentName(ClassDeclaration $class): ?string
    {
        $clause = ParserNodes::optional($class->classBaseClause);
        $base = $clause instanceof ClassBaseClause ? ParserNodes::optional($clause->baseClass) : null;
        if (!$base instanceof QualifiedName) {
            return null;
        }
        $resolved = $base->getResolvedName();

        return $resolved === null ? null : ltrim((string) $resolved, '\\');
    }

    private function usesTraits(ClassDeclaration $class): bool
    {
        foreach ($class->classMembers->classMemberDeclarations as $member) {
            if ($member instanceof TraitUseClause) {
                return true;
            }
        }

        return false;
    }
}
