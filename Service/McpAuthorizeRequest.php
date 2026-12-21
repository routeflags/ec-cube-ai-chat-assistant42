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

/**
 * 検証済みの認可リクエスト（GET /authorize のクエリ相当）。
 *
 * 同意画面の表示、同意後のコード発行、ログイン後の戻り先に使う。
 * 検証を通った値しか持たないため、ここから組み立てるリダイレクトは
 * 登録済み redirect_uri にしか向かない。
 */
final class McpAuthorizeRequest
{
    /**
     * @param array<int, string> $scopes
     * @param bool               $clientVerified 組み込みの既定クライアント（当店が確認済み）か（#29）
     * @param string|null        $clientRegisteredAt DCR での登録日時（Y-m-d H:i:s）
     * @param string|null        $clientRegisteredIpHash DCR 登録元 IP の SHA-256
     */
    public function __construct(
        private string $clientId,
        private string $clientName,
        private string $redirectUri,
        private array $scopes,
        private string $codeChallenge,
        private string $state,
        private string $resource,
        private string $issuer = '',
        private bool $clientVerified = false,
        private ?string $clientRegisteredAt = null,
        private ?string $clientRegisteredIpHash = null,
    ) {
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    /**
     * 同意画面に出す接続元の表示名（例: ChatGPT）。
     *
     * DCR / CIMD のクライアントでは自称名なので、そのまま信じない
     * （{@see McpAuthorizeRequest::isClientVerified()} で確認済みかを見る）。
     */
    public function getClientName(): string
    {
        return $this->clientName;
    }

    /**
     * 当店が確認済みの組み込み既定クライアントか（#29）。
     *
     * false のクライアント（DCR 登録 / CIMD）は、名前を自称できるため同意画面で
     * 「未確認のアプリ」と明示する。
     */
    public function isClientVerified(): bool
    {
        return $this->clientVerified;
    }

    /**
     * 同意画面に必ず出す接続先 origin（scheme + host + 必要なら port）。
     *
     * 実際に認可コードを返す redirect_uri（1 本）から計算する（#29）。
     */
    public function getRedirectOrigin(): string
    {
        return McpRedirectUri::origin($this->redirectUri);
    }

    /**
     * DCR での登録日時。登録済みクライアント以外は null。
     */
    public function getClientRegisteredAt(): ?string
    {
        return $this->clientRegisteredAt;
    }

    /**
     * DCR 登録元 IP の SHA-256。登録済みクライアント以外は null。
     */
    public function getClientRegisteredIpHash(): ?string
    {
        return $this->clientRegisteredIpHash;
    }

    /**
     * 注文を確定できる権限（orders.write）を要求しているか（#29）。
     */
    public function isOrderWriteRequested(): bool
    {
        return in_array(McpOAuthScopes::ORDERS_WRITE, $this->scopes, true);
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    /**
     * @return array<int, string>
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    /**
     * DB に保存する scope 文字列（空白区切り）。
     */
    public function getScopeParameter(): string
    {
        return implode(' ', $this->scopes);
    }

    public function getCodeChallenge(): string
    {
        return $this->codeChallenge;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getResource(): string
    {
        return $this->resource;
    }

    /**
     * 同意画面の hidden フィールドとログイン戻り先に使うクエリ。
     *
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        $query = [
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'code_challenge' => $this->codeChallenge,
            'code_challenge_method' => McpPkce::METHOD,
            'scope' => $this->getScopeParameter(),
            'resource' => $this->resource,
        ];

        if ($this->state !== '') {
            $query['state'] = $this->state;
        }

        return $query;
    }

    /**
     * 同意後の遷移先（code + state + iss）。
     *
     * `iss`（RFC 9207）は、複数の認可サーバーを扱うクライアントが
     * 「返ってきたのがこの店舗のサーバーか」を検証するために使う。
     */
    public function codeRedirect(string $code): string
    {
        return McpRedirectUri::withQuery($this->redirectUri, $this->withIssuer([
            'code' => $code,
            'state' => $this->state,
        ]));
    }

    /**
     * 拒否時の遷移先（RFC 6749 4.1.2.1）。
     */
    public function errorRedirect(string $error, string $description = ''): string
    {
        return McpRedirectUri::withQuery($this->redirectUri, $this->withIssuer([
            'error' => $error,
            'error_description' => $description,
            'state' => $this->state,
        ]));
    }

    /**
     * @param array<string, string> $params
     *
     * @return array<string, string>
     */
    private function withIssuer(array $params): array
    {
        if ($this->issuer !== '') {
            $params['iss'] = $this->issuer;
        }

        return $params;
    }
}
