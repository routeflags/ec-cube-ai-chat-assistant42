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

namespace Plugin\AiChatAssistant42\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\ProductSearchNormalizer;
use Plugin\AiChatAssistant42\Service\ProductSearchRanker;

/**
 * 候補内 BM25 の再ランクを単体で固定する。
 */
class ProductSearchRankerTest extends TestCase
{
    private ProductSearchNormalizer $normalizer;
    private ProductSearchRanker $ranker;

    protected function setUp(): void
    {
        $this->normalizer = new ProductSearchNormalizer();
        $this->ranker = new ProductSearchRanker($this->normalizer);
    }

    private function tokens(string $keyword): array
    {
        return $this->normalizer->tokenizeQuery($keyword);
    }

    /**
     * `ProductRepository::search()` と同じく、トークンと正規化済みクエリ全体を渡す。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<int>
     */
    private function rank(string $keyword, array $rows): array
    {
        return $this->ranker->rank(
            $this->tokens($keyword),
            $rows,
            $this->normalizer->normalize($keyword)
        );
    }

    public function testEmptyCandidatesReturnEmpty(): void
    {
        $this->assertSame([], $this->ranker->rank($this->tokens('コーヒー'), [], 'コーヒー'));
    }

    public function testShorterExactDocumentOutranksLongerDocument(): void
    {
        $rows = [
            [
                'id' => 2,
                'name' => 'コーヒー豆 お徳用 大容量 送料無料 ドリップバッグ',
                'search_word' => 'コーヒー 珈琲',
                'product_code' => 'COFFEE-2',
                'update_date' => '2026-12-02 00:00:00',
            ],
            [
                'id' => 1,
                'name' => 'コーヒー',
                'search_word' => '',
                'product_code' => 'COFFEE-1',
                'update_date' => '2026-12-01 00:00:00',
            ],
        ];

        $this->assertSame([1, 2], $this->rank('コーヒー', $rows));
    }

    public function testEqualScoresFallBackToUpdateDateDescThenIdDesc(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-01 00:00:00'],
            ['id' => 3, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00'],
            ['id' => 4, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00'],
            ['id' => 2, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-02 00:00:00'],
        ];

        $this->assertSame([4, 3, 2, 1], $this->rank('ナッツ', $rows));
    }

    public function testQueryWithoutBm25TokensUsesTieBreakOnly(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'りんご', 'search_word' => '', 'product_code' => 'A', 'update_date' => '2026-12-01 00:00:00'],
            ['id' => 2, 'name' => 'みかん', 'search_word' => '', 'product_code' => 'B', 'update_date' => '2026-12-02 00:00:00'],
        ];

        $this->assertSame([2, 1], $this->rank('!!!', $rows));
    }

    /**
     * 9 語以上のクエリでは SQL が使った先頭 8 トークンだけで BM25 を計算する。
     *
     * 9 語目（z9）は SQL の候補条件にも BM25 にも使わないため、
     * 9 語目を含む商品が不利にも有利にもならないことを固定する。
     */
    public function testNinthAndLaterTokensAreIgnoredInBm25(): void
    {
        $tokens = $this->tokens('a1 a2 a3 a4 a5 a6 a7 a8 z9');
        $this->assertCount(8, $tokens);
        $this->assertNotContains('z9', $tokens);

        $rows = [
            [
                'id' => 1, 'name' => 'a1 x9', 'search_word' => '',
                'product_code' => 'P1', 'update_date' => '2026-12-02 00:00:00',
            ],
            [
                'id' => 2, 'name' => 'a1 z9', 'search_word' => '',
                'product_code' => 'P2', 'update_date' => '2026-12-01 00:00:00',
            ],
        ];

        // どちらもクエリ語は a1 だけ・文書長も同じなので同点、更新日時で 1 が先。
        $this->assertSame([1, 2], $this->rank('a1 a2 a3 a4 a5 a6 a7 a8 z9', $rows));
    }

    /**
     * 重複トークンは重複除去後の集合で採点する（重複の有無で順位が変わらない）。
     */
    public function testDuplicateQueryTokensDoNotChangeRanking(): void
    {
        $rows = [
            [
                'id' => 1, 'name' => 'りんごジュース', 'search_word' => '',
                'product_code' => 'A', 'update_date' => '2026-12-01 00:00:00',
            ],
            [
                'id' => 2, 'name' => 'りんご', 'search_word' => '',
                'product_code' => 'B', 'update_date' => '2026-12-02 00:00:00',
            ],
        ];

        $this->assertSame(
            $this->rank('りんご ジュース', $rows),
            $this->rank('りんご りんご りんご ジュース', $rows)
        );
    }

    /**
     * 一致トークン数ボーナス: name に含まれる SQL クエリトークンが多い候補が上位。
     *
     * `ab_cd` と `ab cd` は BM25 の文書項が同じ（ab / cd）でスコアが同点になるため、
     * 更新日時が新しい id=2 に勝たせるには一致トークン数（2 対 1）の差だけが効く。
     */
    public function testMatchedTokenBonusRanksCandidateWithMoreNameMatchesHigher(): void
    {
        $rows = [
            [
                'id' => 1, 'name' => 'ab_cd', 'search_word' => '',
                'product_code' => 'k', 'update_date' => '2026-12-01 00:00:00',
            ],
            [
                'id' => 2, 'name' => 'ab cd', 'search_word' => '',
                'product_code' => 'k', 'update_date' => '2026-12-03 00:00:00',
            ],
        ];

        // 1 は name に ab_cd と cd の両方を含む（+10）。2 は cd だけ（+5）。
        $this->assertSame([1, 2], $this->rank('ab_cd cd', $rows));
    }

    /**
     * 前方一致ボーナス: name（正規化後）が正規化済みクエリ全体で始まる候補が上位。
     *
     * 2 行は BM25 の文書項（x / ab / cd / k）が同じでスコアが同点、
     * 一致トークン数も 1 で並ぶ。前方一致の有無だけが順位を変える。
     */
    public function testPrefixBonusRanksCandidateStartingWithQueryHigher(): void
    {
        $rows = [
            [
                'id' => 1, 'name' => 'x ab_cd', 'search_word' => '',
                'product_code' => 'k', 'update_date' => '2026-12-03 00:00:00',
            ],
            [
                'id' => 2, 'name' => 'ab_cd x', 'search_word' => '',
                'product_code' => 'k', 'update_date' => '2026-12-01 00:00:00',
            ],
        ];

        $this->assertSame([2, 1], $this->rank('ab_cd', $rows));
    }

    /**
     * 前方一致の判定は name を `ProductSearchNormalizer::normalize()`（NFKC＋小文字化）
     * してから行う。全角の name でも正規化後の前方一致が効き、
     * 一致トークン数ボーナス（生の小文字化だけの照合では 0）と相殺して同点になる。
     */
    public function testPrefixBonusNormalizesCandidateName(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('intl (Normalizer) is not available');
        }

        $rows = [
            [
                'id' => 1, 'name' => 'x ab_cd', 'search_word' => '',
                'product_code' => 'k', 'update_date' => '2026-12-01 00:00:00',
            ],
            [
                'id' => 2, 'name' => 'ＡＢ＿ＣＤ ｘ', 'search_word' => '',
                'product_code' => 'k', 'update_date' => '2026-12-03 00:00:00',
            ],
        ];

        // 1 は一致トークン +5、2 は前方一致 +5 で同点。更新日時が新しい 2 が先。
        $this->assertSame([2, 1], $this->rank('ab_cd', $rows));
    }

    /**
     * BM25 の b=1.0: 文書長の正規化を強め、長い文書での複数出現より
     * 短い文書での 1 回の出現を上位にする（b=0.75 なら長い id=2 が上になる）。
     *
     * id=1: 長さ 3（best / coffee / p）、tf(coffee)=1。
     * id=2: 長さ 7（x / coffee / coffee / q1 / q2 / q3 / p）、tf(coffee)=2。
     * 一致トークン数（1）と前方一致（なし）のボーナスは両者で同じ。
     */
    public function testHigherBfavorsShortDocumentOccupiedOnce(): void
    {
        $rows = [
            [
                'id' => 1, 'name' => 'best coffee', 'search_word' => '',
                'product_code' => 'p', 'update_date' => '2026-12-01 00:00:00',
            ],
            [
                'id' => 2, 'name' => 'x coffee coffee', 'search_word' => 'q1 q2 q3',
                'product_code' => 'p', 'update_date' => '2026-12-03 00:00:00',
            ],
        ];

        $this->assertSame([1, 2], $this->rank('coffee', $rows));
    }
}
