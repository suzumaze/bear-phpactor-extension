<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

/**
 * qr-graph's dump read as the declarations it reports, one Fact each.
 *
 * What is read is only what the dump states as a fact about the source:
 *  - a key of `methods`: the class has that method;
 *  - an `implicit` purge of `onGet`: the class has an `onGet` (qr-graph draws it only then). An implicit refresh is
 *    tied to #[Cacheable], not to an onGet, and says nothing about the methods. The `implicit` value itself is
 *    qr-graph's reading of the cache and is never compared;
 *  - `cacheable`, `cacheableResponse`, `donutCache`, `httpCache`, `embed`, explicit `refresh` and `purge`,
 *    `dependsOn` (on `onGet` only) and the purges marked `collection`, each as written;
 *  - `layout`: its class, its name and its parts in order (`rel` and `uri`). qr-graph does not list the parts under
 *    `methods.onGet.embed`, so they are never read as `embed`.
 */
final class DumpProjection
{
    /**
     * @param callable(string):?string $identity
     * @return array{facts:list<Fact>,unresolved:int,counts:array<string,int>,skipped:array<string,int>,
     *     duplicates:list<array{uri:string,of:string,class:string,source:string}>}
     *     counts: occurrences of dependsOn
     *     duplicates: a dump resource whose URI resolves to a class an earlier dump resource already named
     */
    public function project(QrGraphDump $dump, callable $identity): array
    {
        $facts = [];
        $unresolved = 0;
        $duplicates = [];
        $counts = ['dependsOn' => 0];
        $skipped = ['dependsOnOnAMethodOtherThanOnGet' => 0];
        $named = [];
        foreach ($dump->resources as $uri => $resource) {
            $class = $identity($uri);
            $source = (string) $resource['source'];
            if ($class !== null && isset($named[$class])) {
                $duplicates[] = ['uri' => $uri, 'of' => $named[$class], 'class' => $class, 'source' => $source];
                continue;
            }
            $facts[] = new Fact('node', $class ?? 'unresolved:' . $uri, $uri, '', ['uri' => $uri], $source);
            if ($class === null) {
                $unresolved++;
                continue;
            }
            $named[$class] = $uri;
            $make = static fn (string $axis, string $key, array $payload, ?string $at = null): Fact =>
                new Fact($axis, $class, $uri, $key, $payload, $at ?? $source);

            if (is_array($resource['cacheable'] ?? null)) {
                $facts[] = $make('cacheable', 'class', ['args' => $resource['cacheable']]);
            }
            foreach (['cacheableResponse', 'donutCache'] as $flag) {
                if (($resource[$flag] ?? null) === true) {
                    $facts[] = $make($flag, 'class', [$flag => true]);
                }
            }
            if (isset($resource['httpCache'])) {
                $facts[] = $make('httpCache', 'class', ['httpCache' => (string) $resource['httpCache']]);
            }

            if (is_array($resource['layout'] ?? null)) {
                $layout = $resource['layout'];
                $facts[] = $make('layout', 'layout', [
                    'class' => (string) $layout['class'],
                    'name' => (string) $layout['name'],
                    'parts' => array_map(
                        static fn (array $part): array => [
                            'rel' => (string) $part['rel'],
                            'uri' => (string) $part['uri'],
                        ],
                        array_values($layout['embed'] ?? []),
                    ),
                    // a layout is in the dump only where it applies (onGet() exists) and BEAR.Resource accepts it
                    'appliesToOnGet' => true,
                    'problems' => [],
                ], (string) ($layout['source'] ?? $source));
            }

            $implied = null;
            $listed = [];
            foreach ($resource['methods'] ?? [] as $name => $method) {
                $name = (string) $name;
                $lower = strtolower($name);
                $at = (string) ($method['source'] ?? $source);
                $facts[] = $make('methods', $lower, ['method' => $name, 'via' => 'methods'], $at);
                $listed[$lower] = true;
                if (($method['cacheableResponse'] ?? null) === true) {
                    $facts[] = $make('cacheableResponse', 'method:' . $lower, ['method' => $name], $at);
                }
                foreach ($method['embed'] ?? [] as $embed) {
                    $rel = (string) $embed['rel'];
                    $facts[] = $make('embed', $lower . '|' . $rel, [
                        'method' => $name,
                        'rel' => $rel,
                        'uri' => (string) $embed['uri'],
                        'template' => (string) ($embed['template'] ?? $embed['uri']),
                    ], $at);
                }
                foreach ($method['dependsOn'] ?? [] as $dependency) {
                    $counts['dependsOn']++;
                    if ($lower !== 'onget') {
                        $skipped['dependsOnOnAMethodOtherThanOnGet']++;
                        continue;
                    }
                    $written = (string) ($dependency['template'] ?? $dependency['uri']);
                    $facts[] = $make('dependsOn', $written, ['method' => $name, 'uri' => $written], $at);
                }
                foreach (['refresh', 'purge'] as $kind) {
                    foreach ($method[$kind] ?? [] as $target) {
                        $written = (string) ($target['template'] ?? $target['uri']);
                        if (isset($target['implicit'])) {
                            if ($kind === 'purge' && $target['implicit'] === 'onGet') {
                                $implied ??= [$name, $at];
                            }
                        } elseif (($target['collection'] ?? null) === true) {
                            $key = $identity((string) $target['uri']) ?? (string) $target['uri'];
                            $facts[] = $make('collection', $key, [
                                'uri' => (string) $target['uri'],
                                'template' => $written,
                            ], $at);
                        } else {
                            $facts[] = $make($kind, $lower . '|' . $written, [
                                'method' => $name,
                                'uri' => $written,
                            ], $at);
                        }
                    }
                }
            }
            if ($implied !== null && !isset($listed['onget'])) {
                [$name, $at] = $implied;
                $facts[] = $make('methods', 'onget', [
                    'method' => 'onGet',
                    'via' => sprintf('implicit purge of %s', $name),
                ], $at);
            }
        }

        return [
            'facts' => $this->uniqueCollections($facts),
            'unresolved' => $unresolved,
            'counts' => $counts,
            'skipped' => $skipped,
            'duplicates' => $duplicates,
        ];
    }

    /**
     * qr-graph repeats a collection on every write method of the resource; it is one declaration, on `onGet()`.
     *
     * @param list<Fact> $facts
     * @return list<Fact>
     */
    private function uniqueCollections(array $facts): array
    {
        $seen = [];
        $unique = [];
        foreach ($facts as $fact) {
            if ($fact->axis === 'collection') {
                $id = $fact->resource . "\0" . $fact->key;
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
            }
            $unique[] = $fact;
        }

        return $unique;
    }
}
