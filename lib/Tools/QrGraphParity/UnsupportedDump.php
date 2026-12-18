<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

use RuntimeException;

/** The file is not a `qr-graph dump` this check can read: wrong version, not JSONL, or a malformed line. */
final class UnsupportedDump extends RuntimeException
{
}
