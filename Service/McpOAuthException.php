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

use RuntimeException;

/**
 * OAuth のエラー応答（RFC 6749 4.1.2.1 / 5.2）。
 *
 * `error` はクライアントにそのまま返せる値に限る。内部情報や例外メッセージは含めない。
 *
 * 認可エンドポイント（/authorize）では、`redirect_uri` が登録値と一致して初めて
 * エラーをリダイレクトで返せる（RFC 6749 4.1.2.1）。その可否を
 * `isRedirectable()` で表し、`redirect_uri` と `state` を併せて保持する。
 * トークンエンドポイント（/token）は常に JSON で返すため参照しない。
 */
final class McpOAuthException extends RuntimeException
{
    public function __construct(
        private string $error,
        string $description = '',
        private ?string $redirectUri = null,
        private ?string $state = null,
        private string $issuer = '',
    ) {
        parent::__construct($description !== '' ? $description : $error);
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function getErrorDescription(): string
    {
        return $this->getMessage();
    }

    /**
     * `redirect_uri` が検証できた場合のみリダイレクトで返してよい。
     */
    public function isRedirectable(): bool
    {
        return $this->redirectUri !== null;
    }

    /**
     * エラーを返す遷移先。リダイレクト不可なら null。
     *
     * `state` は要求に含まれていた場合のみ引き回す（RFC 6749 4.1.2）。
     * `iss` は RFC 9207 の認可サーバー識別子。クライアントが「どの店舗の
     * 認可サーバーに返ってきたか」を検証するために使う。
     */
    public function buildRedirectUrl(): ?string
    {
        if ($this->redirectUri === null) {
            return null;
        }

        $params = [
            'error' => $this->error,
            'error_description' => $this->getMessage(),
            'state' => (string) $this->state,
        ];

        if ($this->issuer !== '') {
            $params['iss'] = $this->issuer;
        }

        return McpRedirectUri::withQuery($this->redirectUri, $params);
    }
}
