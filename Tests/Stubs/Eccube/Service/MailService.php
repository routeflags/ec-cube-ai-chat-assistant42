<?php

namespace Eccube\Service;

use Eccube\Entity\Order;

/**
 * EC-CUBE 4.2 のメール送信サービス。プラグイン単体のテスト用最小スタブ。
 *
 * 注文確定メールはコミット後に送る。失敗しても注文は成立させるので、
 * テストでは「送ったか」「例外を握ったか」だけを見る。
 */
class MailService
{
    public function sendOrderMail(Order $Order)
    {
        return 0;
    }
}
