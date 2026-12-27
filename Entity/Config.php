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

namespace Plugin\AiChatAssistant42\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * AI チャットアシスタントの設定を保持するエンティティ。
 *
 * プロバイダ・モデル・API キーなどのプラグイン設定を1行で管理する。
 *
 * @ORM\Entity
 * @ORM\Table(name="plg_ai_chat_assistant_config")
 */
class Config extends \Eccube\Entity\AbstractEntity
{
    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer", options={"unsigned":true})
     */
    private ?int $id = null;

    /**
     * @ORM\Column(type="string", length=32, options={"default":"openai"})
     */
    private string $provider = 'openai';

    /**
     * @ORM\Column(type="string", length=128, options={"default":"gpt-4o"})
     */
    private string $model = 'gpt-4o';

    /**
     * @ORM\Column(type="string", length=255, nullable=true)
     */
    private ?string $api_key_openai = null;

    /**
     * @ORM\Column(type="string", length=255, nullable=true)
     */
    private ?string $api_key_anthropic = null;

    /**
     * @ORM\Column(type="string", length=255, nullable=true)
     */
    private ?string $api_key_gemini = null;

    /**
     * @ORM\Column(type="text", nullable=true)
     */
    private ?string $system_prompt = null;

    /**
     * @ORM\Column(type="integer", options={"unsigned":true, "default":4096})
     */
    private int $max_tokens = 4096;

    /**
     * @ORM\Column(type="smallint", options={"default":0})
     */
    private int $is_enabled = 0;

    /**
     * 回答モード: 'hybrid' = ナレッジ+一般知識, 'knowledge_only' = ナレッジのみ
     *
     * @ORM\Column(type="string", length=32, options={"default":"hybrid"})
     */
    private string $response_mode = 'hybrid';

    /**
     * @ORM\Column(type="integer", options={"unsigned":true, "default":30})
     */
    private int $rate_limit_per_minute = 30;

    /**
     * 外部 AI 接続用のアクセストークン。
     *
     * 未設定でも `/mcp` は常に認証必須（fail-closed）で、静的トークンなしでは
     * OAuth（会員ログイン → 同意）でのみ接続できる（#23）。
     * 保存時は ApiKeyEncryptor（AES-256-GCM）で暗号化する。暗号文は base64 で
     * 4/3 倍 + 28 バイトに膨らむため、32 文字のトークンでも 128 文字に収まるよう
     * 512 文字にする（#32）。
     *
     * @ORM\Column(name="mcp_access_token", type="string", length=512, nullable=true)
     */
    private ?string $mcp_access_token = null;

    /**
     * CORS を許可するオリジン（カンマ/空白/改行区切り）。未設定なら `*`。
     *
     * @ORM\Column(name="mcp_allowed_origins", type="string", length=512, nullable=true)
     */
    private ?string $mcp_allowed_origins = null;

    /**
     * 注文系ツール（prepare_order / place_order）が使う支払方法の ID。
     *
     * dtb_payment の 4 件はすべて同じ決済クラス（Cash）なので、クラスや名前から
     * 銀行振込を特定できない。実行時の判断が文字列に依存しないよう、管理者が選んだ
     * ID を正本として保存する。未設定なら注文系ツールは閉じる。
     *
     * @ORM\Column(name="mcp_order_payment_id", type="integer", options={"unsigned":true}, nullable=true)
     */
    private ?int $mcp_order_payment_id = null;

    /**
     * CIMD（Client ID Metadata Document）の取得を許可するか（1 = 許可、0 = 拒否）。
     *
     * 既定は許可（1）。無効にすると client_id が https URL のクライアントは
     * コード内既定クライアントか DCR の登録済みでなければ拒否される（#34）。
     *
     * @ORM\Column(name="mcp_oauth_cimd_enabled", type="smallint", options={"default":1})
     */
    private int $mcp_oauth_cimd_enabled = 1;

    /**
     * 動的クライアント登録（DCR / POST /oauth/register）を許可するか（1 = 許可、0 = 拒否）。
     *
     * 既定は後方互換で許可（1）。無効にしても、登録済みのクライアント（DCR で
     * 既に登録されたもの）とコード内既定クライアント・CIMD（許可時）の解決は
     * そのまま使える（#29）。
     *
     * @ORM\Column(name="mcp_oauth_dcr_enabled", type="smallint", options={"default":1})
     */
    private int $mcp_oauth_dcr_enabled = 1;

    /**
     * MCP のカタログ・注文ツールから除外するカテゴリ ID（カンマ区切り）。
     *
     * 子孫カテゴリも含めて除外するかは実行時のポリシー側（ProductExclusionPolicy）
     * がカテゴリ階層をたどって展開する。未設定なら除外なし。
     *
     * @ORM\Column(name="mcp_excluded_category_ids", type="text", nullable=true)
     */
    private ?string $mcp_excluded_category_ids = null;

    /**
     * ダウンロード商品を注文対象外にするか（1 = 対象外、0 = 通常商品と同じ扱い）。
     *
     * 既定は有効（1）。EC-CUBE 4 は販売種別（mtb_sale_type）で通常商品とダウンロード
     * 商品を分けるため、ProductExclusionPolicy が販売種別名で判定する。
     *
     * @ORM\Column(name="mcp_exclude_download_products", type="smallint", options={"default":1})
     */
    private int $mcp_exclude_download_products = 1;

    /**
     * 外部 AI 接続（MCP）を有効にするか（1 = 有効、0 = 停止）。
     *
     * 既定は有効（1 = 従来動作）。0 にすると、`/mcp`・`/.well-known/mcp.json`・
     * OAuth のメタデータ・登録・認可・トークンのすべてを 404 で拒否する
     * （Service\McpAvailability が判定する）。
     *
     * @ORM\Column(name="mcp_enabled", type="smallint", options={"default":1})
     */
    private int $mcp_enabled = 1;

    /**
     * ChatGPT プラグインのガイドライン（禁止品目・物理商品・全年齢）を確認したか
     * （1 = 確認済み、0 = 未確認）。
     *
     * 既定は未確認（0）。店舗オーナーが管理画面でチェックする。0 の店舗はゲートウェイ
     * の掲載対象外とし、`/.well-known/mcp.json` の `termsAcknowledged` が false になる。
     *
     * @ORM\Column(name="mcp_terms_acknowledged", type="smallint", options={"default":0})
     */
    private int $mcp_terms_acknowledged = 0;

    /**
     * @ORM\Column(type="datetimetz")
     */
    private ?\DateTimeInterface $create_date = null;

    /**
     * @ORM\Column(type="datetimetz")
     */
    private ?\DateTimeInterface $update_date = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function setProvider(string $provider): self
    {
        $this->provider = $provider;
        return $this;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function setModel(string $model): self
    {
        $this->model = $model;
        return $this;
    }

    public function getApiKeyOpenai(): ?string
    {
        return $this->api_key_openai;
    }

    public function setApiKeyOpenai(?string $apiKeyOpenai): self
    {
        $this->api_key_openai = $apiKeyOpenai;
        return $this;
    }

    public function getApiKeyAnthropic(): ?string
    {
        return $this->api_key_anthropic;
    }

    public function setApiKeyAnthropic(?string $apiKeyAnthropic): self
    {
        $this->api_key_anthropic = $apiKeyAnthropic;
        return $this;
    }

    public function getApiKeyGemini(): ?string
    {
        return $this->api_key_gemini;
    }

    public function setApiKeyGemini(?string $apiKeyGemini): self
    {
        $this->api_key_gemini = $apiKeyGemini;
        return $this;
    }

    /**
     * 指定プロバイダの API キーをマスクして返す。
     *
     * 管理画面表示やログ出力で API キーを露呈しないよう、
     * 先頭を asterisk で隠し末尾4文字だけを表示する。
     * キーが未設定の場合は空文字を返す。
     */
    public function getMaskedApiKey(string $provider): string
    {
        $key = match ($provider) {
            'openai' => $this->api_key_openai,
            'anthropic' => $this->api_key_anthropic,
            'gemini' => $this->api_key_gemini,
            default => null,
        };

        if (!$key) {
            return '';
        }

        $length = strlen($key);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 4) . substr($key, -4);
    }

    public function getSystemPrompt(): ?string
    {
        return $this->system_prompt;
    }

    public function setSystemPrompt(?string $systemPrompt): self
    {
        $this->system_prompt = $systemPrompt;
        return $this;
    }

    public function getMaxTokens(): int
    {
        return $this->max_tokens;
    }

    public function setMaxTokens(int $maxTokens): self
    {
        $this->max_tokens = $maxTokens;
        return $this;
    }

    public function getIsEnabled(): int
    {
        return $this->is_enabled;
    }

    public function setIsEnabled(int $isEnabled): self
    {
        $this->is_enabled = $isEnabled;
        return $this;
    }

    public function getResponseMode(): string
    {
        return $this->response_mode;
    }

    public function setResponseMode(string $responseMode): self
    {
        $this->response_mode = $responseMode;
        return $this;
    }

    public function getRateLimitPerMinute(): int
    {
        return $this->rate_limit_per_minute;
    }

    public function setRateLimitPerMinute(int $rateLimitPerMinute): self
    {
        $this->rate_limit_per_minute = $rateLimitPerMinute;
        return $this;
    }

    /**
     * 外部 AI 接続用のトークン。未設定なら null。
     */
    public function getMcpAccessToken(): ?string
    {
        return $this->mcp_access_token;
    }

    public function setMcpAccessToken(?string $mcpAccessToken): self
    {
        $this->mcp_access_token = ($mcpAccessToken === null || $mcpAccessToken === '') ? null : $mcpAccessToken;
        return $this;
    }

    /**
     * CORS 許可オリジンの生文字列（未設定なら null）。
     */
    public function getMcpAllowedOrigins(): ?string
    {
        return $this->mcp_allowed_origins;
    }

    public function setMcpAllowedOrigins(?string $mcpAllowedOrigins): self
    {
        $trimmed = $mcpAllowedOrigins === null ? '' : trim($mcpAllowedOrigins);
        $this->mcp_allowed_origins = ($trimmed === '') ? null : $trimmed;
        return $this;
    }

    /**
     * 注文系ツールが使う支払方法の ID（未設定なら null）。
     */
    public function getMcpOrderPaymentId(): ?int
    {
        return $this->mcp_order_payment_id;
    }

    /**
     * 支払方法の ID を設定する。0 以下は「未設定」として null に寄せる。
     */
    public function setMcpOrderPaymentId(?int $mcpOrderPaymentId): self
    {
        $this->mcp_order_payment_id = ($mcpOrderPaymentId === null || $mcpOrderPaymentId <= 0)
            ? null
            : $mcpOrderPaymentId;

        return $this;
    }

    /**
     * CIMD 取得の許可設定（1 = 許可、0 = 拒否）。
     */
    public function getMcpOAuthCimdEnabled(): int
    {
        return $this->mcp_oauth_cimd_enabled;
    }

    public function setMcpOAuthCimdEnabled(int $enabled): self
    {
        $this->mcp_oauth_cimd_enabled = $enabled === 1 ? 1 : 0;

        return $this;
    }

    /**
     * DCR（動的クライアント登録）の許可設定（1 = 許可、0 = 拒否）。
     */
    public function getMcpOAuthDcrEnabled(): int
    {
        return $this->mcp_oauth_dcr_enabled;
    }

    public function setMcpOAuthDcrEnabled(int $enabled): self
    {
        $this->mcp_oauth_dcr_enabled = $enabled === 1 ? 1 : 0;

        return $this;
    }

    /**
     * 除外するカテゴリ ID の一覧。
     *
     * @return array<int, int>
     */
    public function getMcpExcludedCategoryIds(): array
    {
        if ($this->mcp_excluded_category_ids === null || trim($this->mcp_excluded_category_ids) === '') {
            return [];
        }

        $ids = [];
        foreach (preg_split('/[\s,]+/', trim($this->mcp_excluded_category_ids)) ?: [] as $part) {
            if (ctype_digit($part) && (int) $part > 0) {
                $ids[(int) $part] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * 除外するカテゴリ ID を設定する。空なら未設定（null）に寄せる。
     *
     * @param array<int|string>|string|null $categoryIds
     */
    public function setMcpExcludedCategoryIds(array|string|null $categoryIds): self
    {
        $parts = is_array($categoryIds)
            ? $categoryIds
            : (preg_split('/[\s,]+/', (string) $categoryIds) ?: []);

        $ids = [];
        foreach ($parts as $part) {
            $value = is_int($part)
                ? $part
                : (is_string($part) && ctype_digit(trim($part)) ? (int) trim($part) : 0);
            if ($value > 0) {
                $ids[$value] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);
        $this->mcp_excluded_category_ids = $ids === [] ? null : implode(',', $ids);

        return $this;
    }

    /**
     * ダウンロード商品を注文対象外にするか（1 = 対象外、0 = 許可）。
     */
    public function getMcpExcludeDownloadProducts(): int
    {
        return $this->mcp_exclude_download_products;
    }

    public function setMcpExcludeDownloadProducts(int $enabled): self
    {
        $this->mcp_exclude_download_products = $enabled === 1 ? 1 : 0;

        return $this;
    }

    /**
     * 外部 AI 接続（MCP）を有効にするか（1 = 有効、0 = 停止）。
     */
    public function getMcpEnabled(): int
    {
        return $this->mcp_enabled;
    }

    public function setMcpEnabled(int $enabled): self
    {
        $this->mcp_enabled = $enabled === 1 ? 1 : 0;

        return $this;
    }

    /**
     * ChatGPT プラグインのガイドラインの確認（1 = 確認済み、0 = 未確認）。
     */
    public function getMcpTermsAcknowledged(): int
    {
        return $this->mcp_terms_acknowledged;
    }

    public function setMcpTermsAcknowledged(int $acknowledged): self
    {
        $this->mcp_terms_acknowledged = $acknowledged === 1 ? 1 : 0;

        return $this;
    }

    public function getCreateDate(): ?\DateTimeInterface
    {
        return $this->create_date;
    }

    public function setCreateDate(\DateTimeInterface $createDate): self
    {
        $this->create_date = $createDate;
        return $this;
    }

    public function getUpdateDate(): ?\DateTimeInterface
    {
        return $this->update_date;
    }

    public function setUpdateDate(\DateTimeInterface $updateDate): self
    {
        $this->update_date = $updateDate;
        return $this;
    }
}
