<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

/** The findings of one comparison and the summary line that closes them. */
final class ParityReport
{
    /**
     * @param list<array<string,mixed>> $findings
     * @param array<string,mixed> $summary
     */
    public function __construct(
        public readonly array $findings,
        public readonly array $summary,
    ) {
    }

    public function exitCode(): int
    {
        return $this->findings === [] ? 0 : 1;
    }

    /** One finding per line, then `{"summary":...}` */
    public function toJsonl(): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $lines = [];
        foreach ($this->findings as $finding) {
            $lines[] = json_encode($finding, $flags);
        }
        $lines[] = json_encode(['summary' => $this->summary], $flags);

        return implode("\n", $lines) . "\n";
    }
}
