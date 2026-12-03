<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class QrGraphParityToolTest extends TestCase
{
    private const APP = __DIR__ . '/../Fixture/QrGraphParity';

    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        foreach ($this->temporary as $file) {
            @unlink($file);
        }
    }

    public function testAgreementExitsZeroAndEndsWithTheSummary(): void
    {
        [$exit, $stdout, $stderr] = $this->execute([self::APP, self::APP . '/dump.jsonl']);

        self::assertSame(0, $exit, $stderr);
        $lines = explode("\n", rtrim($stdout));
        self::assertCount(1, $lines);
        $summary = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR)['summary'];
        self::assertSame(9, $summary['axes']['node']['agree']);
        self::assertSame(['layout', 'dependsOn'], $summary['notExercised']);
        self::assertStringContainsString('extension read 9/9 resources', $stderr);
    }

    public function testADisagreementExitsOneAndPrintsTheFindingBeforeTheSummary(): void
    {
        $dump = $this->dumpWith(static function (array $rows): array {
            $rows['app://self/product']['cacheable']['expirySecond'] = 31;

            return $rows;
        });

        [$exit, $stdout] = $this->execute([self::APP, $dump]);

        self::assertSame(1, $exit);
        $lines = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", rtrim($stdout)),
        );
        self::assertCount(2, $lines);
        self::assertSame('cacheableArguments', $lines[0]['axis']);
        self::assertSame('app://self/product', $lines[0]['uri']);
        self::assertSame('differs', $lines[0]['side']);
        self::assertSame(1, $lines[1]['summary']['axes']['cacheableArguments']['diff']);
    }

    public function testADumpOfAnotherVersionIsRefusedBeforeTheExtensionRuns(): void
    {
        $contents = (string) file_get_contents(self::APP . '/dump.jsonl');
        $dump = $this->temporary(str_replace('"version":7', '"version":6', $contents));

        [$exit, $stdout, $stderr] = $this->execute([self::APP, $dump]);

        self::assertSame(2, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('meta.version is 6: only version 7 is supported', $stderr);
        self::assertStringNotContainsString('extension read', $stderr);
    }

    public function testMissingArgumentsAndAnUnknownApplicationExitTwo(): void
    {
        [$exit, , $stderr] = $this->execute([self::APP]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('usage:', $stderr);

        [$exit, , $stderr] = $this->execute([self::APP . '/nowhere', self::APP . '/dump.jsonl']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('not a directory', $stderr);
    }

    /**
     * @param list<string> $arguments
     * @return array{int,string,string}
     */
    private function execute(array $arguments): array
    {
        $root = dirname(__DIR__, 2);
        $process = proc_open(
            [PHP_BINARY, $root . '/tools/qr-graph-parity.php', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @param callable(array<string,array<string,mixed>>):array<string,array<string,mixed>> $perturb */
    private function dumpWith(callable $perturb): string
    {
        $lines = file(self::APP . '/dump.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        $meta = array_shift($lines);
        $rows = [];
        foreach ($lines as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $rows[$row['uri']] = $row;
        }
        $rows = $perturb($rows);

        return $this->temporary($meta . "\n" . implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $rows,
        )) . "\n");
    }

    private function temporary(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'qr-graph-parity');
        self::assertIsString($file);
        file_put_contents($file, $contents);
        $this->temporary[] = $file;

        return $file;
    }
}
