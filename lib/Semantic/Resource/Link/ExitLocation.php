<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * メソッドが `Location` ヘッダを書く場所と、そのパス。
 */
final readonly class ExitLocation
{
    public const UNREADABLE_WRITE = 'unreadable_header_write';
    public const REDIRECT_WITHOUT_LOCATION = 'redirect_without_location';

    /**
     * @param string|null $path 読めたパス (`/cart`)。式から決められなければ null
     * @param string $reason 読めたときは literal | concat | sprintf、読めなかったときは not_literal |
     *                       cut_by_placeholder | not_a_path | unreadable_header_write | redirect_without_location
     * @param bool $codeUnknown リダイレクトと見なしたのは、コードが値を読めない (または 303 / 201 と言い切れない) 式だから
     * @param bool $conditional 通らずに終わる道がある。応答がリダイレクトにならないこともありうる
     * @param string|null $conditionalBecause 条件つきと見る理由: branch (if / switch / 三項 / ループ / 論理演算) |
     *                       try | closure | earlier_exit (前に return / throw しうる文がある) |
     *                       split_writes (コードと Location が別の関数で書かれ、組になるか読み切れない) |
     *                       other_writes (呼び出しの網に、コードや Location を書く所が他にもある) |
     *                       unreadable_code (コードが 303 / 201 と言い切れない)
     */
    public function __construct(
        public ?string $path,
        public string $expression,
        public string $reason,
        public string $file,
        public int $line,
        public bool $codeUnknown,
        public bool $conditional,
        public ?string $conditionalBecause = null,
    ) {
    }

    /** Location を書く場所を読めなかった (出口があるかどうかも決められない) もの */
    public function unreadable(): bool
    {
        return $this->reason === self::UNREADABLE_WRITE || $this->reason === self::REDIRECT_WITHOUT_LOCATION;
    }

    /** 応答が必ずリダイレクトになる (行き先は読めなくてもよい) */
    public function definite(): bool
    {
        return !$this->conditional && !$this->codeUnknown && !$this->unreadable();
    }
}
