<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Suzumaze\BearPhpactor\Semantic\Di\Composition\EmulatedContainer;
use Suzumaze\BearPhpactor\Semantic\Di\Composition\ModuleInterpreter;

use function array_column;
use function explode;
use function str_starts_with;

/**
 * Tells whether an application context finds Resources with BEAR.Resource's own URI rule.
 *
 * BEAR.Resource's rule is the class convention every query here answers with. An application can replace
 * it by binding its own `SchemeCollectionInterface` (or the factory in front of it) and rewrite a URI in
 * PHP. That PHP is neither run nor imitated: the replacement is reported with the place it is bound, so
 * the caller knows the resolved Resource is an estimate for this context.
 */
final class UriResolutionReader
{
    /** The URI rule is BEAR.Resource's own. */
    public const STANDARD = 'standard';

    /** The application binds its own URI rule; what it does is not read. */
    public const APPLICATION_DEFINED = 'application_defined';

    /** The modules of this context do not say which rule applies. */
    public const UNKNOWN = 'unknown';

    private const FACTORY = 'BEAR\\Resource\\FactoryInterface-';
    private const SCHEMES = 'BEAR\\Resource\\SchemeCollectionInterface-';

    /** BEAR.Package's import provider adds the imported hosts to the collection bound as `original`. */
    private const IMPORT_PROVIDER = 'BEAR\\Package\\Module\\ImportSchemeCollectionProvider';

    /**
     * @return array{status: string, reason?: string, replacedBy?: list<array<string, mixed>>, provisional: bool}
     */
    public static function read(EmulatedContainer $container, ModuleInterpreter $interpreter): array
    {
        $provisional = $interpreter->unknowns !== [];
        foreach ($interpreter->unknowns as $unknown) {
            // The second is BEAR.Package's own Module class giving up on a segment it finds no module for.
            if (
                str_starts_with($unknown['reason'], 'context_module_not_found:')
                || str_starts_with($unknown['reason'], 'bear_package_module_unresolved:')
            ) {
                return self::unknown('context_module_not_found');
            }
        }
        if (!isset($container->bindings[self::SCHEMES])) {
            return self::unknown('scheme_collection_not_bound');
        }
        $indexes = [self::FACTORY, self::SCHEMES];
        if ($container->bindings[self::SCHEMES]['target'] === self::IMPORT_PROVIDER) {
            $indexes[] = self::SCHEMES . 'original';
        }

        $replacedBy = [];
        $unread = false;
        foreach ($indexes as $index) {
            $binding = $container->bindings[$index] ?? null;
            if ($binding === null) {
                continue;
            }
            $targets = isset($binding['branches'])
                ? array_column($binding['branches'], 'target')
                : [$binding['target']];
            $origin = $container->origins[$index] ?? null;
            [$type, $name] = explode('-', $index, 2);
            foreach ($targets as $target) {
                if ($target === null) {
                    $unread = true;
                    continue;
                }
                if (self::isFramework($target)) {
                    continue;
                }
                $replacedBy[] = [
                    'type' => $type,
                    'name' => $name,
                    'target' => $target,
                    'module' => $origin?->module,
                    'path' => $origin?->path,
                    'line' => $origin?->line,
                ];
            }
        }
        if ($replacedBy !== []) {
            return [
                'status' => self::APPLICATION_DEFINED,
                'replacedBy' => $replacedBy,
                'provisional' => $provisional,
            ];
        }

        return $unread
            ? self::unknown('binding_target_unknown')
            : ['status' => self::STANDARD, 'provisional' => $provisional];
    }

    /** @return array{status: string, reason: string, provisional: true} */
    public static function unknown(string $reason): array
    {
        return ['status' => self::UNKNOWN, 'reason' => $reason, 'provisional' => true];
    }

    private static function isFramework(string $class): bool
    {
        return str_starts_with($class, 'BEAR\\Resource\\') || str_starts_with($class, 'BEAR\\Package\\');
    }
}
