<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource;

use Suzumaze\BearPhpactor\Resource\Model\ResourceUri;

/** The resource a written `src` or `href` names, as BEAR.Resource resolves it from the Resource that writes it */
final class ResourceTargetUri
{
    private function __construct()
    {
    }

    /** A path-only target (`/authors/1`) is in the source Resource's scheme and host. Null when it is no resource. */
    public static function resolve(string $target, ResourceUri $source): ?ResourceUri
    {
        if (preg_match('#^/(?!/)#', $target) === 1) {
            $target = sprintf('%s://self%s', $source->scheme(), $target);
        }
        $uri = ResourceUri::fromString($target);
        if ($uri === null) {
            return null;
        }
        foreach (explode('/', $uri->path()) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $uri;
    }
}
