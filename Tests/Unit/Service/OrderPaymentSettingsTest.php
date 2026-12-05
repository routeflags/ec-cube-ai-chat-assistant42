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
 */
class OrderPaymentSettingsTest extends TestCase
{
    /** @var PaymentRepository&MockObject */
    private PaymentRepository $paymentRepository;

    /** @var DeliveryRepository&MockObject */
    private DeliveryRepository $deliveryRepository;

    private OrderPaymentSettings $settings;

    protected function setUp(): void
    {
        $this->paymentRepository = $this->createMock(PaymentRepository::class);
        $this->deliveryRepository = $this->createMock(DeliveryRepository::class);
        $this->deliveryRepository->method('findBy')
            ->willReturn([$this->createMock(Delivery::class)]);

        $this->settings = new OrderPaymentSettings($this->paymentRepository, $this->deliveryRepository);
    }

    public function testChoicesContainOnlyCashPayments(): void
    {
        $this->givenAllowedPayments([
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
        $this->givenAllowedPayments([
            $this->payment(4, '代金引換'),
            $this->payment(1, '郵便振替'),
            $this->payment(3, '銀行振込'),
        ]);

        $this->assertSame([1, 3, 4], array_column($this->settings->formOptions()['choices'], 'id'));
    }

    public function testDefaultIsTheOnlyBankTransfer(): void
    {
        $this->givenAllowedPayments([
            $this->payment(1, '郵便振替'),
            $this->payment(3, '銀行振込'),
            $this->payment(4, '代金引換'),
        ]);

        $this->assertSame(3, $this->settings->formOptions()['default']);
    }

    public function testDefaultIsNullWithoutBankTransfer(): void
    {
        $this->givenAllowedPayments([
            $this->payment(1, '郵便振替'),
            $this->payment(4, '代金引換'),
        ]);

        $this->assertNull($this->settings->formOptions()['default'], '推測できないときは未選択');
    }

    public function testDefaultIsNullWithMultipleBankTransfers(): void
    {
        $this->givenAllowedPayments([
            $this->payment(2, '銀行振込（前払）'),
            $this->payment(3, '銀行振込（後払）'),
        ]);

        $this->assertNull($this->settings->formOptions()['default'], '複数候補なら選ばない');
    }

    public function testIsAllowedChoiceUsesTheCurrentCandidates(): void
    {
        $this->givenAllowedPayments([$this->payment(3, '銀行振込')]);

        $this->assertTrue($this->settings->isAllowedChoice(3));
        $this->assertFalse($this->settings->isAllowedChoice(4), '候補にない ID は拒否');
        $this->assertFalse($this->settings->isAllowedChoice(0), '0 は未設定');
    }

    public function testNoDeliveriesMeansNoChoices(): void
    {
        $this->deliveryRepository = $this->createMock(DeliveryRepository::class);
        $this->deliveryRepository->method('findBy')->willReturn([]);
        $this->paymentRepository->expects($this->never())->method('findAllowedPayments');
        $settings = new OrderPaymentSettings($this->paymentRepository, $this->deliveryRepository);

        $this->assertSame(['choices' => [], 'default' => null], $settings->formOptions());
    }

    /**
     * @param array<int, Payment> $payments
     */
    private function givenAllowedPayments(array $payments): void
    {
        $this->paymentRepository->method('findAllowedPayments')->willReturnCallback(
            static function () use ($payments): array {
                $allowed = [];
                foreach ($payments as $payment) {
                    $allowed[(int) $payment->getId()] = $payment;
                }

                return $allowed;
            }
        );
    }

    private function payment(
        int $id,
        string $method,
        string $methodClass = OrderPaymentResolver::CASH_METHOD_CLASS
    ): Payment {
        $payment = $this->createMock(Payment::class);
        $payment->method('getId')->willReturn($id);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('isVisible')->willReturn(true);
        $payment->method('getMethodClass')->willReturn($methodClass);

        return $payment;
    }
}
