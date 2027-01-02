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

/**
 * 商品検索の正規化・トークン化（案 B）を単体で固定する。
 */
class ProductSearchNormalizerTest extends TestCase
{
    private ProductSearchNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new ProductSearchNormalizer();
    }

    public function testNormalizeAppliesNfkcLowercaseAndCollapsesSpaces(): void
    {
        if (!class_exists(\Normalizer::class)) {
            $this->markTestSkipped('intl (Normalizer) is not available');
        }

        $this->assertSame('abc 123', $this->normalizer->normalize('ＡＢＣ　１２３'));
        $this->assertSame('foo bar', $this->normalizer->normalize("  foo\t  bar  "));
        $this->assertSame('', $this->normalizer->normalize('   '));
    }

    public function testTokenizeQuerySplitsByScriptBoundary(): void
    {
        $this->assertSame(
            ['存在', 'しない', '商品名', 'xyz123'],
            $this->normalizer->tokenizeQuery('存在しない商品名XYZ123')
        );
    }

    public function testTokenizeQueryKeepsLiteralPercentAndUnderscore(): void
    {
        $this->assertSame(['100%'], $this->normalizer->tokenizeQuery('100%'));
        $this->assertSame(['a_b'], $this->normalizer->tokenizeQuery('a_b'));
    }

    public function testTokenizeQueryTreatsPunctuationAsDelimiter(): void
    {
        $this->assertSame(
            ['チェリーアイス', 'サンド', '100%', 'a_b'],
            $this->normalizer->tokenizeQuery('チェリーアイス・サンド 100% a_b')
        );
    }

    public function testTokenizeQueryReturnsEmptyForBlankOrSymbolOnly(): void
    {
        $this->assertSame([], $this->normalizer->tokenizeQuery(''));
        $this->assertSame([], $this->normalizer->tokenizeQuery('   '));
        $this->assertSame([], $this->normalizer->tokenizeQuery('!!!・---'));
    }

    public function testTokenizeQueryCapsAtEightTokens(): void
    {
        $tokens = $this->normalizer->tokenizeQuery('a1 b2 c3 d4 e5 f6 g7 h8 i9 j10');

        $this->assertCount(8, $tokens);
        $this->assertSame(['a1', 'b2', 'c3', 'd4', 'e5', 'f6', 'g7', 'h8'], $tokens);
    }

    public function testTokenizeQueryDoesNotFoldKatakanaIntoHiragana(): void
    {
        $this->assertSame(['コーヒー'], $this->normalizer->tokenizeQuery('コーヒー'));
        // 長音 `ー` はカタカナ範囲なので、ひらがなだけの語は境界で分かれる。
        // 重複トークン（2 つ目の `ー`）は重複除去で落ちる（仕様変更）。
        $this->assertSame(
            ['こ', 'ー', 'ひ'],
            $this->normalizer->tokenizeQuery('こーひー')
        );
    }

    /**
     * 重複トークンを除去し、上限 8 は重複除去後のユニークなトークンに適用する。
     */
    public function testTokenizeQueryRemovesDuplicatesBeforeApplyingCap(): void
    {
        $this->assertSame(
            ['りんご', 'ジュース'],
            $this->normalizer->tokenizeQuery('りんご りんご りんご りんご りんご りんご ジュース')
        );
        $this->assertSame(
            ['a1', 'b2', 'c3', 'd4', 'e5', 'f6', 'g7', 'h8'],
            $this->normalizer->tokenizeQuery('a1 a1 a1 b2 c3 d4 e5 f6 g7 h8 i9')
        );
    }

    public function testTokenizeBm25MatchesBaselinesImplementation(): void
    {
        $this->assertSame(
            ['コ', 'ー', 'ヒ', 'ー', 'コー', 'ーヒ', 'ヒー'],
            $this->normalizer->tokenizeBm25('コーヒー')
        );
        $this->assertSame(
            ['abc', 'コ', 'ー', 'ヒ', 'ー', 'コー', 'ーヒ', 'ヒー'],
            $this->normalizer->tokenizeBm25('ＡＢＣ コーヒー')
        );
        $this->assertSame(['100'], $this->normalizer->tokenizeBm25('100%'));
        $this->assertSame([], $this->normalizer->tokenizeBm25(''));
    }

    /**
     * 正規化済みテキストの分割は、生テキストの `tokenizeBm25()` と同じ結果になる
     * （候補の name を前方一致判定と文書トークン化で共有するため）。
     */
    public function testSplitBm25MatchesTokenizeBm25OnNormalizedText(): void
    {
        foreach (['コーヒー', 'ＡＢＣ コーヒー', '100%', 'a_b ナッツ', ''] as $text) {
            $this->assertSame(
                $this->normalizer->tokenizeBm25($text),
                $this->normalizer->splitBm25($this->normalizer->normalize($text)),
                $text
            );
        }
    }
}
