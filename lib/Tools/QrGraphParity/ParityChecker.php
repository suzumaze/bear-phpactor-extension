<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

/**
 * Compares what the extension reports with what `qr-graph dump` reports, axis by axis, in both directions.
 *
 * Both read the same source declarations. Where both state the same fact they must agree; a difference is one
 * of them misreading the code. Each axis compares facts (a class has a method, a rel embeds a target, an
 * argument was written with a value), never qr-graph's reading of them: no default is hardcoded, and the
 * dump's implicit purge of `onGet` is used only for the fact that the class has an `onGet()`.
 */
final class ParityChecker
{
    /** Order of the axes in the report */
    public const AXES = [
        'node',
        'nodeRoundTrip',
        'methods',
        'cacheable',
        'cacheableArguments',
        'cacheableResponse',
        'donutCache',
        'httpCache',
        'embed',
        'refresh',
        'purge',
        'collection',
        'dependsOn',
        'layout',
    ];

    /** What each axis compares; the summary carries these so no count is read as more than it is */
    private const NOTES = [
        'node' => 'the set of resources, joined on the class resolveResource gives the URI, never on its spelling',
        'nodeRoundTrip' => 'each URI the extension lists resolves, by resolveResource, back to its class',
        'methods' => 'a method the dump lists must exist, and a method the extension finds a listing declaration on '
            . 'must be listed; an extension method qr-graph would not list is unobservable, not a disagreement',
        'cacheable' => '#[Cacheable] is on the class on both sides; its arguments are cacheableArguments',
        'cacheableArguments' => 'arguments written by name, against the dump field of the same name; a written '
            . 'argument that cannot be compared is counted and listed under notCompared, and never agrees',
        'cacheableResponse' => '#[CacheableResponse] on the class, or on the same method',
        'donutCache' => '#[DonutCache] on the class',
        'httpCache' => '#[HttpCache] on the class against the dump field; the value is not compared, and '
            . '#[NoHttpCache], which the dump also reports there, is not reported by the extension',
        'embed' => 'the target is the extension\'s own resolution; the template is compared only when src is '
            . 'written by name as a full URI, or as constants the extension evaluated to one',
        'refresh' => 'compared on the written uri argument (by name, a full URI, or constants evaluated to one); '
            . 'the extension does not resolve it',
        'purge' => 'compared on the written uri argument (by name, a full URI, or constants evaluated to one); '
            . 'the extension does not resolve it',
        'collection' => 'the target is the extension\'s own resolution of the onGet #[Link(rel: \'collection\')]',
        'dependsOn' => 'onGet only; compared on the written uri argument (by name, a full URI, or constants '
            . 'evaluated to one); the extension does not resolve it',
        'layout' => 'the class attribute extending AbstractResourceLayout: its class, its name and the rel and '
            . 'target of each part of EMBED, in order (parts are not under embed, in the dump or here); the '
            . 'extension finds it on a resource with an onGet() only, as qr-graph does, and a layout it cannot '
            . 'read completely is counted under writtenArgumentsNotComparable, never as agreeing',
    ];

    /**
     * @param array<string,mixed> $extension the ExtensionFactsCollector result
     * @param callable(string):?string $identity the class a resource URI resolves to, or null
     */
    public function compare(QrGraphDump $dump, array $extension, callable $identity): ParityReport
    {
        $fromDump = (new DumpProjection())->project($dump, $identity);
        $fromExtension = (new ExtensionProjection())->project($extension, $identity);
        $supportsDependsOn = $fromExtension['supports']['dependsOn'];

        $sameKeyInDump = 0;
        $sameKeyInExtension = 0;
        $dumpFacts = $this->index($fromDump['facts'], $sameKeyInDump);
        $extensionFacts = $this->index($fromExtension['facts'], $sameKeyInExtension);
        $matched = array_intersect_key($dumpFacts['node'] ?? [], $extensionFacts['node'] ?? []);

        $run = new ParityRun($identity, $fromExtension['unreadable']);
        foreach (self::AXES as $axis) {
            if ($axis === 'cacheableArguments' || ($axis === 'dependsOn' && !$supportsDependsOn)) {
                continue;
            }
            if ($axis === 'nodeRoundTrip') {
                $run->roundTrip($extension['resources']);
                continue;
            }
            $run->axis(
                $axis,
                $dumpFacts[$axis] ?? [],
                $extensionFacts[$axis] ?? [],
                $axis === 'node' ? null : $matched,
            );
            if ($axis === 'node') {
                $run->duplicateDumpNodes($fromDump['duplicates']);
                $run->duplicateExtensionListings($extension['duplicates'] ?? []);
            }
        }
        foreach ($extension['errors'] as $error) {
            $run->error($error);
        }

        $fromDump['skipped']['declarationsSharingAKeyInTheDump'] = $sameKeyInDump;
        $fromExtension['skipped']['declarationsSharingAKeyInTheExtension'] = $sameKeyInExtension;

        return new ParityReport($run->findings(), $this->summary(
            $dump,
            $extension,
            $fromDump,
            $fromExtension,
            $dumpFacts,
            $extensionFacts,
            $run,
        ));
    }

    /**
     * The first of two declarations with one key stands for both (the same rel embedded twice, the same target
     * purged twice); how many were folded is counted, never silent.
     *
     * @param list<Fact> $facts
     * @return array<string,array<string,array<string,Fact>>> axis => resource => key => fact
     */
    private function index(array $facts, int &$shared = 0): array
    {
        $index = [];
        $shared = 0;
        foreach ($facts as $fact) {
            if (isset($index[$fact->axis][$fact->resource][$fact->key])) {
                $shared++;
                continue;
            }
            $index[$fact->axis][$fact->resource][$fact->key] = $fact;
        }

        return $index;
    }

    /**
     * @param array<string,mixed> $extension
     * @param array<string,mixed> $fromDump
     * @param array<string,mixed> $fromExtension
     * @param array<string,array<string,array<string,Fact>>> $dumpFacts
     * @param array<string,array<string,array<string,Fact>>> $extensionFacts
     * @return array<string,mixed>
     */
    private function summary(
        QrGraphDump $dump,
        array $extension,
        array $fromDump,
        array $fromExtension,
        array $dumpFacts,
        array $extensionFacts,
        ParityRun $run,
    ): array {
        $supportsDependsOn = $fromExtension['supports']['dependsOn'];
        $axes = $run->axisStats();
        $notExercised = [];
        foreach (self::AXES as $axis) {
            if (in_array($axis, ['node', 'nodeRoundTrip', 'methods'], true)) {
                continue;
            }
            if ($axis === 'dependsOn' && !$supportsDependsOn) {
                continue;
            }
            $count = $axis === 'cacheableArguments'
                ? $axes['cacheableArguments']['compared'] + $axes['cacheableArguments']['notComparable']
                : $this->occurrences($dumpFacts[$axis] ?? []) + $this->occurrences($extensionFacts[$axis] ?? []);
            if ($count === 0) {
                $notExercised[] = $axis;
            }
        }

        // what the dump has and the extension does not report (dependsOn), and what the extension reports and the
        // dump has no field for (purgeAll); either way it is counted, never compared
        $notCompared = $fromExtension['notCompared'];
        if (!$supportsDependsOn) {
            $count = $fromDump['counts']['dependsOn'];
            if ($count === 0) {
                $notExercised[] = 'dependsOn';
            } else {
                $notCompared['dependsOn'] = $count;
            }
        }

        return [
            'dump' => [
                'version' => QrGraphDump::VERSION,
                'resources' => count($dump->resources),
                'resourcesTheExtensionDoesNotResolve' => $fromDump['unresolved'],
            ],
            'extension' => [
                'resources' => count($extension['resources']),
                'duplicateListings' => count($extension['duplicates'] ?? []),
                'errors' => count($extension['errors']),
            ],
            'axes' => $axes,
            'axisNotes' => array_intersect_key(self::NOTES, $axes),
            'notExercised' => $notExercised,
            'notCompared' => (object) $notCompared,
            'writtenArgumentsNotComparable' => (object) $fromExtension['notComparable'],
            'normalisation' => [
                'resourceIdentity' => 'the class resolveResource gives a URI; a URI is never rewritten',
                'uriSpellingDiffers' => $run->spellingDiffers(),
                'writtenTargets' => 'a full URI written by name is compared as written; a positional, non-literal '
                    . 'or path-only one is not comparable (writtenArgumentsNotComparable)',
            ],
            'skipped' => $run->skipped() + $fromExtension['skipped'] + $fromDump['skipped'],
        ];
    }

    /** @param array<string,array<string,Fact>> $byResource */
    private function occurrences(array $byResource): int
    {
        return array_sum(array_map('count', $byResource));
    }
}
