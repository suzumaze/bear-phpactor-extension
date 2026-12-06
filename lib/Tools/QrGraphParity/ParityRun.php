<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

/**
 * The state of one comparison: the findings and the counts the summary reports.
 *
 * A unit is one declaration of one resource on one axis (a method, an embed rel, a written purge target).
 * `compared` is agree + diff; a unit the other side cannot be expected to list (`informational`) or one the
 * extension could not read is counted under `unobservable` or `skipped` and is neither.
 *
 * `cacheable` is the presence of the attribute on both sides. Its arguments are the units of their own axis,
 * `cacheableArguments`: one per argument the extension reports as written by name, against the dump field of the
 * same name. A written argument that cannot be compared is counted and listed, and never agrees.
 */
final class ParityRun
{
    /** How many examples a list in the summary carries; the count beside it is complete */
    public const LIST_CAP = 20;

    /** @var list<array{order:string,finding:array<string,mixed>}> */
    private array $findings = [];
    /** @var array<string,array<string,mixed>> */
    private array $stats = [];
    /** @var array<string,int> */
    private array $skipped = [
        'factsOfResourcesNotOnBothSides' => 0,
        'dumpEntriesBehindAnExtensionDeclarationNotComparable' => 0,
        'cacheableArgumentsPositional' => 0,
        'cacheableArgumentsDynamic' => 0,
        'cacheableArgumentsWithoutADumpField' => 0,
    ];
    /** @var list<array{string,string}> */
    private array $nodeSpellings = [];
    /** @var list<array{string,string}> */
    private array $targetSpellings = [];
    /** @var list<array{uri:string,source:string,compared:int,notComparable:list<array{argument:string,reason:string}>}> */
    private array $argumentsNotCompared = [];
    private int $nodeSpellingCount = 0;
    private int $targetSpellingCount = 0;

    /**
     * @var callable(string):?string
     */
    private $identity;

    /**
     * @param callable(string):?string $identity
     * @param array<string,int> $unreadable `axis|class|method` => how many declarations the extension reports on
     *     that method and cannot compare. Each masks at most one dump entry there; the others are findings.
     */
    public function __construct(callable $identity, private array $unreadable)
    {
        $this->identity = $identity;
    }

    /**
     * @param array<string,array<string,Fact>> $dump resource => key => fact
     * @param array<string,array<string,Fact>> $extension resource => key => fact
     * @param array<string,array<string,Fact>>|null $matched the resources both sides list (each with its dump
     *     node); null for the node axis
     */
    public function axis(string $axis, array $dump, array $extension, ?array $matched): void
    {
        $this->stats[$axis] = ['compared' => 0, 'agree' => 0, 'diff' => 0];
        if ($axis === 'methods') {
            $this->stats[$axis]['unobservable'] = 0;
        }
        if ($axis === 'cacheable') {
            $this->stats['cacheableArguments'] = ['compared' => 0, 'agree' => 0, 'diff' => 0, 'notComparable' => 0];
        }

        foreach (array_keys($dump + $extension) as $resource) {
            if ($matched !== null && !isset($matched[$resource])) {
                $this->skipped['factsOfResourcesNotOnBothSides'] +=
                    count($dump[$resource] ?? []) + count($extension[$resource] ?? []);
                continue;
            }
            // A resource both sides list is named as the dump names it, which is what the dump is read against.
            $uri = $matched === null ? null : ($matched[$resource][''] ?? null)?->uri;
            foreach (array_keys(($dump[$resource] ?? []) + ($extension[$resource] ?? [])) as $key) {
                $this->unit($axis, $dump[$resource][$key] ?? null, $extension[$resource][$key] ?? null, $uri);
            }
        }
    }

    /**
     * The URIs the extension lists must resolve back to the class they were listed for.
     *
     * @param list<array<string,mixed>> $resources the extension's resources
     */
    public function roundTrip(array $resources): void
    {
        $this->stats['nodeRoundTrip'] = ['compared' => 0, 'agree' => 0, 'diff' => 0];
        foreach ($resources as $resource) {
            $uri = (string) $resource['uri'];
            $class = ($this->identity)($uri);
            if ($class === $resource['fqn']) {
                $this->stats['nodeRoundTrip']['agree']++;
                $this->stats['nodeRoundTrip']['compared']++;
                continue;
            }
            $this->diff(
                'nodeRoundTrip',
                $uri,
                'extension_only',
                null,
                ['uri' => $uri, 'listedFor' => $resource['fqn'], 'resolvesTo' => $class],
                (string) ($resource['path'] ?? ''),
                '',
            );
        }
    }

    /**
     * Dump resources whose URI resolves to a class an earlier one already named: they are not compared further.
     *
     * @param list<array{uri:string,of:string,class:string,source:string}> $duplicates
     */
    public function duplicateDumpNodes(array $duplicates): void
    {
        foreach ($duplicates as $duplicate) {
            $this->diff(
                'node',
                $duplicate['uri'],
                'differs',
                ['uri' => $duplicate['uri'], 'sameClassAs' => $duplicate['of']],
                ['fqn' => $duplicate['class']],
                $duplicate['source'],
                '',
            );
        }
    }

    /**
     * Classes the extension lists under a second URI.
     *
     * @param list<array{uri:string,of:string}> $duplicates
     */
    public function duplicateExtensionListings(array $duplicates): void
    {
        foreach ($duplicates as $duplicate) {
            $this->diff(
                'node',
                $duplicate['uri'],
                'extension_only',
                null,
                ['uri' => $duplicate['uri'], 'alsoListedAs' => $duplicate['of']],
                '',
                '',
            );
        }
    }

    /** @param array{uri:string,stage:string,status:string} $error */
    public function error(array $error): void
    {
        $this->add('error', $error['uri'], 'extension_only', null, $error, '', $error['stage']);
    }

    /** @return list<array<string,mixed>> */
    public function findings(): array
    {
        $findings = $this->findings;
        usort($findings, static fn (array $a, array $b): int => strcmp($a['order'], $b['order']));

        return array_column($findings, 'finding');
    }

    /** @return array<string,array<string,mixed>> */
    public function axisStats(): array
    {
        $stats = $this->stats;
        if (isset($stats['cacheableArguments'])) {
            $listed = $this->argumentsNotCompared;
            $stats['cacheableArguments']['notCompared'] = [
                'units' => count($listed),
                'noneComparable' => count(array_filter($listed, static fn (array $u): bool => $u['compared'] === 0)),
                'listed' => array_slice($listed, 0, self::LIST_CAP),
            ];
        }

        return $stats;
    }

    /** @return array<string,int> */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * @return array{nodes:array{count:int,examples:list<array{string,string}>},
     *     targets:array{count:int,examples:list<array{string,string}>}}
     */
    public function spellingDiffers(): array
    {
        return [
            'nodes' => ['count' => $this->nodeSpellingCount, 'examples' => $this->nodeSpellings],
            'targets' => ['count' => $this->targetSpellingCount, 'examples' => $this->targetSpellings],
        ];
    }

    private function unit(string $axis, ?Fact $dump, ?Fact $extension, ?string $uri): void
    {
        if ($dump !== null && $extension !== null) {
            $this->both($axis, $dump, $extension, $uri);

            return;
        }
        if ($dump !== null) {
            $method = strtolower((string) ($dump->payload['method'] ?? 'onGet'));
            $masked = $axis . '|' . $dump->resource . '|' . $method;
            if (($this->unreadable[$masked] ?? 0) > 0) {
                $this->unreadable[$masked]--;
                $this->skipped['dumpEntriesBehindAnExtensionDeclarationNotComparable']++;

                return;
            }
            $view = $this->view($axis, $dump, true);
            $this->diff($axis, $dump->uri, 'dump_only', $view, null, $dump->source, $dump->key);

            return;
        }
        if ($extension === null) {
            return;
        }
        if ($extension->informational) {
            $this->stats[$axis]['unobservable'] = ($this->stats[$axis]['unobservable'] ?? 0) + 1;

            return;
        }
        $this->diff(
            $axis,
            $uri ?? $extension->uri,
            'extension_only',
            null,
            $this->view($axis, $extension, false),
            $extension->source,
            $extension->key,
        );
    }

    private function both(string $axis, Fact $dump, Fact $extension, ?string $uri): void
    {
        // The dump only implies this onGet() (an implicit purge); the extension finds a declaration that qr-graph
        // lists a method by, so the dump should have listed it.
        if ($axis === 'methods' && ($dump->payload['via'] ?? 'methods') !== 'methods' && !$extension->informational) {
            $this->diff(
                $axis,
                $uri ?? $extension->uri,
                'extension_only',
                null,
                $extension->payload + ['declares' => 'a declaration qr-graph lists a method by'],
                $extension->source,
                $extension->key,
            );

            return;
        }
        if ($axis === 'cacheable') {
            $this->cacheableArguments($dump, $extension);
        }
        $difference = match ($axis) {
            'embed' => $this->embed($dump, $extension),
            'layout' => $this->layout($dump, $extension),
            default => null,
        };
        if ($difference === null) {
            $this->stats[$axis]['agree']++;
            $this->stats[$axis]['compared']++;
            if ($axis === 'node' && $dump->uri !== $extension->uri) {
                $this->nodeSpellingCount++;
                $this->remember($this->nodeSpellings, [$dump->uri, $extension->uri]);
            }

            return;
        }
        $this->diff($axis, $dump->uri, 'differs', $difference[0], $difference[1], $dump->source, $dump->key);
    }

    /**
     * Only the arguments the extension reports as written, by name, against the dump field of the same name.
     * A positional or dynamic argument, or one the dump has no field for, is not comparable and never agrees.
     */
    private function cacheableArguments(Fact $dump, Fact $extension): void
    {
        /** @var array<string,mixed> $fields */
        $fields = $dump->payload['args'];
        $compared = 0;
        $notComparable = [];
        foreach ($extension->payload['args'] as $index => $argument) {
            $name = $argument['name'];
            $label = $name ?? '#' . $index;
            if ($name === null) {
                $notComparable[] = $this->notComparable('cacheableArgumentsPositional', $label, 'positional');
                continue;
            }
            if (!array_key_exists($name, $fields)) {
                $notComparable[] = $this->notComparable('cacheableArgumentsWithoutADumpField', $label, 'noDumpField');
                continue;
            }
            $same = $this->sameArgument($argument['type'], $argument['value'], $fields[$name]);
            if ($same === null) {
                $notComparable[] = $this->notComparable('cacheableArgumentsDynamic', $label, 'notLiteral');
                continue;
            }
            $compared++;
            if ($same) {
                $this->stats['cacheableArguments']['agree']++;
                $this->stats['cacheableArguments']['compared']++;
                continue;
            }
            $this->diff(
                'cacheableArguments',
                $dump->uri,
                'differs',
                [$name => $fields[$name]],
                [$name => $argument['value']],
                $dump->source,
                $name,
            );
        }
        if ($notComparable !== []) {
            $this->argumentsNotCompared[] = [
                'uri' => $dump->uri,
                'source' => $extension->source,
                'compared' => $compared,
                'notComparable' => $notComparable,
            ];
        }
    }

    /** @return array{argument:string,reason:string} */
    private function notComparable(string $counter, string $argument, string $reason): array
    {
        $this->skipped[$counter]++;
        $this->stats['cacheableArguments']['notComparable']++;

        return ['argument' => $argument, 'reason' => $reason];
    }

    /** null when the written argument is not a literal that can be compared */
    private function sameArgument(string $type, mixed $written, mixed $field): ?bool
    {
        return match ($type) {
            'string' => (string) $field === $written,
            'boolean' => $field === $written,
            'number' => $this->sameNumber((string) $written, $field),
            default => null,
        };
    }

    private function sameNumber(string $written, mixed $field): ?bool
    {
        $number = str_replace('_', '', $written);

        return is_numeric($number) && is_numeric($field) ? (float) $number === (float) $field : null;
    }

    /**
     * The target is the one the extension resolved. The template is compared only when the extension could read
     * `src` as a written full URI; otherwise it is null and left out.
     *
     * @return array{array<string,mixed>,array<string,mixed>}|null
     */
    private function embed(Fact $dump, Fact $extension): ?array
    {
        $differing = [];
        if (!$this->sameResource($dump->payload['uri'], $extension->payload['uri'])) {
            $differing[] = 'uri';
        }
        $template = $extension->payload['template'];
        if ($template !== null && $dump->payload['template'] !== $template) {
            $differing[] = 'template';
        }

        return $differing === [] ? null : [
            $this->only($dump->payload, [...$differing, 'rel']),
            $this->only($extension->payload, [...$differing, 'rel', 'unresolved']),
        ];
    }

    /**
     * The layout both sides list: the same class and name, and the same parts in the same order. The extension
     * says whether the layout applies (it is bound to onGet(): `false` is a Resource that has none) and what
     * BEAR.Resource would reject; either is a difference when the dump lists the layout, which qr-graph does only
     * for a layout that applies and is accepted.
     *
     * @return array{array<string,mixed>,array<string,mixed>}|null
     */
    private function layout(Fact $dump, Fact $extension): ?array
    {
        $differing = [];
        foreach (['class', 'name'] as $field) {
            if ($dump->payload[$field] !== $extension->payload[$field]) {
                $differing[] = $field;
            }
        }
        if (!$this->sameParts($dump->payload['parts'], $extension->payload['parts'])) {
            $differing[] = 'parts';
        }
        // `null` is "no onGet() found, but the class chain could not be read completely": not a disagreement
        if ($extension->payload['appliesToOnGet'] === false) {
            $differing[] = 'appliesToOnGet';
        }
        if ($extension->payload['problems'] !== []) {
            $differing[] = 'problems';
        }

        return $differing === [] ? null : [
            $this->only($dump->payload, $differing),
            $this->only($extension->payload, $differing),
        ];
    }

    /**
     * @param list<array{rel:string,uri:string}> $dump
     * @param list<array{rel:string,uri:string}> $extension
     */
    private function sameParts(array $dump, array $extension): bool
    {
        if (count($dump) !== count($extension)) {
            return false;
        }
        foreach ($dump as $index => $part) {
            $other = $extension[$index];
            if ($part['rel'] !== $other['rel'] || !$this->sameResource($part['uri'], $other['uri'])) {
                return false;
            }
        }

        return true;
    }

    /** The two URIs name one resource: the extension resolves both to one class. */
    private function sameResource(?string $dump, ?string $extension): bool
    {
        if ($dump === null || $extension === null) {
            return false;
        }
        if ($dump === $extension) {
            return true;
        }
        $left = ($this->identity)($dump);
        $same = $left !== null && $left === ($this->identity)($extension);
        if ($same) {
            $this->targetSpellingCount++;
            $this->remember($this->targetSpellings, [$dump, $extension]);
        }

        return $same;
    }

    /**
     * @param list<array{string,string}> $examples
     * @param array{string,string} $pair
     */
    private function remember(array &$examples, array $pair): void
    {
        if (count($examples) < self::LIST_CAP) {
            $examples[] = $pair;
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $keys
     * @return array<string,mixed>
     */
    private function only(array $payload, array $keys): array
    {
        return array_intersect_key($payload, array_flip($keys));
    }

    /** @return array<string,mixed> */
    private function view(string $axis, Fact $fact, bool $fromDump): array
    {
        if ($axis === 'cacheable' && !$fromDump) {
            return $this->writtenArguments($fact->payload['args']);
        }

        return $axis === 'cacheable' ? $fact->payload['args'] : $fact->payload;
    }

    /**
     * @param list<array{name:?string,type:string,value:mixed}> $arguments
     * @return array<string,mixed>
     */
    private function writtenArguments(array $arguments): array
    {
        $view = [];
        foreach ($arguments as $index => $argument) {
            $view[$argument['name'] ?? '#' . $index] = $argument['value'];
        }

        return $view;
    }

    /**
     * @param array<string,mixed>|null $dump
     * @param array<string,mixed>|null $extension
     */
    private function diff(
        string $axis,
        string $uri,
        string $side,
        ?array $dump,
        ?array $extension,
        string $source,
        string $key,
    ): void {
        $this->stats[$axis]['diff']++;
        $this->stats[$axis]['compared']++;
        $this->add($axis, $uri, $side, $dump, $extension, $source, $key);
    }

    /**
     * @param array<string,mixed>|null $dump
     * @param array<string,mixed>|null $extension
     */
    private function add(
        string $axis,
        string $uri,
        string $side,
        ?array $dump,
        ?array $extension,
        string $source,
        string $key,
    ): void {
        $order = array_search($axis, ParityChecker::AXES, true);
        $this->findings[] = [
            'order' => sprintf('%02d|%s|%s|%s', $order === false ? 99 : $order, $uri, $key, $side),
            'finding' => [
                'axis' => $axis,
                'uri' => $uri,
                'side' => $side,
                'dump' => $dump,
                'extension' => $extension,
                'source' => $source,
            ],
        ];
    }
}
