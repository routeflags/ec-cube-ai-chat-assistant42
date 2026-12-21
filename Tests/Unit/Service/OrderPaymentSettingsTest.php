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

use Eccube\Entity\Delivery;
use Eccube\Entity\Payment;
use Eccube\Repository\DeliveryRepository;
use Eccube\Repository\PaymentRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\OrderPaymentResolver;
use Plugin\AiChatAssistant42\Service\OrderPaymentSettings;

/**
 * 管理画面の支払方法の選択肢（計画 T-04b の 3・4）。
 *
 * 候補は「実行時に使える可能性のあるもの」だけ。初期選択（銀行振込）は
 * ちょうど 1 件のときだけ。ここで名前を使うのはフォームの初期値だけで、
 * 保存されるのは ID（実行時は名前を見ない）。
 *
 * リポジトリは PHPUnit のメソッドモックではなく、テスト用のフェイク
 * （`findPayments` は配送ごとの支払方法、`findAllowedPayments` は EC-CUBE 本体と
 * 同じ積集合）を使う。実メソッドの積集合に依存していないことを検証するため。
 */
class OrderPaymentSettingsTest extends TestCase
{
    private FakePaymentRepository $paymentRepository;
    private FakeDeliveryRepository $deliveryRepository;

    private OrderPaymentSettings $settings;

    protected function setUp(): void
    {
        $this->paymentRepository = new FakePaymentRepository();
        $this->deliveryRepository = new FakeDeliveryRepository();
        $this->deliveryRepository->deliveries = [$this->delivery(1)];

        $this->settings = new OrderPaymentSettings($this->paymentRepository, $this->deliveryRepository);
    }

    public function testChoicesContainOnlyCashPayments(): void
    {
        $this->givenPaymentsForDelivery(1, [
            $this->payment(3, '銀行振込'),
            $this->payment(4, '代金引換'),
            $this->payment(9, 'クレジットカード', 'Eccube\\Service\\Payment\\Method\\CreditCard'),
        ]);

        $options = $this->settings->formOptions();

        $this->assertSame([3, 4], array_column($options['choices'], 'id'), 'Cash クラスだけを候補にする');
        $this->assertSame(['銀行振込', '代金引換'], array_column($options['choices'], 'label'));
    }

    public function testChoicesAreSortedById(): void
    {
        $this->givenPaymentsForDelivery(1, [
            $this->payment(4, '代金引換'),
            $this->payment(1, '郵便振替'),
            $this->payment(3, '銀行振込'),
        ]);

        $this->assertSame([1, 3, 4], array_column($this->settings->formOptions()['choices'], 'id'));
    }

    public function testDefaultIsTheOnlyBankTransfer(): void
    {
        $this->givenPaymentsForDelivery(1, [
            $this->payment(1, '郵便振替'),
            $this->payment(3, '銀行振込'),
            $this->payment(4, '代金引換'),
        ]);

        $this->assertSame(3, $this->settings->formOptions()['default']);
    }

    public function testDefaultIsNullWithoutBankTransfer(): void
    {
        $this->givenPaymentsForDelivery(1, [
            $this->payment(1, '郵便振替'),
            $this->payment(4, '代金引換'),
        ]);

        $this->assertNull($this->settings->formOptions()['default'], '推測できないときは未選択');
    }

    public function testDefaultIsNullWithMultipleBankTransfers(): void
    {
        $this->givenPaymentsForDelivery(1, [
            $this->payment(2, '銀行振込（前払）'),
            $this->payment(3, '銀行振込（後払）'),
        ]);

        $this->assertNull($this->settings->formOptions()['default'], '複数候補なら選ばない');
    }

    public function testIsAllowedChoiceUsesTheCurrentCandidates(): void
    {
        $this->givenPaymentsForDelivery(1, [$this->payment(3, '銀行振込')]);

        $this->assertTrue($this->settings->isAllowedChoice(3));
        $this->assertFalse($this->settings->isAllowedChoice(4), '候補にない ID は拒否');
        $this->assertFalse($this->settings->isAllowedChoice(0), '0 は未設定');
    }

    public function testNoDeliveriesMeansNoChoices(): void
    {
        $this->deliveryRepository->deliveries = [];

        $this->assertSame(['choices' => [], 'default' => null], $this->settings->formOptions());
        $this->assertSame(0, $this->paymentRepository->findPaymentsCalls, '配送が無ければ支払方法を引かない');
    }

    /**
     * 販売種別が 2 つ（配送 1 = 販売種別 1、配送 2 = 販売種別 2）あり、
     * 各販売種別に固有の Cash 支払方法がある場合、どちらも候補に入る。
     *
     * EC-CUBE の `findAllowedPayments([配送1, 配送2])` は積集合なので空になる。
     * 和集合の候補がそれに依存していないことを固定する。
     */
    public function testChoicesAreTheUnionAcrossSaleTypes(): void
    {
        $this->deliveryRepository->deliveries = [$this->delivery(1), $this->delivery(2)];
        $this->givenPaymentsForDelivery(1, [$this->payment(3, '銀行振込')]);
        $this->givenPaymentsForDelivery(2, [$this->payment(4, '代金引換')]);

        $options = $this->settings->formOptions();

        $this->assertSame([3, 4], array_column($options['choices'], 'id'));
        $this->assertTrue($this->settings->isAllowedChoice(4), '片方の販売種別にだけ紐づく支払方法も選べる');
        $this->assertSame(0, $this->paymentRepository->findAllowedPaymentsCalls, '積集合は使わない');
    }

    /**
     * 同じ販売種別に配送が 2 つあり、支払方法が片方にだけ紐づいていても候補に入る。
     */
    public function testChoicesIncludePaymentAttachedToOneOfMultipleDeliveries(): void
    {
        $this->deliveryRepository->deliveries = [$this->delivery(1), $this->delivery(2)];
        $this->givenPaymentsForDelivery(1, [$this->payment(3, '銀行振込')]);
        $this->givenPaymentsForDelivery(2, [
            $this->payment(3, '銀行振込'),
            $this->payment(4, '代金引換'),
        ]);

        $this->assertSame([3, 4], array_column($this->settings->formOptions()['choices'], 'id'));
    }

    public function testHiddenPaymentsAreNotChoices(): void
    {
        $this->givenPaymentsForDelivery(1, [
            $this->payment(3, '銀行振込'),
            $this->payment(4, '代金引換', visible: false),
        ]);

        $this->assertSame([3], array_column($this->settings->formOptions()['choices'], 'id'));
    }

    /**
     * @param array<int, Payment> $payments
     */
    private function givenPaymentsForDelivery(int $deliveryId, array $payments): void
    {
        $this->paymentRepository->paymentsByDelivery[$deliveryId] = $payments;
    }

    private function delivery(int $id): Delivery
    {
        $delivery = $this->createMock(Delivery::class);
        $delivery->method('getId')->willReturn($id);

        return $delivery;
    }

    private function payment(
        int $id,
        string $method,
        string $methodClass = OrderPaymentResolver::CASH_METHOD_CLASS,
        bool $visible = true
    ): Payment {
        $payment = $this->createMock(Payment::class);
        $payment->method('getId')->willReturn($id);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('isVisible')->willReturn($visible);
        $payment->method('getMethodClass')->willReturn($methodClass);

        return $payment;
    }
}

/**
 * テスト用の支払方法リポジトリ。
 *
 * `findPayments()` は配送ごとの支払方法を返し、`findAllowedPayments()` は
 * EC-CUBE 本体と同じ「全配送に共通する支払方法」の積集合を返す。
 */
final class FakePaymentRepository extends PaymentRepository
{
    /** @var array<int, Payment[]> 配送 ID => 支払方法 */
    public array $paymentsByDelivery = [];

    public int $findPaymentsCalls = 0;
    public int $findAllowedPaymentsCalls = 0;

    public function findPayments($delivery, $returnType = false)
    {
        $this->findPaymentsCalls++;

        return $this->paymentsByDelivery[(int) $delivery->getId()] ?? [];
    }

    public function findAllowedPayments($deliveries, $returnType = false)
    {
        $this->findAllowedPaymentsCalls++;

        $common = null;
        foreach ($deliveries as $delivery) {
            $payments = [];
            foreach ($this->findPayments($delivery, $returnType) as $payment) {
                $payments[(int) $payment->getId()] = $payment;
            }
            $common = $common === null ? $payments : array_intersect_key($common, $payments);
        }

        return $common ?? [];
    }
}

/**
 * テスト用の配送リポジトリ。visible な配送だけを返す。
 */
final class FakeDeliveryRepository extends DeliveryRepository
{
    /** @var Delivery[] */
    public array $deliveries = [];

    public function findBy(array $criteria, ?array $orderBy = null, $limit = null, $offset = null): array
    {
        return $this->deliveries;
    }
}
