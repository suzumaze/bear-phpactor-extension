<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Tools\QrGraphParity;

use Suzumaze\BearPhpactor\LanguageServer\SemanticQueryHandler;

use function Amp\Promise\wait;

/**
 * Which resource class a URI names, as the extension resolves it.
 *
 * qr-graph writes `page://self/admin/action-redirect`, the extension lists `page://self/admin/actionRedirect`;
 * both reach one class. The check joins on that class, so no spelling rule lives in the check itself.
 */
final class ResourceIdentity
{
    /** @var array<string,string|null> */
    private array $memo = [];

    public function __construct(private readonly SemanticQueryHandler $handler)
    {
    }

    /** The class of the resource the extension resolves `$uri` to; null when it resolves none (or several). */
    public function __invoke(string $uri): ?string
    {
        if (!array_key_exists($uri, $this->memo)) {
            $resolved = wait($this->handler->resolveResource($uri));
            $fqn = $resolved['data']['fqn'] ?? null;
            $this->memo[$uri] = ($resolved['status'] ?? null) === 'ok' && is_string($fqn) ? $fqn : null;
        }

        return $this->memo[$uri];
    }
}
