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
use Plugin\AiChatAssistant42\Service\RegexMatcher;

/**
 * RegexMatcher の規則を検証する（不具合 C）。
 *
 * `preg_match()` は不正なパターンで E_WARNING を出して false を返すだけで、
 * 例外は投げない。従来の `try { } catch { }` では警告を抑止できなかった。
 * 本クラスは警告を出さずに「不一致」として扱うことを保証する。
 * 警告の有無は PHPUnit の変換に頼らず、set_error_handler で収集して検証する。
 */
class RegexMatcherTest extends TestCase
{
    public function testValidPatternMatches(): void
    {
        self::assertTrue(RegexMatcher::matches('/^(返品|キャンセル)/u', 'キャンセルしたい'));
        self::assertFalse(RegexMatcher::matches('/^(返品|キャンセル)/u', '送料について'));
    }

    public function testBrokenPatternIsTreatedAsNoMatch(): void
    {
        self::assertFalse(RegexMatcher::matches('/[unclosed/', 'キャンセルしたい'));
        self::assertFalse(RegexMatcher::matches('', 'キャンセルしたい'), '空パターンも不一致扱い');
    }

    /**
     * 壊れたパターンで E_WARNING を出さない。
     */
    public function testBrokenPatternEmitsNoPhpWarning(): void
    {
        $warnings = [];
        set_error_handler(
            static function (int $severity, string $message) use (&$warnings): bool {
                if ((error_reporting() & $severity) === 0) {
                    return true; // @ による抑制
                }
                $warnings[] = $message;

                return true;
            },
            E_WARNING | E_NOTICE | E_DEPRECATED
        );

        try {
            RegexMatcher::matches('/[unclosed/', 'キャンセルしたい');
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings, 'preg_match の Compilation failed 警告を表に出さない');
    }
}
