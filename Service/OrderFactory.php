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
use Eccube\Entity\Customer;
use Eccube\Entity\Delivery;
use Eccube\Entity\Master\OrderItemType;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Master\Pref;
use Eccube\Entity\Order;
use Eccube\Entity\OrderItem;
use Eccube\Entity\Payment;
use Eccube\Entity\Shipping;
use Eccube\Repository\CustomerRepository;
use Eccube\Repository\DeliveryRepository;
use Eccube\Repository\PaymentRepository;
use Plugin\AiChatAssistant42\Entity\OrderDraft;

/**
 * ドラフトから EC-CUBE の受注（`Eccube\Entity\Order`）を組み立てる。
 *
 * 購入フロー（検証・在庫減算・確定）は {@see OrderFlowInterface} の仕事で、
 * ここは「どの商品をどの配送・支払方法で、いくつ買うか」をエンティティに写すだけ。
 * 形は EC-CUBE 本体の `OrderHelper::createPurchaseProcessingOrder()` に合わせている
 * （商品明細は `Shipping` と `Order` の双方にぶら下げ、価格は税抜の `price02`）。
 *
 * 一時受注（`prepare_order` の見積り）でも使うので、persist はしない。
 * 存在しない規格・会員・支払方法・届け先はここで弾く（`OrderRejectedException`）。
 */
final class OrderFactory
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CustomerRepository $customerRepository,
        private PaymentRepository $paymentRepository,
        private DeliveryRepository $deliveryRepository,
    ) {
    }

    /**
     * ドラフトから受注を 1 件組み立てる（永続化しない）。
     *
     * @throws OrderRejectedException 会員・届け先・支払方法・配送・明細が揃わない
     */
    public function create(OrderDraft $draft): Order
    {
        $customer = $this->customerRepository->find($draft->getCustomerId());
        if (!$customer instanceof Customer) {
            throw new OrderRejectedException(OrderToolMessages::MEMBER_NOT_FOUND);
        }

        $pref = $this->entityManager->find(Pref::class, $draft->getPrefId());
        if (!$pref instanceof Pref) {
            throw new OrderRejectedException(OrderToolMessages::SHIPPING_PREF_UNKNOWN);
        }

        $payment = $this->paymentRepository->find($draft->getPaymentId());
        if (!$payment instanceof Payment) {
            throw new OrderRejectedException(OrderToolMessages::ORDERING_UNAVAILABLE);
        }

        $lines = $draft->getOrderLines();
        if ($lines === []) {
            throw new OrderRejectedException(OrderToolMessages::ITEMS_EMPTY);
        }

        $delivery = $this->deliveryFor($lines[0]->saleTypeId());

        // 購入処理中の受注と同じく、ステータスは PROCESSING から始める
        // （commit で OrderUpdateProcessor が NEW にする）。
        $orderStatus = $this->entityManager->find(OrderStatus::class, OrderStatus::PROCESSING);
        $order = new Order($orderStatus);

        $this->applyCustomer($order, $customer, $pref);
        $this->applyPayment($order, $payment);

        $shipping = $this->createShipping($order, $customer, $pref, $draft, $delivery);
        $order->addShipping($shipping);

        $this->addItems($order, $shipping, $lines);

        return $order;
    }

    /**
     * 注文者情報。受注メールと管理画面が読むので、氏名・連絡先も入れる
     * （届け先とは別で、会員自身の住所を入れる）。
     */
    private function applyCustomer(Order $order, Customer $customer, Pref $pref): void
    {
        $order->setCustomer($customer)
            ->setName01($customer->getName01())
            ->setName02($customer->getName02())
            ->setKana01($customer->getKana01())
            ->setKana02($customer->getKana02())
            ->setCompanyName($customer->getCompanyName())
            ->setPostalCode($customer->getPostalCode())
            ->setPhoneNumber($customer->getPhoneNumber())
            ->setEmail($customer->getEmail())
            ->setPref($pref)
            ->setAddr01($customer->getAddr01())
            ->setAddr02($customer->getAddr02())
            ->setUsePoint(0);
    }

    /**
     * 支払方法は管理者設定の 1 件（AI にも引数にも決めさせない）。
     */
    private function applyPayment(Order $order, Payment $payment): void
    {
        $order->setPayment($payment);
        $order->setPaymentMethod($payment->getMethod());
    }

    /**
     * 届け先。1 配送のみ扱う（設計書 §6）。
     */
    private function createShipping(
        Order $order,
        Customer $customer,
        Pref $pref,
        OrderDraft $draft,
        Delivery $delivery
    ): Shipping {
        $shipping = new Shipping();
        $shipping->setName01($customer->getName01())
            ->setName02($customer->getName02())
            ->setKana01($customer->getKana01())
            ->setKana02($customer->getKana02())
            ->setCompanyName($customer->getCompanyName())
            ->setPhoneNumber($customer->getPhoneNumber())
            ->setPostalCode($customer->getPostalCode())
            ->setPref($pref)
            ->setAddr01($draft->getAddr01())
            ->setAddr02($draft->getAddr02())
            ->setDelivery($delivery)
            ->setShippingDeliveryName($delivery->getName())
            ->setOrder($order);

        return $shipping;
    }

    /**
     * 商品明細。価格は税抜の price02（税込単価は購入フローが税額から求める）。
     *
     * @param OrderLine[] $lines
     */
    private function addItems(Order $order, Shipping $shipping, array $lines): void
    {
        $productItemType = $this->entityManager->find(OrderItemType::class, OrderItemType::PRODUCT);

        foreach ($lines as $line) {
            $productClass = $line->productClass();
            $item = new OrderItem();
            $item->setProduct($productClass->getProduct())
                ->setProductClass($productClass)
                ->setProductName($line->productName())
                ->setProductCode($line->productCode())
                ->setPrice($productClass->getPrice02())
                ->setQuantity($line->quantity())
                ->setOrderItemType($productItemType)
                ->setOrder($order)
                ->setShipping($shipping);

            $order->addOrderItem($item);
            $shipping->addOrderItem($item);
        }
    }

    /**
     * 販売種別に翻弄する配送業者（visible なものの先頭）。
     */
    private function deliveryFor(int $saleTypeId): Delivery
    {
        $deliveries = $this->deliveryRepository->getDeliveries([$saleTypeId]);
        $delivery = $deliveries === [] ? null : $deliveries[0];

        if (!$delivery instanceof Delivery) {
            // 配送業者が未設定の販売種別は受注を作れない（送料も決まらない）。
            throw new OrderRejectedException(OrderToolMessages::ORDERING_UNAVAILABLE);
        }

        return $delivery;
    }
}
