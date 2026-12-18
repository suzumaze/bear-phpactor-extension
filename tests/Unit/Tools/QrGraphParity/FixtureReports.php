<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tests\Unit\Tools\QrGraphParity;

use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ExtensionFactsCollector;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ParityChecker;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\QrGraphDump;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ResourceIdentity;

/**
 * Runs the parity check on the QrGraphParity fixture app, the extension read once, the dump perturbed in memory.
 */
final class FixtureReports
{
    private const APP = __DIR__ . '/../../../Fixture/QrGraphParity';

    /** @var array<string,mixed>|null */
    private static ?array $extension = null;
    private static ?SemanticQueryHandler $handler = null;
    private static ?ResourceFactsQuery $facts = null;

    /**
     * @param (callable(array<string,array<string,mixed>>):array<string,array<string,mixed>>)|null $perturb
     *     receives the hand-written dump's resource rows keyed by uri and returns the rows to compare
     * @return array{findings:list<array<string,mixed>>,summary:array<string,mixed>}
     */
    public static function report(?callable $perturb = null): array
    {
        $handler = self::handler();
        self::$extension ??= (new ExtensionFactsCollector(
            $handler,
            (string) realpath(self::APP),
            null,
            self::$facts,
        ))->collect();

        $dump = QrGraphDump::fromJsonl(self::jsonl($perturb));
        $report = (new ParityChecker())->compare($dump, self::$extension, new ResourceIdentity($handler));

        $lines = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", rtrim($report->toJsonl())),
        );
        $summary = array_pop($lines);

        return ['findings' => $lines, 'summary' => $summary['summary']];
    }

    /** @param (callable(array<string,array<string,mixed>>):array<string,array<string,mixed>>)|null $perturb */
    public static function jsonl(?callable $perturb = null): string
    {
        $lines = file(self::APP . '/dump.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertLines($lines);
        $meta = array_shift($lines);
        $rows = [];
        foreach ($lines as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $rows[$row['uri']] = $row;
        }
        if ($perturb !== null) {
            $rows = $perturb($rows);
        }

        return $meta . "\n" . implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $rows,
        )) . "\n";
    }

    /** @phpstan-assert list<string> $lines */
    private static function assertLines(array|false $lines): void
    {
        if ($lines === false || $lines === []) {
            throw new \RuntimeException('the fixture dump is missing');
        }
    }

    private static function handler(): SemanticQueryHandler
    {
        self::$facts ??= new ResourceFactsQuery();

        return self::$handler ??= new SemanticQueryHandler(
            (string) realpath(self::APP),
            resourceFactsQuery: self::$facts,
        );
    }
}
