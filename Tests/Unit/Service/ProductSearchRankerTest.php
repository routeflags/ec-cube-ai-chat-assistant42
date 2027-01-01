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
    private ProductSearchRanker $ranker;

    protected function setUp(): void
    {
        $this->ranker = new ProductSearchRanker(new ProductSearchNormalizer());
    }

    public function testEmptyCandidatesReturnEmpty(): void
    {
        $this->assertSame([], $this->ranker->rank('コーヒー', []));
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

        $this->assertSame([1, 2], $this->ranker->rank('コーヒー', $rows));
    }

    public function testEqualScoresFallBackToUpdateDateDescThenIdDesc(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-01 00:00:00'],
            ['id' => 3, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00'],
            ['id' => 4, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00'],
            ['id' => 2, 'name' => 'ナッツ', 'search_word' => 'ナッツ', 'product_code' => 'NUTS', 'update_date' => '2026-12-02 00:00:00'],
        ];

        $this->assertSame([4, 3, 2, 1], $this->ranker->rank('ナッツ', $rows));
    }

    public function testQueryWithoutBm25TokensUsesTieBreakOnly(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'りんご', 'search_word' => '', 'product_code' => 'A', 'update_date' => '2026-12-01 00:00:00'],
            ['id' => 2, 'name' => 'みかん', 'search_word' => '', 'product_code' => 'B', 'update_date' => '2026-12-02 00:00:00'],
        ];

        $this->assertSame([2, 1], $this->ranker->rank('!!!', $rows));
    }
}
