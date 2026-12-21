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
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * ショップ固有情報（URL/名称）を解決する。
 *
 * 固定ドメイン文字列への依存を避け、実行環境ごとの URL を安全に生成する。
 *
 * ベース URL はリクエストの Host ヘッダを直接読まない（#33）。
 * 優先順位は次のとおり:
 *   1. 環境変数 `AI_CHAT_BASE_URL`（明示設定の正規 URL。推奨）
 *   2. Symfony の router context（`url_generator` の context。CLI では
 *      `router.request_context` 設定、リクエスト時は RouterListener が
 *      trusted_proxies / trusted_hosts の設定に従って埋める）
 *   3. 解決不能なら空文字
 */
class ShopContextService
{
    private const DEFAULT_SHOP_NAME = 'このショップ';

    /** 明示設定の正規 URL（環境変数） */
    public const BASE_URL_ENV = 'AI_CHAT_BASE_URL';

    /**
     * @param RequestStack $requestStack リクエストの Host は使わない（#33）。
     *                                   DI 配線（既存引数）を変えないためだけに受け取る。
     */
    public function __construct(
        private BaseInfoRepository $baseInfoRepository,
        RequestStack $requestStack,
        private UrlGeneratorInterface $urlGenerator,
        private string $canonicalBaseUrl = '',
    ) {
    }

    public function getShopName(): string
    {
        return $this->getConfiguredShopName() ?? self::DEFAULT_SHOP_NAME;
    }

    /**
     * DB に設定されたショップ名を返す。未設定時は null。
     *
     * getShopName() と異なりフォールバック名を返さないため、
     * 呼び出し側で独自のフォールバック（例: Discovery 文書の汎用名）を
     * 選択したい場合に使う。
     */
    public function getConfiguredShopName(): ?string
    {
        $shopName = $this->baseInfoRepository->get()->getShopName() ?? '';

        $trimmedShopName = trim($shopName);

        return $trimmedShopName !== '' ? $trimmedShopName : null;
    }

    public function getProductDetailUrl(int $productId): string
    {
        return $this->generateAbsolutePath(
            'product_detail',
            ['id' => $productId],
            '/products/detail/' . $productId
        );
    }

    public function getHelpGuideUrl(): string
    {
        return $this->buildAbsolutePath('/help_guide');
    }

    public function getHelpGuideFaqUrl(): string
    {
        return $this->buildAbsolutePath('/help_guide#faq');
    }

    public function getGuideArticleUrl(string $slug, ?string $categorySlug): string
    {
        if ($slug === '') {
            return $this->buildAbsolutePath('/guide');
        }

        $path = $categorySlug !== null && $categorySlug !== ''
            ? '/guide/' . $categorySlug . '/' . $slug
            : '/guide/' . $slug;

        return $this->buildAbsolutePath($path);
    }

    public function getAdminHistoryUrl(): string
    {
        return $this->generateAbsolutePath(
            'admin_ai_chat_assistant_history',
            [],
            '/ai-chat-assistant/history'
        );
    }

    /**
     * ルートをパスとして生成し、getBaseUrl() を付けて絶対 URL にする。
     *
     * `ABSOLUTE_URL` は router context のホスト（リクエスト由来）を含むため使わない。
     * また `ABSOLUTE_PATH` はサブディレクトリ設置時の base path（例: `/eccube`）を
     * 含むので、getBaseUrl() と重複しないように取り除いてから結合する。
     *
     * @param array<string, mixed> $params
     */
    private function generateAbsolutePath(string $route, array $params, string $fallbackPath): string
    {
        try {
            $path = $this->urlGenerator->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_PATH);
        } catch (RouteNotFoundException) {
            $path = $fallbackPath;
        }

        if ($path === '') {
            $path = $fallbackPath;
        }

        $contextBase = rtrim($this->urlGenerator->getContext()->getBaseUrl(), '/');
        if ($contextBase !== '' && str_starts_with($path, $contextBase . '/')) {
            $path = substr($path, strlen($contextBase));
        }

        return $this->buildAbsolutePath($path);
    }

    /**
     * 絶対 URL のベースを返す。
     *
     * 優先順位:
     *   1. 明示設定の正規 URL（コンストラクタ引数、または環境変数 `AI_CHAT_BASE_URL`）
     *   2. Symfony の router context（scheme + host + port + baseUrl）
     *   3. 解決不能なら空文字
     *
     * リクエストの Host ヘッダは直接読まない。OAuth の issuer / resource、
     * `WWW-Authenticate` の `resource_metadata`、通知メールの管理画面リンクが
     * 偽の Host を指さないようにするため。TLS 終端プロキシの https 補正は
     * Symfony の trusted_proxies / trusted_headers 設定に従う（RouterListener が
     * context に反映する）。
     */
    public function getBaseUrl(): string
    {
        $canonical = $this->canonicalBaseUrl();
        if ($canonical !== '') {
            return $canonical;
        }

        $context = $this->urlGenerator->getContext();
        if ($context->getHost() === '') {
            return '';
        }

        return rtrim(
            $context->getScheme() . '://' . $context->getHost()
            . $this->portSuffix($context)
            . $context->getBaseUrl(),
            '/'
        );
    }

    /**
     * 明示設定の正規 URL（引数 → 環境変数）。未設定・不正なら空文字。
     */
    private function canonicalBaseUrl(): string
    {
        $configured = trim($this->canonicalBaseUrl);
        if ($configured === '') {
            $configured = self::envBaseUrl();
        }

        return self::normalizeBaseUrl($configured);
    }

    /**
     * 環境変数 `AI_CHAT_BASE_URL`。.env（$_ENV/$_SERVER）と実環境（getenv）の両方を見る。
     */
    private static function envBaseUrl(): string
    {
        $value = $_ENV[self::BASE_URL_ENV] ?? $_SERVER[self::BASE_URL_ENV] ?? getenv(self::BASE_URL_ENV);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * 正規 URL として使える形に整える。http/https 以外や host なしは使わない。
     */
    private static function normalizeBaseUrl(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }

        $port = $parts['port'] ?? null;
        $default = $scheme === 'https' ? 443 : 80;
        $authority = $scheme . '://' . $parts['host'] . ($port !== null && $port !== $default ? ':' . $port : '');

        return rtrim($authority . ($parts['path'] ?? ''), '/');
    }

    /**
     * router context のポート。既定ポート（http 80 / https 443）は省略する。
     */
    private function portSuffix(RequestContext $context): string
    {
        $scheme = $context->getScheme();
        $port = $scheme === 'https' ? $context->getHttpsPort() : $context->getHttpPort();
        $default = $scheme === 'https' ? 443 : 80;

        return $port === $default ? '' : ':' . $port;
    }

    public function buildAbsolutePath(string $path): string
    {
        $normalizedPath = '/' . ltrim($path, '/');
        $baseUrl = $this->getBaseUrl();

        if ($baseUrl === '') {
            return $normalizedPath;
        }

        return $baseUrl . $normalizedPath;
    }
}
