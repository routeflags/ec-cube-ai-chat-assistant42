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
 * `/mcp` への呼び出し元の識別結果。
 *
 * 「認証できたか」と「何として認証されたか」を 1 つの値にまとめる。
 * scope の評価を認証の根拠から切り離さないため、呼び出し側は
 * satisfies() だけを見ればよい。
 */
final class McpAuthenticationResult
{
    /** 静的トークン未設定かつトークン未提示（従来どおり公開） */
    public const MODE_PUBLIC = 'public';

    /** 管理画面で設定した静的トークンで認証した（管理用途、scope 制限なし） */
    public const MODE_STATIC = 'static';

    /** OAuth のアクセストークンで認証した（scope で制限される） */
    public const MODE_OAUTH = 'oauth';

    /** 認証できなかった */
    public const MODE_DENIED = 'denied';

    /**
     * @param array<int, string> $scopes
     */
    private function __construct(
        private bool $allowed,
        private bool $tokenPresented,
        private string $mode,
        private array $scopes = [],
        private ?int $customerId = null,
    ) {
    }

    /**
     * トークン未設定・未提示。従来の公開動作。
     */
    public static function publicAccess(): self
    {
        return new self(true, false, self::MODE_PUBLIC);
    }

    /**
     * 静的トークンと一致した。
     */
    public static function staticToken(): self
    {
        return new self(true, true, self::MODE_STATIC);
    }

    /**
     * OAuth のアクセストークンとして検証できた。
     *
     * @param array<int, string> $scopes
     */
    public static function oauth(array $scopes, ?int $customerId): self
    {
        return new self(true, true, self::MODE_OAUTH, $scopes, $customerId);
    }

    /**
     * 認証できなかった。
     *
     * `$tokenPresented` は 401 に `error="invalid_token"` を付けるかの判断に使う。
     * 未提示（未設定のトークンを要求された）場合は従来のチャレンジだけを返す。
     */
    public static function denied(bool $tokenPresented): self
    {
        return new self(false, $tokenPresented, self::MODE_DENIED);
    }

    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    public function isTokenPresented(): bool
    {
        return $this->tokenPresented;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * @return array<int, string>
     */
    public function scopes(): array
    {
        return $this->scopes;
    }

    /**
     * OAuth トークンに紐づいた会員 ID（未紐づけは null）。
     */
    public function customerId(): ?int
    {
        return $this->customerId;
    }

    /**
     * 必要 scope を満たすか。
     *
     * scope 制限がかかるのは OAuth トークンだけ。公開モード（トークン未設定）と
     * 静的トークンは管理用途なので、従来どおり全ツールを呼べる。
     */
    public function satisfies(?string $requiredScope): bool
    {
        if (!$this->allowed) {
            return false;
        }

        if ($requiredScope === null || $this->mode !== self::MODE_OAUTH) {
            return true;
        }

        return McpOAuthScopes::covers($this->scopes, $requiredScope);
    }
}
