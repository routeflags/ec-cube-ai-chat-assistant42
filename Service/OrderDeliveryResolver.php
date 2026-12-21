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

use Eccube\Entity\Delivery;
use Eccube\Repository\DeliveryRepository;

/**
 * 販売種別から、受注に使う配送業者を 1 つ選ぶ。
 *
 * EC-CUBE 本体の `DeliveryRepository::getDeliveries()` は visible な配送を
 * `sort_no` の降順で返し、`OrderHelper` もその先頭を使う。この規則を
 * `OrderFactory` と `OrderPaymentResolver` の両方に書くと、片方だけ直したときに
 * 「注文に入る配送」と「支払方法の検証に使う配送」がずれる。
 * 選ぶ場所をここ 1 か所に集約し、選んだ配送を呼び出し側から渡す。
 */
final class OrderDeliveryResolver
{
    public function __construct(
        private DeliveryRepository $deliveryRepository,
    ) {
    }

    /**
     * @throws OrderRejectedException 配送業者が未設定の販売種別
     */
    public function forSaleType(int $saleTypeId): Delivery
    {
        $deliveries = $this->deliveryRepository->getDeliveries([$saleTypeId]);
        $delivery = $deliveries[0] ?? null;

        if (!$delivery instanceof Delivery) {
            // 配送業者が未設定の販売種別は受注を作れない（送料も決まらない）。
            throw new OrderRejectedException(OrderToolMessages::ORDERING_UNAVAILABLE);
        }

        return $delivery;
    }
}
