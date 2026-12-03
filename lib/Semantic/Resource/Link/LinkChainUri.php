<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Semantic\Resource\Link;

/**
 * `page://self/#link=self:goX,self:doY{?form*}` のように、リンクを辿る起点のURI。
 *
 * 文法は BEAR\Resource\LinkType::listFromUri() に合わせる:
 *
 *   フラグメント全体が \Alink=L(,L)*\z、
 *   L = (self|new|crawl):([A-Za-z0-9_-]+)(?:\?([A-Za-z0-9_.~%+=&-]+))?、crawl はクエリを取らない。
 *
 * 上流が読むのは展開済みのURIだが、テストやアプリのソースに書かれているのは展開前の
 * URIテンプレート (RFC 6570) なので、クエリの位置の `{?a,b}` / `{&a}` も受け付け、
 * 変数名を templateQuery に残す。リンクの区切りのカンマは波括弧の外だけで数える。
 * フラグメントの前にあるテンプレート (`page://self/product{?code}#link=...`) は
 * リソース部分 (resourcePart) にそのまま残す。
 */
final readonly class LinkChainUri
{
    private const LINK = '/\A(self|new|crawl):([A-Za-z0-9_-]+)(?:\?([A-Za-z0-9_.~%+=&-]+))?((?:\{[?&][^{}]*\})*)\z/';
    /** parse_str() が警告なしに読める変数の数 (max_input_vars の既定) */
    private const MAX_QUERY_VARIABLES = 1000;
    private const VARSPEC = '[A-Za-z0-9_%]+(?:\.[A-Za-z0-9_%]+)*(?:\*|:[1-9][0-9]{0,3})?';

    /**
     * @param list<ChainLink> $links
     */
    private function __construct(
        public string $uri,
        public string $resourcePart,
        public array $links,
    ) {
    }

    /**
     * @throws InvalidLinkFragment
     * @throws LinkQueryTooLarge
     */
    public static function parse(string $uri): self
    {
        $split = self::splitFragment($uri);
        if ($split === null) {
            return new self($uri, $uri, []);
        }
        [$resource, $fragment] = $split;
        if ($fragment === '') {
            return new self($uri, $resource, []);
        }
        if (!str_starts_with($fragment, 'link=')) {
            throw new InvalidLinkFragment(
                'The fragment must be `link=type:rel[?query](,type:rel[?query])*`.',
                $fragment,
            );
        }

        $segments = self::splitLinks(substr($fragment, 5));
        if ($segments === null) {
            throw new InvalidLinkFragment('The fragment has unbalanced braces.', $fragment);
        }
        $links = [];
        foreach ($segments as $segment) {
            $links[] = self::link($segment);
        }

        return new self($uri, $resource, $links);
    }

    /**
     * 波括弧の外にある最初の `#` で、リソース部分とフラグメントに分ける。
     *
     * @return array{string,string}|null フラグメントが無ければ null
     */
    private static function splitFragment(string $uri): ?array
    {
        $depth = 0;
        $length = strlen($uri);
        for ($i = 0; $i < $length; ++$i) {
            $char = $uri[$i];
            if ($char === '{') {
                ++$depth;
            } elseif ($char === '}' && $depth > 0) {
                --$depth;
            } elseif ($char === '#' && $depth === 0) {
                return [substr($uri, 0, $i), substr($uri, $i + 1)];
            }
        }

        return null;
    }

    /**
     * 波括弧の外のカンマでリンクに分ける。波括弧が閉じていなければ null。
     *
     * @return list<string>|null
     */
    private static function splitLinks(string $body): ?array
    {
        $segments = [];
        $depth = 0;
        $start = 0;
        $length = strlen($body);
        for ($i = 0; $i < $length; ++$i) {
            $char = $body[$i];
            if ($char === '{') {
                ++$depth;
            } elseif ($char === '}') {
                if ($depth === 0) {
                    return null;
                }
                --$depth;
            } elseif ($char === ',' && $depth === 0) {
                $segments[] = substr($body, $start, $i - $start);
                $start = $i + 1;
            }
        }
        if ($depth !== 0) {
            return null;
        }
        $segments[] = substr($body, $start);

        return $segments;
    }

    /**
     * @throws InvalidLinkFragment
     */
    private static function link(string $segment): ChainLink
    {
        if ($segment === '') {
            throw new InvalidLinkFragment('A link is empty: the fragment ends with, or repeats, a comma.', $segment);
        }
        if (preg_match(self::LINK, $segment, $match) !== 1) {
            throw new InvalidLinkFragment(
                'A link must be `(self|new|crawl):rel`, optionally followed by `?query` or `{?name}`.',
                $segment,
            );
        }
        $type = $match[1];
        $literal = $match[3];
        $templates = self::templateNames($match[4]);
        if ($templates === null) {
            throw new InvalidLinkFragment(
                'A `{?...}` / `{&...}` expression of a link is not an RFC 6570 expression.',
                $segment,
            );
        }
        if ($type === ChainLink::CRAWL && ($literal !== '' || $templates !== [])) {
            throw new InvalidLinkFragment('A crawl link takes no query.', $segment);
        }

        $query = [];
        if ($literal !== '') {
            if (substr_count($literal, '&') + 1 > self::MAX_QUERY_VARIABLES) {
                throw new LinkQueryTooLarge(
                    sprintf('A link query has more than %d variables.', self::MAX_QUERY_VARIABLES),
                );
            }
            parse_str($literal, $query);
        }

        return new ChainLink(
            match ($type) {
                ChainLink::SELF => ChainLink::SELF,
                ChainLink::NEW => ChainLink::NEW,
                default => ChainLink::CRAWL,
            },
            $match[2],
            self::validUtf8($query),
            $templates,
            $segment,
        );
    }

    /**
     * `{?a,b*}{&c}` の変数名。式が RFC 6570 の変数リストでなければ null。
     *
     * @return list<string>|null
     */
    private static function templateNames(string $expressions): ?array
    {
        $names = [];
        if (preg_match_all('/\{([?&])([^{}]*)\}/', $expressions, $found, PREG_SET_ORDER) === false) {
            return null;
        }
        foreach ($found as $expression) {
            foreach (explode(',', $expression[2]) as $spec) {
                if (preg_match('/\A' . self::VARSPEC . '\z/', $spec) !== 1) {
                    return null;
                }
                $name = (string) preg_replace('/(?:\*|:[0-9]+)\z/', '', $spec);
                if (!in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * parse_str() は %FF のような不正なUTF-8も作る。JSONにできるよう置き換える。
     *
     * @param array<array-key,mixed> $values
     * @return array<array-key,mixed>
     */
    private static function validUtf8(array $values): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            $key = is_string($key) ? self::utf8($key) : $key;
            $clean[$key] = match (true) {
                is_array($value) => self::validUtf8($value),
                is_string($value) => self::utf8($value),
                default => $value,
            };
        }

        return $clean;
    }

    private static function utf8(string $value): string
    {
        if (preg_match('//u', $value) === 1) {
            return $value;
        }
        $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
        $decoded = $encoded === false ? null : json_decode($encoded);

        return is_string($decoded) ? $decoded : '';
    }
}
