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
use Plugin\AiChatAssistant42\Entity\Config;
use Psr\Log\LoggerInterface;

/**
 * チャットフローをオーケストレーションするサービス。
 *
 * アクセス制限チェック → シナリオマッチ → ナレッジ注入 → AI 呼び出し を一連で行う。
 */
class ChatFlowService
{
    private const KNOWLEDGE_CONTEXT_MAX = 4000;
    private const SNIPPET_MAX = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?TwigPlainTextExtractor $textExtractor = null,
        private ?LoggerInterface $logger = null,
        private ?ShopContextService $shopContextService = null,
        private ?\Symfony\Component\HttpFoundation\RequestStack $requestStack = null,
        private ?AccessRuleService $accessRuleService = null,
    ) {
        $this->textExtractor ??= new TwigPlainTextExtractor();
    }

    /**
     * アクセス制限をチェックし、許可されているか判定する。
     *
     * ルールの評価（IP・時間帯・禁止キーワードと `action` の意味論）は
     * AccessRuleService を正本とし、本クラスは接続元 IP の解決と委譲のみを行う。
     *
     * @SuppressWarnings(PHPMD.Superglobals)
     * @return array{allowed: bool, reason?: string}
     */
    public function checkAccessRules(string $sessionId, string $userMessage = ''): array
    {
        // $sessionId は監査ログと将来のセッション紐づけのためにログへ記録する
        $this->logger?->debug('checkAccessRules', ['sessionId' => $sessionId, 'messageLength' => mb_strlen($userMessage)]);

        if ($this->accessRuleService === null) {
            // 本番の DI では必ず注入される。手動組み立て時に黙って制御を落とさないよう警告を残す。
            $this->logger?->warning('AccessRuleService が未注入のためアクセスルールの評価をスキップしました');

            return ['allowed' => true];
        }

        return $this->accessRuleService->checkRequest($this->resolveClientIp(), $userMessage);
    }

    /**
     * 接続元 IP を解決する（trusted_proxies 考慮の Request を優先）。
     *
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    private function resolveClientIp(): string
    {
        return $this->requestStack?->getCurrentRequest()?->getClientIp()
            ?? ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    /**
     * シナリオをマッチングし、一致したものがあれば返す。
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     * @return array{matched: bool, response?: string, response_type?: string}
     */
    public function matchScenario(string $userMessage): array
    {
        $conn = $this->entityManager->getConnection();

        $scenarios = $conn->fetchAllAssociative(
            'SELECT trigger_keyword, trigger_type, response_text, response_type, priority'
            . ' FROM plg_ai_chat_assistant_scenario'
            . ' WHERE is_active = 1'
            . ' ORDER BY priority DESC'
        );

        foreach ($scenarios as $scenario) {
            $matched = false;

            switch ($scenario['trigger_type']) {
                case 'exact':
                    $matched = mb_strtolower($userMessage) === mb_strtolower($scenario['trigger_keyword']);
                    break;
                case 'contains':
                    $matched = mb_strpos(mb_strtolower($userMessage), mb_strtolower($scenario['trigger_keyword'])) !== false;
                    break;
                case 'regex':
                    $matched = RegexMatcher::matches($scenario['trigger_keyword'], $userMessage);
                    break;
            }

            if ($matched) {
                return [
                    'matched' => true,
                    'response' => $scenario['response_text'],
                    'response_type' => $scenario['response_type'],
                ];
            }
        }

        return ['matched' => false];
    }

    /**
     * 有効なナレッジを取得し、システムプロンプトに追加する文脈を返す。
     * DB例外時は空文字を返し、チャット全体を停止させない。
     */
    public function buildKnowledgeContext(): string
    {
        try {
            $conn = $this->entityManager->getConnection();

            $knowledge = $conn->fetchAllAssociative(
                'SELECT title, content, category FROM plg_ai_chat_assistant_knowledge'
                . ' WHERE is_active = 1'
                . ' ORDER BY display_order ASC, id ASC'
                . ' LIMIT 50'
            );

            if (empty($knowledge)) {
                return '';
            }

            $context = "\n\n## ナレッジベース（FAQ・商品情報）\n";
            $maxLength = self::KNOWLEDGE_CONTEXT_MAX;
            $currentLength = 0;

            foreach ($knowledge as $item) {
                $category = $item['category'] ? "【{$item['category']}】" : '';
                $content = mb_substr($item['content'], 0, self::SNIPPET_MAX);
                $entry = "- {$category}{$item['title']}: {$content}\n";

                if ($currentLength + mb_strlen($entry) > $maxLength) {
                    break;
                }
                $context .= $entry;
                $currentLength += mb_strlen($entry);
            }

            return $context;
        } catch (\Throwable $e) {
            $this->logger?->warning('buildKnowledgeContext failed: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * 後方互換: ヘルプは汎用化により廃止。DB のナレッジのみを利用する。
     * カスタムヘルプ（app/template/default/Help/*.twig）は参照しない。
     *
     * @deprecated
     */
    public function buildHelpContext(): string
    {
        return '';
    }

    /**
     * 後方互換: ニュース/ガイドは汎用化により廃止。DB のナレッジのみを利用する。
     * dtb_news への依存を除去し、常に空文字を返す。
     *
     * @deprecated
     */
    public function buildGuideNewsContext(): string
    {
        return '';
    }

    /**
     * システムプロンプトにナレッジを統合する。
     *
     * response_mode が 'knowledge_only' の場合、ナレッジベースと
     * search_products で取得した商品情報の範囲で回答し、該当情報がない場合は
     * 「該当情報がございません」と返して管理者への連絡を促す。
     * ヘルプ・ガイド・ニュースのコンテキストも常時付与する。
     *
     * @param string $pageContextBlock PageContextService::buildBlock() の戻り値（空文字なら追記しない）
     */
    public function buildSystemPrompt(Config $config, string $pageContextBlock = ''): string
    {
        $basePrompt = $config->getSystemPrompt() ?? '';
        if (empty($basePrompt)) {
            $basePrompt = 'あなたは親切なアシスタントです。ユーザーの質問に丁寧に回答してください。';
        }

        // 汎用化: ショップのベースURLを ShopContextService から取得（特定ドメイン固定を避ける）
        $shopBaseUrl = $this->shopContextService?->getBaseUrl() ?? '';
        $shopBaseLabel = $shopBaseUrl !== '' ? $shopBaseUrl : '当ショップ';
        // 外部サイト参照禁止ルール（管理者設定に関わらず常に適用）- 汎用プラグイン向けにドメイン固定を除去
        // データソースは DB のナレッジ（plg_ai_chat_assistant_knowledge）と商品DB（ツール経由）のみ。ヘルプ/ニュース/記事は参照しない
        $basePrompt .= "\n\n## 重要なルール\n"
            . "- 外部サイト（ウェブサイト・URL）へのリンクや参照は一切含めないでください。\n"
            . "- 回答は提供される商品情報とナレッジベースのみを根拠にしてください。\n"
            . "- 外部の情報源を引用しないでください。\n"
            . "- 当ショップ（{$shopBaseLabel}）のページを案内する際は、必ず絶対URLで出力してください。相対パスや https://www.example.com は使用しないでください。\n"
            . "- 商品を推薦する際は、商品名を [商品名]({$shopBaseLabel}/products/detail/{id}) の形式でリンク化し、3-5件を箇条書きで提示してください。\n"
            . "- リンクはクリック可能な markdown 形式で出力し、ユーザーがスムーズに商品ページへ遷移できるようにしてください。\n";

        // 商品検索の進め方。ツール説明（ProductToolDefinition）だけでは
        // 検索が 0 件のときにそのまま「見つかりません」と回答して終わっていたため、
        // 語を変えた再試行と、取得した結果に基づく回答をここで指示する。
        $basePrompt .= "\n\n## 商品検索の進め方\n"
            . "- 商品について聞かれたら、推測で答えず search_products で検索してください。商品名・型番・ブランド名など、思いつく語で検索します。\n"
            . "- 0 件の結果が返っても、すぐに「見つかりません」と答えず、語を分割する・短くする・別の言い方やブランド名・型番に変えて再検索してください。\n"
            . "- それでも見つからないときは get_categories でカテゴリを確認し、カテゴリを指定した検索や get_category_products も試してください。\n"
            . "- 見つかった商品は関連性の高い順に、商品名と URL（または商品コード）を示して答えてください。詳細が必要なときは get_product_detail で確認します。\n"
            . "- 在庫・価格・販売状態は、取得した結果に基づいて答えてください。推測で書かないでください。\n";

        $knowledgeContext = $this->buildKnowledgeContext();
        $responseMode = $config->getResponseMode();

        // 汎用化: ナレッジのみを注入（ヘルプ/ニュース/記事は参照しない）
        $combinedContext = $knowledgeContext;

        if ($combinedContext !== '' && $responseMode === 'knowledge_only') {
            // 厳格モード: ナレッジベースと search_products で取得した商品情報だけを根拠にする
            // （商品検索の指示は knowledge_only でも残すため、根拠の範囲に商品情報を含める）
            $combinedContext .= "\n\n上記のナレッジベースと、search_products で取得した商品情報のみを根拠に回答してください。"
                . "該当する情報がない場合は「申し訳ございません。該当する情報がございません。"
                . "メールにてお問い合わせください。」と回答してください。";
        }
        if ($combinedContext !== '' && $responseMode !== 'knowledge_only') {
            // ハイブリッド: ナレッジを参照しつつ、一般的知識も許可
            $combinedContext .= "\n\n上記のナレッジベースを参照して回答してください。"
                . "該当する情報がない場合は、一般的な知識で回答してください。";
        }
        if ($combinedContext === '' && $responseMode === 'knowledge_only') {
            // コンテキストが空でも knowledge_only モードなら制限を維持する。
            // 商品検索の結果（商品情報）は根拠にできるため、ナレッジが空でも
            // 無条件に「該当情報なし」と断定せず、根拠が無いときだけその文言を使う。
            $combinedContext .= "\n\n現在ナレッジが登録されていません。"
                . "search_products で取得した商品情報のみを根拠に回答してください。"
                . "該当する情報がない場合は「申し訳ございません。該当する情報がございません。"
                . "メールにてお問い合わせください。」と回答してください。";
        }

        // 初回送信時のページコンテキスト（閲覧中ページ・商品情報）を追記
        if ($pageContextBlock !== '') {
            $combinedContext .= $pageContextBlock;
        }

        return $basePrompt . $combinedContext;
    }
}
