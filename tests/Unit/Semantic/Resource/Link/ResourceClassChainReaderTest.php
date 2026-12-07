<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Link;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Resource\Model\Project;
use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ResourceClassChainReader;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;
use Suzumaze\BearPhpactor\Semantic\Workspace\WorkspaceContext;

/**
 * Which file a class name stands for while a chain is read: the classes of the chain are the ones already read,
 * the others are what the project's PSR-4 map says.
 */
final class ResourceClassChainReaderTest extends TestCase
{
    private const SHADOWED = "<?php\nnamespace Acme\\App\\Resource\\Page;\n\n"
        . "use BEAR\\Resource\\ResourceObject;\n\nclass Shadowed extends ResourceObject\n{\n"
        . "    public const SRC = '%s';\n}\n";

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            $this->removeTree($this->root);
        }
    }

    public function testAClassOfTheChainIsAnsweredFromTheFileTheChainWasReadFrom(): void
    {
        $workspace = $this->shadowedProject();
        $reader = $this->reader($workspace);

        $reader->chain($this->resolution($workspace, 'src'));

        // PSR-4 alone would name the fake, whose prefix is the longer one
        self::assertSame('tests/Fake/Resource/Page/Shadowed.php', $this->psr4Answer($workspace));
        $class = $reader->readClass(self::fqn());
        self::assertNotNull($class);
        self::assertSame('src/Resource/Page/Shadowed.php', $class->relative);
        self::assertSame(
            $class->declaration,
            $reader->classNamed(strtolower(self::fqn())),
            'class names compare without regard to case',
        );
    }

    public function testAClassTwoChainsOfOneReaderBothClaimIsLeftToPsr4(): void
    {
        $workspace = $this->shadowedProject();
        $reader = $this->reader($workspace);

        $reader->chain($this->resolution($workspace, 'src'));
        $reader->chain($this->resolution($workspace, 'tests/Fake'));

        // neither of two files that stand for one name is the answer for the name
        self::assertSame('tests/Fake/Resource/Page/Shadowed.php', $reader->readClass(self::fqn())?->relative);
    }

    private function shadowedProject(): WorkspaceContext
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/bear-chain-reader-' . bin2hex(random_bytes(8));
        foreach (['src/Resource/Page', 'tests/Fake/Resource/Page'] as $directory) {
            self::assertTrue(mkdir($this->root . '/' . $directory, 0777, true));
        }
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Acme\\App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Acme\\App\\Resource\\Page\\' => 'tests/Fake/Resource/Page']],
        ]));
        file_put_contents(
            $this->root . '/src/Resource/Page/Shadowed.php',
            sprintf(self::SHADOWED, 'page://self/header'),
        );
        file_put_contents(
            $this->root . '/tests/Fake/Resource/Page/Shadowed.php',
            sprintf(self::SHADOWED, 'page://self/footer'),
        );
        $workspace = WorkspaceContext::fromRoot($this->root)->value;
        self::assertInstanceOf(WorkspaceContext::class, $workspace);

        return $workspace;
    }

    private function reader(WorkspaceContext $workspace): ResourceClassChainReader
    {
        return new ResourceClassChainReader($workspace, Project::fromRoot($workspace->root()));
    }

    private function resolution(WorkspaceContext $workspace, string $directory): ResourceResolution
    {
        $uri = ResourceUri::fromString('page://self/shadowed');
        self::assertNotNull($uri);

        return new ResourceResolution(
            $uri,
            $workspace->root() . '/' . $directory . '/Resource/Page/Shadowed.php',
            self::fqn(),
        );
    }

    private function psr4Answer(WorkspaceContext $workspace): string
    {
        $inheritance = $this->reader($workspace)->inheritance();
        $file = $inheritance->fileForFqn(self::fqn());
        self::assertNotNull($file);

        return substr($file, strlen($workspace->root()) + 1);
    }

    private static function fqn(): string
    {
        return 'Acme\\App\\Resource\\Page\\Shadowed';
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
