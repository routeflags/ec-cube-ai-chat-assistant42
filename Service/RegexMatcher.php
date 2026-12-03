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
 * ユーザー入力に対する正規表現マッチの唯一の実装。
 *
 * シナリオの trigger_keyword（管理画面で自由入力）は壊れたパターンを含みうる。
 * `preg_match()` は不正なパターンで E_WARNING を出して `false` を返すだけで
 * 例外を投げないため、`try { } catch { }` では抑止できない。警告を出さずに
 * 「不一致」として扱うため、本クラスに判定規則を 1 か所だけ置く。
 *
 * 利用側（ChatFlowService / ScenarioRepository）は個別に preg_match を
 * 呼ばず、必ず本クラスを経由する。
 */
final class RegexMatcher
{
    /**
     * パターンが入力に一致するか。壊れたパターンは「不一致」として扱う。
     *
     * `preg_match()` の戻り値だけで判定するため、警告の抑制（`@`）は意図的。
     * phpcs の警告抑止ではなく、「不正パターンを利用者に見せない」仕様の一部。
     *
     * @param string $pattern PCRE パターン（例: `/^(返品|キャンセル)/u`）
     * @param string $input   マッチ対象の入力文字列
     *
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     */
    public static function matches(string $pattern, string $input): bool
    {
        // @ で警告を抑止し、戻り値だけで判定する（不正パターンは false になる）
        return @preg_match($pattern, $input) === 1;
    }

    private function __construct()
    {
    }
}
