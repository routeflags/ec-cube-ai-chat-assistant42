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

use Eccube\Repository\BaseInfoRepository;
use Plugin\AiChatAssistant42\Repository\ChatLogRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use DateTime;

/**
 * AIチャットの「メールで返信依頼」2通送信を担うサービス.
 *
 * - ユーザー宛: 受付確認（セッションID・受付日時のみ。会話の文面は載せない）
 * - 管理者宛: 通知（履歴付き。管理画面の URL から全文を確認できる）
 *
 * ユーザー宛に履歴を載せると、任意の宛先を指定できるリクエストから
 * チャットで書いた文面を店舗ドメインのメールとして送らせられる（#30）。
 * 履歴は管理者宛だけに含める。
 *
 * BaseInfo はコンストラクタでキャッシュせず、メソッド内で都度取得する
 * （管理画面で更新される可能性に対応）。
 */
class EmailReplyService
{
    private const FALLBACK_FROM_DOMAIN = 'example.com';
    private const FALLBACK_FROM = 'no-reply@example.com';

    public function __construct(
        private MailerInterface $mailer,
        private BaseInfoRepository $baseInfoRepository,
        private ChatLogger $chatLogger,
        private LoggerInterface $logger,
        private ?ShopContextService $shopContextService = null,
        private ?EmailHashService $emailHashService = null,
        private ?ChatLogRepository $chatLogRepository = null,
    ) {
    }

    /**
     * ユーザー宛と管理者宛の2通を送信する.
     *
     * 1通失敗してももう1通は試行し、例外は再スローせず warning に留める。
     * EmailHashService 注入時は DB の enc を復号して送信先を解決し、
     * 復号失敗時は引数の平文にフォールバックする（I-30 対応）。
     */
    public function sendBoth(string $sessionId, string $userEmail): void
    {
        $history = $this->chatLogger->fetchSessionHistory($sessionId, 10);
        $baseInfo = $this->baseInfoRepository->get();
        $effectiveEmail = $this->resolveEffectiveEmail($sessionId, $userEmail);

        try {
            $this->sendUserConfirmation($sessionId, $effectiveEmail, $baseInfo);
        } catch (TransportExceptionInterface | \InvalidArgumentException $e) {
            $this->logger->warning(
                'ユーザー宛確認メールの送信に失敗しました',
                $this->failureContext($sessionId, $effectiveEmail, $e)
            );
        }

        try {
            $this->sendAdminNotification($sessionId, $effectiveEmail, $history, $baseInfo);
        } catch (TransportExceptionInterface | \InvalidArgumentException $e) {
            $this->logger->warning(
                '管理者宛通知メールの送信に失敗しました',
                $this->failureContext($sessionId, $effectiveEmail, $e)
            );
        }
    }

    /**
     * メール送信失敗時のログ文脈。
     *
     * メールアドレスは平文で残さない（#39）。ログ上で追跡するには
     * ハッシュと session_id で足りる。例外メッセージに含まれる
     * アドレスも伏せる。
     *
     * @return array<string, string>
     */
    private function failureContext(string $sessionId, string $email, \Throwable $e): array
    {
        return [
            'session_id' => $sessionId,
            'email_hash' => $this->emailHash($email),
            'error' => self::scrubEmailAddresses($e->getMessage()),
        ];
    }

    /**
     * ログ照合用のメールハッシュ（EmailHashService 注入時は同じ規則を使う）。
     */
    private function emailHash(string $email): string
    {
        if ($this->emailHashService !== null) {
            return $this->emailHashService->hash($email);
        }

        return hash('sha256', strtolower(trim($email)));
    }

    /**
     * 例外メッセージ等に含まれるメールアドレスを伏せる。
     */
    private static function scrubEmailAddresses(string $message): string
    {
        $scrubbed = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $message);

        return $scrubbed ?? $message;
    }

    /**
     * 送信に使うメールアドレスを解決する.
     *
     * EmailHashService + ChatLogRepository がある場合は DB の enc を
     * 優先的に復号して使う。復号結果が不正なメール形式の場合は
     * 引数の平文にフォールバックする。
     */
    private function resolveEffectiveEmail(string $sessionId, string $fallbackEmail): string
    {
        if ($this->emailHashService === null || $this->chatLogRepository === null) {
            return $fallbackEmail;
        }

        try {
            $encOrPlain = $this->chatLogRepository->fetchLatestEmailEnc($sessionId);
            if ($encOrPlain === null || $encOrPlain === '') {
                return $fallbackEmail;
            }

            // enc が平文（旧データ）の場合はそのまま返す
            if (filter_var($encOrPlain, FILTER_VALIDATE_EMAIL) !== false) {
                return $encOrPlain;
            }

            $decrypted = $this->emailHashService->decrypt($encOrPlain);
            if (filter_var($decrypted, FILTER_VALIDATE_EMAIL) !== false) {
                return $decrypted;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('メール復号に失敗しフォールバックします', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
        }

        return $fallbackEmail;
    }

    /**
     * ユーザー宛の受付確認メールを送信する.
     *
     * チャット履歴は含めない（任意の宛先へ文面を送らせないため。#30）。
     */
    private function sendUserConfirmation(string $sessionId, string $userEmail, $baseInfo): void
    {
        $fromEmail = $this->resolveFromAddress($baseInfo);
        $shopName = $baseInfo->getShopName() ?: 'このショップ';
        $adminTo = $this->resolveAdminTo($baseInfo);

        $email = (new Email())
            ->from(new Address($fromEmail, $shopName . ' サポート'))
            ->to($this->toAddress($userEmail))
            ->subject(sprintf('【%s】お問い合わせを承りました（セッション: %s）', $shopName, $sessionId))
            ->text($this->buildUserBody($sessionId, $userEmail, $shopName));

        // Reply-To は管理者宛（なければ From と同じ）
        $replyTo = $adminTo ?: $fromEmail;
        $email->replyTo($this->toAddress($replyTo));

        $this->mailer->send($email);
    }

    /**
     * 管理者宛の通知メールを送信する.
     *
     * 管理者宛アドレスが空の場合はスキップし warning を残す。
     */
    private function sendAdminNotification(string $sessionId, string $userEmail, array $history, $baseInfo): void
    {
        $adminTo = $this->resolveAdminTo($baseInfo);
        if ($adminTo === '') {
            $this->logger->warning('管理者宛メールアドレスが未設定のため通知をスキップしました', [
                'session_id' => $sessionId,
            ]);
            return;
        }

        $fromEmail = $this->resolveFromAddress($baseInfo);
        $shopName = $baseInfo->getShopName() ?: 'このショップ';

        $email = (new Email())
            ->from(new Address($fromEmail, $shopName . ' サポート'))
            ->to($this->toAddress($adminTo))
            ->replyTo($this->toAddress($userEmail))
            ->subject(sprintf('[要対応] AIチャットでメール返信依頼: %s (%s)', $userEmail, $sessionId))
            ->text($this->buildAdminBody($sessionId, $userEmail, $history));

        $this->mailer->send($email);
    }

    /**
     * RFC違反の local part を "" でクォートして Address を生成する.
     *
     * MailService::convertRFCViolatingEmail 相当。
     * eccube_rfc_email_check が false のときのみクォートが必要だが、
     * 本サービスは false を前提に常に検査する。
     *
     * @internal 外部公開APIではない。テストのため public としている。
     */
    public function toAddress(string $email): Address
    {
        // eccube_rfc_email_check=false 前提で RFC 準拠チェック
        // MailService::convertRFCViolatingEmail 相当を再実装
        $wsp = '[\x20\x09]';
        $vchar = '[\x21-\x7e]';
        $quotedPair = "\\\\(?:$vchar|$wsp)";
        $qtext = '[\x21\x23-\x5b\x5d-\x7e]';
        $qcontent = "(?:$qtext|$quotedPair)";
        $quotedString = "\"$qcontent*\"";
        $atext = '[a-zA-Z0-9!#$%&\'*+\-\/\=?^_`{|}~]';
        $dotAtom = "$atext+(?:[.]$atext+)*";
        $localPart = "(?:$dotAtom|$quotedString)";
        $domain = $dotAtom;
        $addrSpec = "{$localPart}[@]$domain";
        $regexp = "/\\A{$addrSpec}\\z/";

        if (!preg_match($regexp, $email)) {
            // local part をエスケープしてからクォートする（" と \ をエスケープ）
            $email = preg_replace_callback('/^(.*)@(.*)$/', static function (array $m): string {
                $local = str_replace(['\\', '"'], ['\\\\', '\\"'], $m[1]);
                return '"' . $local . '"@' . $m[2];
            }, $email);
        }

        return new Address($email);
    }

    private function resolveFromAddress($baseInfo): string
    {
        $from = $baseInfo->getEmail03();
        if (!empty($from)) {
            return $from;
        }
        $from = $baseInfo->getEmail01();
        if (!empty($from)) {
            return $from;
        }
        return self::FALLBACK_FROM;
    }

    private function resolveAdminTo($baseInfo): string
    {
        $to = $baseInfo->getEmail02();
        if (!empty($to)) {
            return $to;
        }
        $to = $baseInfo->getEmail01();
        if (!empty($to)) {
            return $to;
        }
        return '';
    }

    private function buildUserBody(string $sessionId, string $userEmail, string $shopName): string
    {
        $now = (new DateTime())->format('Y-m-d H:i');

        return <<<BODY
{$userEmail} 様

お問い合わせありがとうございます。
以下の内容で承りました。2営業日以内にご連絡いたします。

────────────────────
セッションID: {$sessionId}
お問い合わせ日時: {$now}
────────────────────

※ このメールにはチャットの会話内容は含まれません。
ご返信の際は別途お問い合わせフォームをご利用ください。

{$shopName}
{$this->getShopUrl()}
BODY;
    }

    private function buildAdminBody(string $sessionId, string $userEmail, array $history): string
    {
        $now = (new DateTime())->format('Y-m-d H:i');
        $historyText = $this->formatHistory($history);

        return <<<BODY
新規メール返信依頼が届きました。

ユーザー: {$userEmail}
セッション: {$sessionId}
日時: {$now}

チャット履歴:
────────────────────
{$historyText}
────────────────────

管理画面: {$this->getAdminHistoryUrl()}
BODY;
    }

    private function formatHistory(array $history): string
    {
        if (empty($history)) {
            return '履歴なし';
        }

        $lines = [];
        foreach ($history as $entry) {
            $role = ($entry['role'] ?? '') === 'user' ? 'ユーザー' : 'AI';
            $content = $entry['content'] ?? '';
            $lines[] = "{$role}: {$content}";
        }

        return implode("\n", $lines);
    }

    private function getShopUrl(): string
    {
        if ($this->shopContextService !== null) {
            $baseUrl = $this->shopContextService->getBaseUrl();
            if ($baseUrl !== '') {
                return rtrim($baseUrl, '/') . '/';
            }
        }
        // フォールバック: 管理画面URLはルーティングから生成できない場合でも相対で案内
        return '/';
    }

    private function getAdminHistoryUrl(): string
    {
        if ($this->shopContextService !== null) {
            return $this->shopContextService->getAdminHistoryUrl();
        }
        return '/admin/ai-chat-assistant/history';
    }
}
