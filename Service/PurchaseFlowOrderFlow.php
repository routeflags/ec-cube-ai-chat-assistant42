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

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Order;
use Eccube\Service\PurchaseFlow\PurchaseContext;
use Eccube\Service\PurchaseFlow\PurchaseFlow;
use Plugin\AiChatAssistant42\Entity\OrderDraft;

/**
 * EC-CUBE の shopping フロー（`eccube.purchase.flow.shopping`）でドラフトを受注にする。
 *
 * 本番で使う唯一の実装。EC-CUBE 本体の `AbstractShoppingController` と同じ順序を踏む：
 *
 * 1. persist + flush（`Order::$id` は IDENTITY 採番なので、flush しないと id が入らない）
 * 2. `validate()`（金額の再計算と、二重実行経路の受注番号採番。`OrderNoProcessor` は
 *    `getId()` が null だと何もしないため、1 の flush が先に必要）
 * 3. `prepare()`（在庫の減算）
 * 4. `commit()`（受注ステータス・注文日・購買情報）
 *
 * `rollback()` は呼ばない。`PreOrderIdValidator::rollback()` はセッションの Cart を見るため、
 * セッションを持たない MCP からは呼べない。取り消しは DB のトランザクションで行う。
 */
final class PurchaseFlowOrderFlow implements OrderFlowInterface
{
    public function __construct(
        private OrderFactory $orderFactory,
        private PurchaseFlow $purchaseFlow,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function apply(OrderDraft $draft): Order
    {
        $order = $this->orderFactory->create($draft);
        $order->setUsePoint(0);

        // 見積り（prepare_order）は永続化しない（計画 R-01）。
        $isPlacement = $draft->getId() !== null;

        if ($isPlacement) {
            // 受注番号は validate() の中の OrderNoProcessor が採番するが、その条件は
            // 「id があること」。IDENTITY 採番のため persist だけでは id が入らず、
            // flush した上で validate する順序が必須（計画 R-02）。
            $this->entityManager->persist($order);
            $this->entityManager->flush();
        }

        // 元ホルダは実行前の受注の複製。手数料・送料・税率の変更検証が
        // `getOriginHolder()->getOrderNo()` を読むため、未指定では墜ちる。
        $flowResult = $this->purchaseFlow->validate($order, new PurchaseContext(clone $order, $order->getCustomer()));

        if ($flowResult->hasError()) {
            throw new OrderRejectedException(OrderToolMessages::ORDER_NOT_ACCEPTED);
        }

        if (!$isPlacement) {
            return $order;
        }

        // prepare / commit はセッションを見ない（PreOrderIdValidator もここでは何もしない）。
        $this->purchaseFlow->prepare($order, new PurchaseContext());
        $this->purchaseFlow->commit($order, new PurchaseContext());
        $this->entityManager->flush();

        return $order;
    }
}
