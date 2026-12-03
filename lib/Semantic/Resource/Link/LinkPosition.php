<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Suzumaze\BearPhpactor\Semantic\Resource\ResourceResolution;

/**
 * 次のリンクの rel を読む場所: リソースと、その on* メソッドの元になる HTTP メソッド。
 */
final readonly class LinkPosition
{
    /** @param string $method 小文字の HTTP メソッド (get, post, ...) */
    public function __construct(
        public ResourceResolution $resource,
        public string $method,
    ) {
    }

    public function key(): string
    {
        return $this->resource->file . "\0" . $this->resource->fqn . "\0" . $this->method;
    }

    public function methodName(): string
    {
        return 'on' . ucfirst($this->method);
    }
}
