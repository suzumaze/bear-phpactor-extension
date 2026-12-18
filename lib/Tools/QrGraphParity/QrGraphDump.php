<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

/**
 * One `qr-graph dump` (JSONL): a `meta` line, then one line per resource.
 *
 * Refuses everything but meta.version 7. An older or newer dump has other fields,
 * and comparing it with this reading would report the reading's gaps as disagreements.
 */
final class QrGraphDump
{
    public const VERSION = 7;

    /**
     * @param array<string,mixed> $meta
     * @param array<string,array<string,mixed>> $resources keyed by the dump's `uri`
     */
    private function __construct(
        public readonly array $meta,
        public readonly array $resources,
    ) {
    }

    public static function fromFile(string $path): self
    {
        $jsonl = @file_get_contents($path);
        if ($jsonl === false) {
            throw new UnsupportedDump(sprintf('cannot read the dump: %s', $path));
        }

        return self::fromJsonl($jsonl);
    }

    public static function fromJsonl(string $jsonl): self
    {
        $lines = preg_split('/\R/', rtrim($jsonl, "\r\n"));
        if ($lines === false || $lines === [''] || $lines === []) {
            throw new UnsupportedDump('the dump is empty: its first line must be `meta` with version 7');
        }

        $first = self::decode($lines[0], 1);
        $meta = $first['meta'] ?? null;
        if (!is_array($meta)) {
            throw new UnsupportedDump('the first line of the dump is not `meta`: expected a qr-graph dump, version 7');
        }
        if (($meta['version'] ?? null) !== self::VERSION) {
            throw new UnsupportedDump(sprintf(
                'dump meta.version is %s: only version %d is supported',
                json_encode($meta['version'] ?? null, JSON_UNESCAPED_SLASHES),
                self::VERSION,
            ));
        }

        $resources = [];
        foreach (array_slice($lines, 1, null, true) as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $resource = self::decode($line, $index + 1);
            $uri = $resource['uri'] ?? null;
            if (!is_string($uri) || !is_string($resource['source'] ?? null)) {
                throw new UnsupportedDump(sprintf('dump line %d has no `uri` and `source`', $index + 1));
            }
            if (isset($resources[$uri])) {
                throw new UnsupportedDump(sprintf('dump line %d repeats the resource %s', $index + 1, $uri));
            }
            $resources[$uri] = $resource;
        }

        return new self($meta, $resources);
    }

    /** @return array<string,mixed> */
    private static function decode(string $line, int $number): array
    {
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            throw new UnsupportedDump(sprintf('dump line %d is not a JSON object', $number));
        }

        return $decoded;
    }
}
