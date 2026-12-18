<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

use Microsoft\PhpParser\Parser;

/**
 * 親クラス・トレイト・定数を持つクラスのファイルの構文解析を、問い合わせをまたいで使い回す。
 *
 * Resource は同じ親やトレイトを共有することが多い (数百の Resource が1つの抽象クラスを継承する)。
 * 問い合わせごとに読み直して構文解析し直すと、そのぶんが Resource の数だけ掛かる。ここは絶対パスをキーに、
 * ファイルの中身が前に解析したものと同じ文字列である間だけ、その解析結果を返す。更新時刻やサイズは見ない
 * (同じサイズ・同じ時刻のまま中身だけが変わっても、古い解析を返さない)。読むたびに中身を読む代わりに、
 * 構文解析 (読む側で一番高い) を省く。
 *
 * 数は `$maxFiles` 件と、中身の合計 `$maxBytes` バイトで抑える。最近読んでいないものから捨てる。構文木は
 * 中身の数十倍のメモリを使うので、バイト数の上限のほうが実際の歯止めになる。
 */
final class ParsedClassFiles
{
    private const MAX_PHP_BYTES = 2097152;

    /** @var array<string,ParsedClassFile> 絶対パス => 解析結果。最近読んでいないものが先頭 */
    private array $files = [];

    private int $bytes = 0;

    public function __construct(
        private readonly Parser $parser = new Parser(),
        private readonly int $maxFiles = 128,
        private readonly int $maxBytes = 1048576,
    ) {
    }

    /** ファイルを読んで構文解析する。読めない・大きすぎるときは null */
    public function read(string $absolute): ?ParsedClassFile
    {
        $source = @file_get_contents($absolute, false, null, 0, self::MAX_PHP_BYTES + 1);
        if ($source === false || strlen($source) > self::MAX_PHP_BYTES) {
            $this->forget($absolute);

            return null;
        }
        $known = $this->files[$absolute] ?? null;
        if ($known !== null && $known->source === $source) {
            // 使ったものを最後に回す
            unset($this->files[$absolute]);
            $this->files[$absolute] = $known;

            return $known;
        }
        $this->forget($absolute);

        $parsed = new ParsedClassFile($source, $this->parser->parseSourceFile($source, $absolute));
        $this->files[$absolute] = $parsed;
        $this->bytes += strlen($source);
        while (count($this->files) > 1 && ($this->bytes > $this->maxBytes || count($this->files) > $this->maxFiles)) {
            $oldest = array_key_first($this->files);
            if ($oldest === $absolute) {
                break;
            }
            $this->forget($oldest);
        }

        return $parsed;
    }

    private function forget(string $absolute): void
    {
        if (isset($this->files[$absolute])) {
            $this->bytes -= strlen($this->files[$absolute]->source);
            unset($this->files[$absolute]);
        }
    }
}
