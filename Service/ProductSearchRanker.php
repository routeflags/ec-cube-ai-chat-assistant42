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
 * 商品検索の候補を BM25 で再ランクする（案 B の 2 段階目）。
 *
 * `bench/esci/baselines.py` の `Bm25Index` 相当の式を PHP に移植したもの。
 * df / avgdl は候補集合の中だけで数える（カタログ全体の統計は持たない）。
 * 文書は `name` / `search_word` / `product_code` をそれぞれ
 * `ProductSearchNormalizer::normalize()` で正規化して連結し、`splitBm25()` で分割したもの
 * （`tokenizeBm25()` と同じ分割規則）。
 * クエリは SQL の候補取得が使ったトークン（正規化・分割・重複除去・上限 8 後）を
 * 受け取り、それを `tokenizeBm25()` で BM25 の項に展開する。
 * スコアが同点なら `update_date DESC, id DESC` で並べる。
 *
 * BM25 スコアには次のボーナスを加算してから並べ替える（T10a の関連性チューニング）:
 * - name に部分一致するクエリトークン 1 個につき `MATCHED_TOKEN_BONUS`（5.0）
 * - name（正規化後）が正規化済みクエリ全体で始まるとき `PREFIX_BONUS`（5.0）
 *
 * 一致トークンの照合は SQL の LIKE と同じく name を小文字化しただけの文字列に対して行い、
 * 前方一致は `ProductSearchNormalizer::normalize()` を通した name で判定する。
 */
final class ProductSearchRanker
{
    private const K1 = 1.2;
    private const B = 1.0;
    /** name に部分一致したクエリトークン 1 個あたりの加算点。 */
    private const MATCHED_TOKEN_BONUS = 5.0;
    /** name（正規化後）が正規化済みクエリ全体で始まるときの加算点。 */
    private const PREFIX_BONUS = 5.0;

    public function __construct(private ProductSearchNormalizer $normalizer)
    {
    }

    /**
     * 候補行を BM25（＋一致トークン／前方一致ボーナス）で並べ替え、商品 ID の順序を返す。
     *
     * @param list<string>                     $queryTokens       SQL の候補取得が使ったトークン
     * @param array<int, array<string, mixed>> $rows              候補行（id / name / search_word / product_code / update_date）
     * @param string                           $normalizedKeyword 正規化済みのクエリ全体（前方一致ボーナス用）
     *
     * @return list<int>
     */
    public function rank(array $queryTokens, array $rows, string $normalizedKeyword): array
    {
        if ($rows === []) {
            return [];
        }
        $queryTerms = array_count_values(
            $this->normalizer->tokenizeBm25(implode(' ', $queryTokens))
        );
        if ($queryTerms === []) {
            return $this->orderByTieBreak($rows);
        }

        $uniqueTokens = array_values(array_unique($queryTokens));
        $documentCount = count($rows);
        $documentFreqs = [];
        $totalLength = 0;
        $documents = [];
        foreach ($rows as $index => $row) {
            $fields = $this->normalizedFields($row);
            $tokens = $this->normalizer->splitBm25($this->documentText($fields));
            $length = count($tokens);
            $totalLength += $length;
            $termFreqs = [];
            foreach ($tokens as $token) {
                if (isset($queryTerms[$token])) {
                    $termFreqs[$token] = ($termFreqs[$token] ?? 0) + 1;
                }
            }
            foreach (array_keys($termFreqs) as $term) {
                $documentFreqs[$term] = ($documentFreqs[$term] ?? 0) + 1;
            }
            $documents[$index] = [
                'length' => $length,
                'tf' => $termFreqs,
                'name_normalized' => $fields['name'],
                'name_lower' => mb_strtolower((string) ($row['name'] ?? ''), 'UTF-8'),
            ];
        }

        $avgdl = $totalLength / $documentCount;
        $idfs = [];
        foreach ($documentFreqs as $term => $df) {
            $idfs[$term] = log(1.0 + ($documentCount - $df + 0.5) / ($df + 0.5));
        }

        $scored = [];
        foreach ($rows as $index => $row) {
            $document = $documents[$index];
            $score = $this->scoreDocument($document, $queryTerms, $idfs, $avgdl)
                + $this->bonusScore(
                    $document['name_lower'],
                    $document['name_normalized'],
                    $uniqueTokens,
                    $normalizedKeyword
                );
            $scored[] = [
                'id' => (int) $row['id'],
                'score' => $score,
                'update_date' => (string) ($row['update_date'] ?? ''),
            ];
        }

        return $this->sortScored($scored);
    }

    /**
     * 文書フィールド（name / search_word / product_code）を正規化して返す。
     *
     * 1 候補につき各フィールド 1 回だけ NFKC＋小文字化し、name の正規化結果は
     * 前方一致ボーナスと BM25 の文書トークン化で共有する。
     *
     * @param array<string, mixed> $row
     *
     * @return array{name: string, search_word: string, product_code: string}
     */
    private function normalizedFields(array $row): array
    {
        $fields = [];
        foreach (['name', 'search_word', 'product_code'] as $key) {
            $value = $row[$key] ?? null;
            $fields[$key] = $this->normalizer->normalize($value === null ? '' : (string) $value);
        }

        return $fields;
    }

    /**
     * 正規化済みの文書フィールドを BM25 用の文書テキストに連結する。
     *
     * @param array<string, string> $fields
     */
    private function documentText(array $fields): string
    {
        return implode(' ', array_filter($fields, static fn (string $value): bool => $value !== ''));
    }

    /**
     * 一致トークン数ボーナスと前方一致ボーナス。
     *
     * @param string       $nameLower       name を小文字化しただけの文字列（SQL の LOWER と同じ照合）
     * @param string       $nameNormalized name を `normalize()` した文字列（NFKC＋小文字化＋空白畳み込み）
     * @param list<string> $uniqueTokens   SQL の候補取得が使ったユニークなトークン
     */
    private function bonusScore(
        string $nameLower,
        string $nameNormalized,
        array $uniqueTokens,
        string $normalizedKeyword
    ): float {
        $score = 0.0;
        foreach ($uniqueTokens as $token) {
            if ($token !== '' && mb_strpos($nameLower, $token) !== false) {
                $score += self::MATCHED_TOKEN_BONUS;
            }
        }
        if ($normalizedKeyword !== '' && str_starts_with($nameNormalized, $normalizedKeyword)) {
            $score += self::PREFIX_BONUS;
        }

        return $score;
    }

    /**
     * @param array{length: int, tf: array<string, int>, name_normalized: string, name_lower: string} $document
     * @param array<string, int>                                                                       $queryTerms
     * @param array<string, float>                                                                     $idfs
     */
    private function scoreDocument(array $document, array $queryTerms, array $idfs, float $avgdl): float
    {
        $docLength = $document['length'];
        if ($avgdl <= 0.0 || $docLength <= 0) {
            return 0.0;
        }

        $score = 0.0;
        foreach ($document['tf'] as $term => $tf) {
            $denominator = $tf + self::K1 * (1.0 - self::B + self::B * $docLength / $avgdl);
            $score += $queryTerms[$term] * $idfs[$term] * ($tf * (self::K1 + 1.0)) / $denominator;
        }

        return $score;
    }

    /**
     * スコアが無い（クエリのトークンが無い）ときは従来のタイブレークだけで並べる。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<int>
     */
    private function orderByTieBreak(array $rows): array
    {
        $scored = [];
        foreach ($rows as $row) {
            $scored[] = [
                'id' => (int) $row['id'],
                'score' => 0.0,
                'update_date' => (string) ($row['update_date'] ?? ''),
            ];
        }

        return $this->sortScored($scored);
    }

    /**
     * スコア降順、同点は update_date DESC、id DESC。
     *
     * @param list<array{id: int, score: float, update_date: string}> $scored
     *
     * @return list<int>
     */
    private function sortScored(array $scored): array
    {
        usort($scored, static function (array $left, array $right): int {
            if ($left['score'] !== $right['score']) {
                return $right['score'] <=> $left['score'];
            }
            $dateOrder = strcmp($right['update_date'], $left['update_date']);
            if ($dateOrder !== 0) {
                return $dateOrder;
            }

            return $right['id'] <=> $left['id'];
        });

        return array_column($scored, 'id');
    }
}
