<?php

declare(strict_types=1);

/**
 * Parity check: this extension's output against `qr-graph dump`.
 *
 *   php tools/qr-graph-parity.php /path/to/bear-app /path/to/dump.jsonl
 *
 * BEAR.QueryRepositoryGraph (`qr-graph`) and this extension read the same source declarations statically:
 * qr-graph as the cache graph, the extension as the declarations. Where both report the same fact they must
 * agree, so a disagreement means one of them misreads the code. Take the dump from the same tree:
 *
 *   cd /path/to/bear-app && vendor/bin/qr-graph dump > dump.jsonl
 *
 * Output (stdout, JSONL): one line per finding
 *
 *   {"axis":"embed","uri":"…","side":"dump_only|extension_only|differs","dump":…,"extension":…,"source":"file:line"}
 *
 * and a last line `{"summary":{…}}` with, per axis, how many units were compared / agree / diff, and
 * `notExercised`: the axes (and dump fields) neither side has a single occurrence of, so that an empty axis
 * is not mistaken for an agreeing one. `notCompared` lists the dump fields the extension does not report,
 * with their count in the dump (`dependsOn`, for an extension that does not report `#[DependsOn]`), and what the
 * extension reports and the dump has no field for (`purgeAll`: how many `#[PurgeAll]` it found).
 *
 * Axes: node (the set of resources; every listed URI must also resolve back to its class), methods, cacheable
 * (the attribute is on both sides) with cacheableArguments (the arguments the extension reports as written, by
 * name), cacheableResponse, donutCache, httpCache (presence), embed (rel, the extension's target, template as
 * written), refresh and purge (explicit entries, compared on the written `uri`), collection
 * (`#[Link(rel: 'collection')]`, the extension's target), dependsOn (when the extension reports `#[DependsOn]`),
 * layout (the class attribute extending AbstractResourceLayout: its class, name and the rel and target of each
 * part, in order; the parts are not under `embed`, in the dump or here).
 * The summary's `axisNotes` say what each count is a count of.
 *
 * Resources are joined on the class the extension resolves a URI to, because qr-graph writes
 * `admin/action-redirect` where the extension lists `admin/actionRedirect`.
 *
 * Exit: 0 no findings, 1 findings, 2 the dump or the arguments cannot be used (an unsupported meta.version
 * included). The extension reads each resource once; expect seconds for a hundred.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;
use Suzumaze\BearPhpactor\Semantic\Resource\ResourceFactsQuery;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ExtensionFactsCollector;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ParityChecker;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\QrGraphDump;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\ResourceIdentity;
use Suzumaze\BearPhpactor\Tools\QrGraphParity\UnsupportedDump;

$usage = "usage: php tools/qr-graph-parity.php <app-root> <dump.jsonl>\n";
if (count($argv) !== 3) {
    fwrite(STDERR, $usage);
    exit(2);
}
[, $appRoot, $dumpFile] = $argv;
$root = realpath($appRoot);
if ($root === false || !is_dir($root)) {
    fwrite(STDERR, "not a directory: {$appRoot}\n" . $usage);
    exit(2);
}

try {
    $dump = QrGraphDump::fromFile($dumpFile);
} catch (UnsupportedDump $e) {
    fwrite(STDERR, 'qr-graph-parity: ' . $e->getMessage() . "\n");
    exit(2);
}

// The handler and the collector read through one facts query, as the language server wires it, so each
// resource is parsed once.
$facts = new ResourceFactsQuery();
$handler = new SemanticQueryHandler($root, resourceFactsQuery: $facts);
$progress = static function (int $done, int $total): void {
    if ($done === $total || $done % 50 === 0) {
        fwrite(STDERR, sprintf("qr-graph-parity: extension read %d/%d resources\n", $done, $total));
    }
};
$extension = (new ExtensionFactsCollector($handler, $root, $progress, $facts))->collect();
$report = (new ParityChecker())->compare($dump, $extension, new ResourceIdentity($handler));

echo $report->toJsonl();
exit($report->exitCode());
