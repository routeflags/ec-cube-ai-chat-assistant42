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
 * 文書は `name + ' ' + search_word + ' ' + product_code` を
 * `ProductSearchNormalizer::tokenizeBm25()` で分割したもの。
 * クエリは SQL の候補取得が使ったトークン（正規化・分割・重複除去・上限 8 後）を
 * 受け取り、それを `tokenizeBm25()` で BM25 の項に展開する。
 * スコアが同点なら `update_date DESC, id DESC` で並べる。
 */
final class ProductSearchRanker
{
    private const K1 = 1.2;
    private const B = 0.75;

    public function __construct(private ProductSearchNormalizer $normalizer)
    {
    }

    /**
     * 候補行を BM25 で並べ替え、商品 ID の順序を返す。
     *
     * @param list<string>                     $queryTokens SQL の候補取得が使ったトークン
     * @param array<int, array<string, mixed>> $rows        候補行（id / name / search_word / product_code / update_date）
     *
     * @return list<int>
     */
    public function rank(array $queryTokens, array $rows): array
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

        $documentCount = count($rows);
        $documentFreqs = [];
        $totalLength = 0;
        $documents = [];
        foreach ($rows as $index => $row) {
            $tokens = $this->normalizer->tokenizeBm25($this->documentText($row));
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
            $documents[$index] = ['length' => $length, 'tf' => $termFreqs];
        }

        $avgdl = $totalLength / $documentCount;
        $idfs = [];
        foreach ($documentFreqs as $term => $df) {
            $idfs[$term] = log(1.0 + ($documentCount - $df + 0.5) / ($df + 0.5));
        }

        $scored = [];
        foreach ($rows as $index => $row) {
            $scored[] = [
                'id' => (int) $row['id'],
                'score' => $this->scoreDocument($documents[$index], $queryTerms, $idfs, $avgdl),
                'update_date' => (string) ($row['update_date'] ?? ''),
            ];
        }

        return $this->sortScored($scored);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function documentText(array $row): string
    {
        $parts = [];
        foreach (['name', 'search_word', 'product_code'] as $key) {
            $value = $row[$key] ?? null;
            if ($value !== null && $value !== '') {
                $parts[] = (string) $value;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @param array{length: int, tf: array<string, int>} $document
     * @param array<string, int>                         $queryTerms
     * @param array<string, float>                       $idfs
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
