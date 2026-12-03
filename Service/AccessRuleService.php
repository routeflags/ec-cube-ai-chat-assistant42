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

use Plugin\AiChatAssistant42\Repository\AccessRuleRepository;
use Psr\Log\LoggerInterface;

/**
 * アクセスルールに基づく入力フィルタリングを担当するサービス。
 *
 * ユーザーの入力に対して IP・時間帯・禁止キーワードの
 * 3種ルールを評価し、チャットへのアクセス可否を判定する。
 * ルールの `action` 列（deny / throttle / allow）の意味論は本サービスが正本:
 * - deny: 拒否する
 * - throttle: 許可するが、速度制限のトリガーとしてログに記録する（拒否はしない）
 * - allow: 拒否しない（deny に優先しない。deny に一致したルールが 1 件でもあれば拒否）
 */
class AccessRuleService
{
    /**
     * 拒否時に利用者へ返すメッセージ（ルール種別ごと）。
     */
    private const DENY_REASONS = [
        'ip' => 'IP アドレスがブロックされています。',
        'time' => 'サービス提供時間外です。',
        'block_keyword' => '入力された内容に使用できないキーワードが含まれています。',
    ];

    /**
     * 既定の拒否メッセージ（未知のルール種別）。
     */
    private const DEFAULT_DENY_REASON = 'アクセスが制限されています。';

    public function __construct(
        private AccessRuleRepository $accessRuleRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * 入力値がルールに合致していないか（＝アクセス許可されるか）を判定する。
     *
     * すべての有効ルールを評価し、いずれかのルールで deny と判定された場合は false を返す。
     * throttle の場合はスロットリング処理のトリガーとしてログに記録する。
     *
     * @param string $input ユーザー入力文字列（ip なら IP、block_keyword なら本文）
     * @param string $type  ルール種別 (ip / time / block_keyword)
     */
    public function isAllowed(string $input, string $type): bool
    {
        return $this->evaluate($input, $type)['allowed'];
    }

    /**
     * チャット 1 リクエスト分の可否を判定する（IP・時間帯・禁止キーワード）。
     *
     * アクセスルールの判定はこのサービスを正本とし、呼び出し側は
     * ルール種別ごとの入力（IP は接続元 IP、block_keyword は本文）を渡すだけでよい。
     * 拒否された場合は利用者向けの理由を含めて返す。
     *
     * @return array{allowed: bool, reason?: string}
     */
    public function checkRequest(string $clientIp, string $userMessage): array
    {
        // 種別ごとに評価対象の入力が異なるため、ここで対応付ける。
        // 接続元 IP が不明な場合（CLI・プロキシ未設定など）は IP ルールを評価しない
        // （従来の挙動を維持し、空の IP で全リクエストを拒否しない）。
        $inputs = [
            'time' => '',
            'block_keyword' => $userMessage,
        ];
        if ($clientIp !== '') {
            $inputs = ['ip' => $clientIp] + $inputs;
        }

        foreach ($inputs as $type => $input) {
            $result = $this->evaluate($input, $type);
            if (!$result['allowed']) {
                return $result;
            }
        }

        return ['allowed' => true];
    }

    /**
     * 単一ルール種別の評価。拒否理由まで返す。
     *
     * @return array{allowed: bool, reason?: string}
     */
    private function evaluate(string $input, string $type): array
    {
        try {
            foreach ($this->accessRuleRepository->findMatchingRules($input, $type) as $rule) {
                if ($rule->getAction() === 'deny') {
                    $this->logger->info('アクセスルールにより拒否されました', [
                        'rule_id' => $rule->getId(),
                        'rule_type' => $rule->getRuleType(),
                        'rule_value' => $rule->getRuleValue(),
                        'input' => mb_substr($input, 0, 100),
                    ]);

                    return [
                        'allowed' => false,
                        'reason' => self::DENY_REASONS[$type] ?? self::DEFAULT_DENY_REASON,
                    ];
                }

                if ($rule->getAction() === 'throttle') {
                    $this->logger->info('アクセススロットリングが適用されました', [
                        'rule_id' => $rule->getId(),
                        'rule_type' => $rule->getRuleType(),
                        'rule_value' => $rule->getRuleValue(),
                    ]);
                    // throttle は許可するが、ログに記録して後続の処理で速度制限を適用可能
                }
            }

            return ['allowed' => true];
        } catch (\Throwable $e) {
            // ルール評価に失敗した場合はフェイルセーフで許可する
            $this->logger->error('アクセスルール評価中にエラーが発生しました', [
                'error' => $e->getMessage(),
                'input' => mb_substr($input, 0, 100),
                'type' => $type,
            ]);

            return ['allowed' => true];
        }
    }
}
