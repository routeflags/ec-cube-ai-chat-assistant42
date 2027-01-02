<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Plugin\AiChatAssistant42\Service;

/**
 * 商品検索のクエリ・文書テキストの正規化とトークン化。
 *
 * - クエリ側: NFKC → 小文字化 → 空白を半角 1 個に畳む → スクリプト境界で分割
 *   （`[0-9a-z_%]+` / ひらがな / カタカナ / 漢字。`_` と `%` はトークン内に残し、
 *   既存の `search('100%')` / `search('a_b')` のリテラル一致を守る）。
 *   重複トークンは除去し、上限 8 は重複除去後の先頭 8 個に適用する。
 * - カタカナ→ひらがなの畳み込みはしない（案 B）。
 * - BM25 用の分割は `bench/esci/baselines.py` の `tokenize()` 相当
 *   （NFKC＋小文字化、ASCII 英数は語、CJK の連なりは文字 unigram と bigram）。
 */
final class ProductSearchNormalizer
{
    /** クエリのトークン上限（重複除去後の先頭 8 個だけ使う）。 */
    public const MAX_QUERY_TOKENS = 8;

    /**
     * クエリ分割の PCRE。`_` と `%` はトークン内に残す。
     * カタカナは長音 `ー`（U+30FC）を含み、中点 `・`（U+30FB）は区切りになる。
     */
    private const QUERY_TOKEN_PATTERN =
        '/[0-9a-z_%]+|[\x{3040}-\x{309F}]+|[\x{30A0}-\x{30FA}\x{30FC}-\x{30FF}]+|[\x{4E00}-\x{9FFF}]+/u';

    /** BM25 のセグメント分割（baselines.py の `_SEGMENT_RE` 相当）。 */
    private const BM25_SEGMENT_PATTERN =
        '/[0-9a-z]+|[\x{3040}-\x{30FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{F900}-\x{FAFF}]+/u';

    private const ASCII_ALNUM = '0123456789abcdefghijklmnopqrstuvwxyz';

    /**
     * 検索文字列を正規化する（NFKC → 小文字化 → 空白を半角 1 個に畳む）。
     */
    public function normalize(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $lowered = $this->lowercase($text);
        $collapsed = preg_replace('/[\s\x{3000}]+/u', ' ', $lowered);

        return trim($collapsed ?? $lowered);
    }

    /**
     * 正規化したクエリをトークンに分割する。
     *
     * 出現順を保って重複トークンを除去し、重複除去後の先頭 `MAX_QUERY_TOKENS` 個を
     * 返す（重複除去 → 上限 8 の順。重複で実質の語数が減るクエリほど OR フォールバックを
     * 効かせるため）。
     * トークンが無い（空文字・空白のみ・記号のみ）場合は空配列を返す。
     * 呼び出し側はこれを従来のクエリ全体 LIKE へのフォールバック判断に使う。
     *
     * @return list<string>
     */
    public function tokenizeQuery(string $keyword): array
    {
        $normalized = $this->normalize($keyword);
        if ($normalized === '') {
            return [];
        }
        if (preg_match_all(self::QUERY_TOKEN_PATTERN, $normalized, $matches) === false) {
            return [];
        }

        $tokens = [];
        $seen = [];
        foreach ($matches[0] as $token) {
            if ($token === '' || isset($seen[$token])) {
                continue;
            }
            $seen[$token] = true;
            $tokens[] = $token;
            if (count($tokens) >= self::MAX_QUERY_TOKENS) {
                break;
            }
        }

        return $tokens;
    }

    /**
     * BM25 用の文書・クエリ分割（baselines.py の `tokenize()` 相当）。
     *
     * @return list<string>
     */
    public function tokenizeBm25(string $text): array
    {
        return $this->splitBm25($this->lowercase($text));
    }

    /**
     * 正規化済み（`normalize()` または NFKC＋小文字化）のテキストを BM25 の項に分割する。
     *
     * 候補の name を前方一致判定と BM25 の文書トークン化で共有するため、
     * 呼び出し側はフィールドごとに `normalize()` したテキストを連結して渡せる
     * （`normalize()` の空白畳み込み・トリムは BM25 の区切りに影響しない）。
     *
     * @return list<string>
     */
    public function splitBm25(string $normalizedText): array
    {
        if ($normalizedText === '') {
            return [];
        }
        if (preg_match_all(self::BM25_SEGMENT_PATTERN, $normalizedText, $matches) === false) {
            return [];
        }

        $tokens = [];
        foreach ($matches[0] as $segment) {
            if ($segment === '') {
                continue;
            }
            if (strspn($segment, self::ASCII_ALNUM) === strlen($segment)) {
                $tokens[] = $segment;
                continue;
            }
            $chars = preg_split('//u', $segment, -1, PREG_SPLIT_NO_EMPTY);
            if ($chars === false) {
                continue;
            }
            foreach ($chars as $char) {
                $tokens[] = $char;
            }
            $length = count($chars);
            for ($i = 0; $i < $length - 1; $i++) {
                $tokens[] = $chars[$i] . $chars[$i + 1];
            }
        }

        return $tokens;
    }

    /**
     * NFKC 正規化と小文字化（`normalize()` と BM25 分割で共有する）。
     */
    private function lowercase(string $text): string
    {
        return mb_strtolower($this->toFormKc($text), 'UTF-8');
    }

    /**
     * NFKC 正規化。intl が無い環境では mb_convert_kana で代替する。
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    private function toFormKc(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if ($normalized !== false) {
                return $normalized;
            }
        }
        if (function_exists('mb_convert_kana')) {
            return mb_convert_kana($text, 'asKV', 'UTF-8');
        }

        return $text;
    }
}
