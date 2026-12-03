<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

/**
 * One declaration read by one side, in the form both sides are compared in.
 */
final readonly class Fact
{
    /**
     * @param string $resource identity both sides share (the class), so a URI spelling cannot split one resource
     * @param string $uri the URI as this side wrote it
     * @param string $key which declaration of the resource on this axis (method, rel, written target)
     * @param array<string,mixed> $payload what a finding shows for this side
     * @param bool $informational the other side cannot be expected to list it; counted, never a finding
     */
    public function __construct(
        public string $axis,
        public string $resource,
        public string $uri,
        public string $key,
        public array $payload,
        public string $source,
        public bool $informational = false,
    ) {
    }
}
