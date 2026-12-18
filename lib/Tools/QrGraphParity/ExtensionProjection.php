<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

/**
 * What the extension reports, read as the same declarations DumpProjection reads from the dump.
 *
 * Only the extension's own output is used. Where it resolved a value, that value is compared: the target of an
 * `#[Embed]` or of a `#[Link(rel: 'collection')]` (`relationsOut`, paired with its attribute by file and byte
 * offset: an inherited method's attribute is in the parent's file, whose offsets are not the resource's).
 * Where it only gives the arguments as written (`#[Refresh]`, `#[Purge]`, `#[DependsOn]`, an embed's `src`), the
 * argument is read by name, as a literal full URI, and compared as written; an expression of constants counts as
 * written by the string the extension evaluated it to (`evaluated`). A positional, unevaluated or path-only one
 * is not comparable: this class holds no constructor positions and no URI-qualifying rule of its own.
 */
final class ExtensionProjection
{
    private const WRITE = ['onpost', 'onput', 'onpatch', 'ondelete'];

    /**
     * @param array<string,mixed> $extension the ExtensionFactsCollector result
     * @param callable(string):?string $identity the class a resource URI resolves to, or null
     * @return array{facts:list<Fact>,unreadable:array<string,int>,skipped:array<string,int>,
     *     notComparable:array<string,array<string,int>>,notCompared:array<string,int>,supports:array<string,bool>}
     *     unreadable: `axis|class|method` => how many declarations the extension reports but cannot compare
     *     notComparable: axis => reason => written arguments left out of the comparison
     *     notCompared: what the extension reports and the dump has no field for (`purgeAll`) => how many
     */
    public function project(array $extension, callable $identity): array
    {
        $supported = $extension['supportedAttributes'];
        $state = [
            'facts' => [],
            'unreadable' => [],
            'skipped' => ['refreshPurgeOnNonWriteMethod' => 0, 'httpCacheOnAMethod' => 0],
            'notComparable' => [],
            'notCompared' => [],
        ];
        foreach ($extension['resources'] as $resource) {
            $this->resource($resource, $identity, $state);
        }

        return $state + ['supports' => ['dependsOn' => in_array('DependsOn', $supported, true)]];
    }

    /**
     * @param array<string,mixed> $resource
     * @param callable(string):?string $identity
     * @param array<string,mixed> $state
     */
    private function resource(array $resource, callable $identity, array &$state): void
    {
        $uri = (string) $resource['uri'];
        $class = (string) $resource['fqn'];
        $path = (string) ($resource['path'] ?? '');
        $at = static fn (int $line = 0, ?string $file = null): string => $line > 0
            ? ($file ?? $path) . ':' . $line
            : ($file ?? $path);
        $state['facts'][] = new Fact('node', $class, $uri, '', ['uri' => $uri, 'path' => $path], $path);

        $attributes = $resource['attributes'];
        $byOffset = $this->relations($resource);

        $methods = [];
        foreach ($resource['methods'] as $name) {
            $methods[strtolower($name)] = $name;
        }
        $declares = [];
        foreach ($attributes as $attribute) {
            $lower = strtolower((string) $attribute['method']);
            if ($attribute['target'] === 'method' && $this->listsTheMethod($attribute['name'], $lower)) {
                $declares[$lower] = true;
            }
        }
        // qr-graph lists a write method of a class with an onGet() (it always has something to invalidate), and
        // any method that declares something it reads on that method. A write method of a class with neither is
        // left out by design.
        $hasOnGet = isset($methods['onget']);
        foreach ($methods as $lower => $name) {
            $listed = isset($declares[$lower]) || (in_array($lower, self::WRITE, true) && $hasOnGet);
            $state['facts'][] = new Fact('methods', $class, $uri, $lower, ['method' => $name], $path, !$listed);
        }
        $withoutWrites = array_intersect(array_keys($methods), self::WRITE) === [];

        $this->layout($resource, $class, $uri, $path, $state);

        $classCacheable = false;
        $classHttpCache = false;
        foreach ($attributes as $attribute) {
            $name = $attribute['name'];
            $line = $at($attribute['line'], $attribute['file'] ?? null);
            $method = (string) $attribute['method'];
            $lower = strtolower($method);
            if ($name === 'PurgeAll') {
                // qr-graph does not report it (it is on no axis), so it is counted, never compared
                $state['notCompared']['purgeAll'] = ($state['notCompared']['purgeAll'] ?? 0) + 1;
                continue;
            }
            if ($attribute['target'] === 'class') {
                if ($name === 'Cacheable' && !$classCacheable) {
                    $classCacheable = true;
                    $state['facts'][] = new Fact(
                        'cacheable',
                        $class,
                        $uri,
                        'class',
                        ['args' => $attribute['arguments']],
                        $line,
                    );
                } elseif ($name === 'HttpCache' && !$classHttpCache) {
                    $classHttpCache = true;
                    $state['facts'][] = new Fact('httpCache', $class, $uri, 'class', ['attribute' => $name], $line);
                } elseif ($name === 'CacheableResponse' || $name === 'DonutCache') {
                    $state['facts'][] = new Fact(lcfirst($name), $class, $uri, 'class', ['attribute' => $name], $line);
                }
                continue;
            }
            switch ($name) {
                case 'HttpCache':
                    $state['skipped']['httpCacheOnAMethod']++;
                    break;
                case 'CacheableResponse':
                    $state['facts'][] = new Fact(
                        'cacheableResponse',
                        $class,
                        $uri,
                        'method:' . $lower,
                        ['method' => $method],
                        $line,
                    );
                    break;
                case 'Embed':
                    $embed = $this->embed($attribute, $byOffset, $class, $uri, $line, $state);
                    if ($embed !== null) {
                        $state['facts'][] = $embed;
                    }
                    break;
                case 'Refresh':
                case 'Purge':
                    if (!in_array($lower, self::WRITE, true)) {
                        $state['skipped']['refreshPurgeOnNonWriteMethod']++;
                        break;
                    }
                    $this->written($attribute, strtolower($name), $class, $uri, $lower, $line, $state);
                    break;
                case 'DependsOn':
                    if ($lower === 'onget') {
                        $this->written($attribute, 'dependsOn', $class, $uri, $lower, $line, $state);
                    }
                    break;
                case 'Link':
                    $this->collection($attribute, $byOffset, $class, $uri, $line, $withoutWrites, $identity, $state);
                    break;
            }
        }
    }

    /**
     * The layout: one declaration per resource, its class, name and the rel and target of each part in order.
     *
     * qr-graph lists a layout only for a resource with an onGet(), so one the extension finds none for is counted
     * apart, never a finding. A layout whose parts the extension could not all read, and a resource with a class
     * attribute whose class was not read (so it may be a layout), are not comparable: counted, and each masks at
     * most one dump entry, which is never taken for agreement.
     *
     * @param array<string,mixed> $resource
     * @param array<string,mixed> $state
     */
    private function layout(array $resource, string $class, string $uri, string $path, array &$state): void
    {
        $layout = $resource['layout'] ?? null;
        if ($layout === null) {
            if (($resource['classAttributesNotRead'] ?? []) !== []) {
                $this->unreadable($state, 'layout', $class, 'onget', 'classAttributeNotRead');
            }

            return;
        }
        if ($layout['embedUnresolved'] !== null) {
            $this->unreadable($state, 'layout', $class, 'onget', 'embedNotEvaluated');

            return;
        }
        foreach ($layout['parts'] as $part) {
            if ($part['uri'] === null) {
                $this->unreadable($state, 'layout', $class, 'onget', 'partNotAResourceUri');

                return;
            }
        }

        $state['facts'][] = new Fact('layout', $class, $uri, 'layout', [
            'class' => $layout['class'],
            'name' => $layout['name'],
            'parts' => array_map(
                static fn (array $part): array => ['rel' => $part['rel'], 'uri' => $part['uri']],
                $layout['parts'],
            ),
            'appliesToOnGet' => $layout['appliesToOnGet'],
            'problems' => $layout['problems'],
        ], $path, $layout['appliesToOnGet'] !== true);
    }

    /** Whether qr-graph lists a method because it carries this attribute: it reads each only where it applies */
    private function listsTheMethod(string $attribute, string $method): bool
    {
        return match ($attribute) {
            'Embed', 'CacheableResponse' => true,
            'DependsOn' => $method === 'onget',
            'Refresh', 'Purge' => in_array($method, self::WRITE, true),
            default => false,
        };
    }

    /**
     * @param array<string,mixed> $resource
     * @return array<string,array{rel:string,target:?string,reason:?string,argument:?string}>
     *     `kind|file|byteOffset` => what was resolved; `argument` is the one that was not, for a relation that is not
     */
    private function relations(array $resource): array
    {
        $byOffset = [];
        foreach ($resource['relations'] as $relation) {
            // A part of a layout is no `#[Embed]` of the method, and qr-graph lists it apart (`layout`).
            if (($relation['origin'] ?? null) === 'layout') {
                continue;
            }
            $byOffset[$this->relationKey($relation['kind'], $relation['file'], $relation['byteOffset'])] = [
                'rel' => $relation['rel'],
                'target' => $relation['targetUri'],
                'reason' => null,
                'argument' => null,
            ];
        }
        foreach ($resource['unresolved'] as $relation) {
            if (($relation['origin'] ?? null) === 'layout') {
                continue;
            }
            $byOffset[$this->relationKey($relation['kind'], $relation['file'], $relation['byteOffset'])] = [
                'rel' => $relation['rel'],
                'target' => null,
                'reason' => $relation['reason'],
                'argument' => $relation['argument'],
            ];
        }

        return $byOffset;
    }

    private function relationKey(string $kind, string $file, int $byteOffset): string
    {
        return $kind . '|' . $file . '|' . $byteOffset;
    }

    /**
     * An `#[Embed]`: the rel and target as the extension resolved them, the template as the source wrote `src`.
     * One whose rel the extension could not read has no key to compare by, so it is counted and masks one dump
     * entry on the method, and is no fact.
     *
     * @param array<string,mixed> $attribute
     * @param array<string,array{rel:string,target:?string,reason:?string,argument:?string}> $byOffset
     * @param array<string,mixed> $state
     */
    private function embed(
        array $attribute,
        array $byOffset,
        string $class,
        string $uri,
        string $line,
        array &$state,
    ): ?Fact {
        $key = $this->relationKey('embed', $attribute['file'], $attribute['byteRange']['start']);
        $resolved = $byOffset[$key] ?? null;
        $method = (string) $attribute['method'];
        if (($resolved['argument'] ?? null) === 'rel') {
            $this->unreadable($state, 'embed', $class, strtolower($method), 'relNotLiteral');

            return null;
        }
        $rel = $resolved['rel'] ?? $this->literal($this->named($attribute['arguments'], 'rel')) ?? '';
        [$template, $reason] = $this->writtenUri($attribute['arguments'], 'src');
        if ($reason !== null) {
            $this->noteNotComparable($state, 'embed', $reason);
        }
        $payload = [
            'method' => $method,
            'rel' => $rel,
            'uri' => $resolved['target'] ?? null,
            'template' => $template,
        ];
        if (($resolved['reason'] ?? null) !== null) {
            $payload['unresolved'] = $resolved['reason'];
        }

        return new Fact('embed', $class, $uri, strtolower($method) . '|' . $rel, $payload, $line);
    }

    /**
     * A `#[Refresh]`, `#[Purge]` or `#[DependsOn]`: the extension does not resolve these, so the `uri` argument
     * as written is the fact. One it cannot be read from is counted, and masks one dump entry on the method.
     *
     * @param array<string,mixed> $attribute
     * @param array<string,mixed> $state
     */
    private function written(
        array $attribute,
        string $axis,
        string $class,
        string $uri,
        string $method,
        string $line,
        array &$state,
    ): void {
        [$written, $reason] = $this->writtenUri($attribute['arguments'], 'uri');
        if ($written === null) {
            $this->unreadable($state, $axis, $class, $method, (string) $reason);

            return;
        }
        $key = $axis === 'dependsOn' ? $written : $method . '|' . $written;
        $state['facts'][] = new Fact($axis, $class, $uri, $key, [
            'method' => (string) $attribute['method'],
            'uri' => $written,
        ], $line);
    }

    /**
     * An onGet `#[Link(rel: 'collection')]`: its target is the one the extension resolved, and is what the dump's
     * collection purge is matched by.
     *
     * @param array<string,mixed> $attribute
     * @param array<string,array{rel:string,target:?string,reason:?string,argument:?string}> $byOffset
     * @param callable(string):?string $identity
     * @param array<string,mixed> $state
     */
    private function collection(
        array $attribute,
        array $byOffset,
        string $class,
        string $uri,
        string $line,
        bool $withoutWrites,
        callable $identity,
        array &$state,
    ): void {
        $resolved = $byOffset[$this->relationKey('link', $attribute['file'], $attribute['byteRange']['start'])] ?? null;
        if (strtolower((string) $attribute['method']) !== 'onget') {
            return;
        }
        if (($resolved['argument'] ?? null) === 'rel') {
            // this link may be the collection one: it masks one dump collection, and is never taken for agreement
            $this->unreadable($state, 'collection', $class, 'onget', 'relNotLiteral');

            return;
        }
        if (($resolved['rel'] ?? null) !== 'collection') {
            return;
        }
        $target = $resolved['target'];
        if ($target === null) {
            $this->unreadable($state, 'collection', $class, 'onget', (string) $resolved['reason']);

            return;
        }

        // Every write purges the list, so a class with no write method has nothing the dump could show.
        $state['facts'][] = new Fact('collection', $class, $uri, $identity($target) ?? $target, [
            'uri' => $target,
            'template' => null,
        ], $line, $withoutWrites);
    }

    /**
     * @param array<string,mixed> $state
     */
    private function unreadable(array &$state, string $axis, string $class, string $method, string $reason): void
    {
        $key = $axis . '|' . $class . '|' . $method;
        $state['unreadable'][$key] = ($state['unreadable'][$key] ?? 0) + 1;
        $this->noteNotComparable($state, $axis, $reason);
    }

    /** @param array<string,mixed> $state */
    private function noteNotComparable(array &$state, string $axis, string $reason): void
    {
        $state['notComparable'][$axis][$reason] = ($state['notComparable'][$axis][$reason] ?? 0) + 1;
    }

    /**
     * The argument written by this name as a literal full URI; else why it cannot be compared.
     *
     * @param list<array{name:?string,type:string,value:mixed}> $arguments
     * @return array{?string,?string} the URI as written, or null and the reason (positional, notLiteral, pathOnly)
     */
    private function writtenUri(array $arguments, string $name): array
    {
        $argument = $this->named($arguments, $name);
        if ($argument === null) {
            return [null, 'positional'];
        }
        // A literal as written, else the string the extension evaluated an expression of constants to.
        $value = $this->literal($argument) ?? $this->evaluated($argument);
        if ($value === null) {
            return [null, 'notLiteral'];
        }

        // qr-graph writes a path-only declaration into the dump under the declaring resource's scheme and host;
        // the extension does not, and this check does not repeat that rule.
        return str_contains($value, '://') ? [$value, null] : [null, 'pathOnly'];
    }

    /**
     * @param list<array{name:?string,type:string,value:mixed}> $arguments
     * @return array{name:?string,type:string,value:mixed}|null
     */
    private function named(array $arguments, string $name): ?array
    {
        foreach ($arguments as $argument) {
            if ($argument['name'] === $name) {
                return $argument;
            }
        }

        return null;
    }

    /** @param array{name:?string,type:string,value:mixed,evaluated?:array{value:string}}|null $argument */
    private function evaluated(?array $argument): ?string
    {
        $value = $argument['evaluated']['value'] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @param array{name:?string,type:string,value:mixed}|null $argument */
    private function literal(?array $argument): ?string
    {
        return $argument !== null && $argument['type'] === 'string' && is_string($argument['value'])
            ? $argument['value']
            : null;
    }
}
