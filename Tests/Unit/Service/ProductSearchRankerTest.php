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

    public function testEmptyCandidatesReturnEmpty(): void
    {
        $this->assertSame([], $this->ranker->rank($this->tokens('コーヒー'), []));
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

        $this->assertSame([1, 2], $this->ranker->rank($this->tokens('コーヒー'), $rows));
    }

    public function testEqualScoresFallBackToUpdateDateDescThenIdDesc(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-01 00:00:00'],
            ['id' => 3, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00'],
            ['id' => 4, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00'],
            ['id' => 2, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-02 00:00:00'],
        ];

        $this->assertSame([4, 3, 2, 1], $this->ranker->rank($this->tokens('ナッツ'), $rows));
    }

    public function testQueryWithoutBm25TokensUsesTieBreakOnly(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'りんご', 'search_word' => '', 'product_code' => 'A', 'update_date' => '2026-12-01 00:00:00'],
            ['id' => 2, 'name' => 'みかん', 'search_word' => '', 'product_code' => 'B', 'update_date' => '2026-12-02 00:00:00'],
        ];

        $this->assertSame([2, 1], $this->ranker->rank($this->tokens('!!!'), $rows));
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
        $this->assertSame([1, 2], $this->ranker->rank($tokens, $rows));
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
            $this->ranker->rank($this->tokens('りんご ジュース'), $rows),
            $this->ranker->rank($this->tokens('りんご りんご りんご ジュース'), $rows)
        );
    }
}
