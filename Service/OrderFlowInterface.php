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

use Eccube\Entity\Order;
use Plugin\AiChatAssistant42\Entity\OrderDraft;

/**
 * ドラフトに EC-CUBE の購入フロー（shopping）を適用する兄。
 *
 * 実装は 1 つだけ（{@see PurchaseFlowOrderFlow}）。テストは差し替えるが、
 * 差し替えは `Tests/` の中だけで、本番の DI は必ず実装を指す
 * （`Tests/Integration/ServiceWiringTest` が固定する）。
 *
 * インタフェースを置く目的は「テストが EC-CUBE のコンテナを立てずに済むこと」であって、
 * 注文の組み立てや検証を隐すことではない。明細の検証・届け先の決定・金額の比較・
 * token と状態の管理は外側（Unit テスト可能なクラス）にある。
 *
 * メソッドが 1 つなのは、呼び出し側が購入フローの段取り（persist と validate の順、
 * 二重実行の排他、ロールバック）を知らずに済むようにするため。段取りは
 * `place_order` のサービスが 1 か所で持ち、ここは「ドラフトを受注にする」ことだけをする。
 */
interface OrderFlowInterface
{
    /**
     * ドラフトから受注を組み立て、EC-CUBE の shopping フローを適用して受注を返す。
     *
     * ドラフトが未保存（`getId()` が null）のときは見積り（`prepare_order`）とみなし、
     * 一時受注で `validate()` だけを行う。persist も flush も在庫減算もしない
     * （受注 ID があると `OrderNoProcessor` が受注番号を採番してしまうため）。
     *
     * 保存済みのドラフト（`getId()` がある）のときは確定（`place_order`）とみなし、
     * persist + flush → validate（受注番号の採番・金額の再計算）→ prepare（在庫減算）
     * → commit（受注ステータス・注文日・購買情報）まで行って受注を返す。
     * 注文の金額を提示額と比べるのは呼び出し側（確定をやめるならトランザクションを
     * ロールバックする）。
     *
     * @throws OrderRejectedException 購入フローが受注を受け付けないとき
     */
    public function apply(OrderDraft $draft): Order;
}
