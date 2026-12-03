<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * リソースメソッドの「出口」: 応答を 303 (または Location 付きの 201) にするリダイレクトと、読み切れない呼び出し。
 */
final readonly class MethodExits
{
    /**
     * @param list<ExitLocation> $redirects
     * @param list<OpaqueCall> $opaque
     * @param list<array{code:int,expression:string,file:string,line:int}> $errorCodes
     *        本体が代入しうる 4xx / 5xx (実行時はここでリンクをたどるのをやめる)
     * @param array{expression:string,file:string,line:int}|null $redirectWithoutLocation
     *        必ず 303 で、Location がどこにも書かれない (実行時は LinkException)。確かでなければ null
     */
    public function __construct(
        public array $redirects,
        public array $opaque,
        public array $errorCodes = [],
        public ?array $redirectWithoutLocation = null,
    ) {
    }

    /**
     * 応答が必ずリダイレクトになり、そこに影響する書き込みをすべて読めている。
     */
    public function certainRedirect(): bool
    {
        if ($this->redirectWithoutLocation !== null) {
            return true;
        }
        if ($this->opaque !== []) {
            return false;
        }
        $definite = false;
        foreach ($this->redirects as $exit) {
            if ($exit->unreadable()) {
                return false;
            }
            $definite = $definite || $exit->definite();
        }

        return $definite;
    }
}
