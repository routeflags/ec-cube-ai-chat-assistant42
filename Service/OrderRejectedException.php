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

use RuntimeException;

/**
 * 利用者の入力・店舗の設定・在庫など、想定内の理由で注文を受け付けられないことを表す。
 *
 * 例外にしている理由は、検証が複数のクラス（明細・届け先・支払方法・購入フロー）に
 * 跨るため。呼び出し側（prepare / place）はこれを捕まえて `['error' => メッセージ]` に
 * 変換する（D-12: `isError: true` にはしない）。想定外の例外はこの型にしないことで、
 * 内部情報を返さない経路と区別できる。
 */
class OrderRejectedException extends RuntimeException
{
}
