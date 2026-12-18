<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Link;

use PHPUnit\Framework\TestCase;
use Suzumaze\BearPhpactor\Semantic\Resource\Link\ParsedClassFiles;
use Suzumaze\BearPhpactor\Tests\Unit\Semantic\Resource\Support\CountingParser;

/**
 * The parse of a class file is kept while the file's text is the same, and only then, in a bounded number.
 */
final class ParsedClassFilesTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/bear-parsed-files-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0777, true));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testAFileWhoseTextIsUnchangedIsParsedOnce(): void
    {
        $parser = new CountingParser();
        $files = new ParsedClassFiles($parser);
        $file = $this->write('A', 'class A {}');

        $first = $files->read($file);
        $second = $files->read($file);

        self::assertNotNull($first);
        self::assertSame($first, $second);
        self::assertSame(1, $parser->parseCount);
        self::assertSame('Acme\\Probe\\A', (string) $first->class()?->getNamespacedName());
    }

    public function testATextThatChangedIsParsedAgainEvenWithTheSameSizeAndTime(): void
    {
        $parser = new CountingParser();
        $files = new ParsedClassFiles($parser);
        $file = $this->write('A', 'class A { const X = 1; }');
        $modified = filemtime($file);
        self::assertIsInt($modified);

        $before = $files->read($file);
        file_put_contents($file, str_replace('= 1', '= 2', (string) file_get_contents($file)));
        touch($file, $modified);
        $after = $files->read($file);

        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertNotSame($before, $after);
        self::assertStringContainsString('= 2', $after->source);
        self::assertSame(2, $parser->parseCount);
    }

    public function testAFileThatIsGoneOrNotPhpHoldsNothing(): void
    {
        $files = new ParsedClassFiles(new CountingParser());
        $notClass = $this->write('Plain', 'function plain(): void {}');

        self::assertNull($files->read($this->directory . '/Missing.php'));
        self::assertNull($files->read($notClass)?->class());
        self::assertNull($files->read($notClass)?->trait());
    }

    public function testATraitIsFoundInTheSameParse(): void
    {
        $parser = new CountingParser();
        $files = new ParsedClassFiles($parser);
        $file = $this->write('T', 'trait T {}');

        $parsed = $files->read($file);

        self::assertNotNull($parsed);
        self::assertNull($parsed->class());
        self::assertNotNull($parsed->trait());
        self::assertSame(1, $parser->parseCount);
    }

    public function testTheLeastRecentlyReadFileIsForgottenPastTheLimit(): void
    {
        $parser = new CountingParser();
        $files = new ParsedClassFiles($parser, maxFiles: 2);
        $one = $this->write('One', 'class One {}');
        $two = $this->write('Two', 'class Two {}');
        $three = $this->write('Three', 'class Three {}');

        $files->read($one);
        $files->read($two);
        $files->read($one);
        $files->read($three);
        self::assertSame(3, $parser->parseCount);

        // Two was the least recently read, and went; One stayed
        $files->read($one);
        self::assertLessThan(4, $parser->parseCount);
        $files->read($two);
        self::assertSame(4, $parser->parseCount);
    }

    public function testTheTotalTextKeptIsBounded(): void
    {
        $parser = new CountingParser();
        // each file is 40 bytes: two fit, three do not
        $files = new ParsedClassFiles($parser, maxBytes: 100);
        $a = $this->write('A', 'class A {}');
        $b = $this->write('B', 'class B {}');
        $c = $this->write('C', 'class C {}');
        self::assertSame(40, filesize($a));

        $files->read($a);
        $files->read($b);
        $files->read($c);
        self::assertSame(3, $parser->parseCount);

        // A, the least recently read, made room for C; B is still there
        $files->read($b);
        self::assertLessThan(4, $parser->parseCount);
        $files->read($a);
        self::assertSame(4, $parser->parseCount);
    }

    private function write(string $name, string $declaration): string
    {
        $file = $this->directory . '/' . $name . '.php';
        file_put_contents($file, "<?php\nnamespace Acme\\Probe;\n\n" . $declaration . "\n");

        return $file;
    }
}
