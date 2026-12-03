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

use GuzzleHttp\ClientInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Http\Message\StreamInterface;

/**
 * CIMD（Client ID Metadata Document）の取得（設計書 5 章 5）。
 *
 * `client_id` が `https://` URL のとき、その URL 自体がクライアント文書になる。
 * 取得して `redirect_uris` を検証し、結果を `cache.app` に 1 時間キャッシュする。
 *
 * 受け入れる条件（すべて満たすこと。1 つでも外れたら null を返す）:
 * - scheme は https のみ（平文取得はしない）
 * - タイムアウトは 3 秒（接続・読み取りとも）
 * - レスポンスは 200 かつ `Content-Type: application/json`
 * - 本文は 64KB 以下
 * - 文書の `client_id` は取得先 URL と完全一致
 * - `redirect_uris` は 1 件以上あり、すべて登録可能な URI（McpRedirectUri と同じ規則）
 * - リダイレクトは追わない（許可したホストから内部 IP 等へ誘導され得るため）
 *
 * SSRF 対策の範囲:
 * - ホスト名ベースの簡易判定のみ。「localhost」等の予約名と、リテラルで private /
 *   reserved な IP は取得前に拒否する（この段階で外向き通信を起こさない）。
 * - **DNS 解決までは行わない**。公開ホスト名が内部 IP に解決される場合（DNS リバインディング、
 *   悪意ある A レコード）は防げない。外向き通信は 3 秒・追リダイレクトなし・応答 64KB 上限・
 *   GET 1 回に限ることで影響を小さく保つが、IP ピン止めや egress 制限は本実装の範囲外。
 *   店舗サーバー側のファイアウォールで制限する前提。
 *
 * 失敗を例外で返さないのは、呼び出し側（/authorize）が失敗理由をクライアントに漏らさず
 * `invalid_request` で止めるため。「CIMD が落ちている」と「未登録 client_id」を同じ扱いにする。
 */
final class McpClientMetadataDocumentFetcher implements McpClientMetadataFetcherInterface
{
    public const CACHE_TTL_SECONDS = 3600;
    public const TIMEOUT_SECONDS = 3;
    public const MAX_RESPONSE_BYTES = 65536;

    /** 文書内 redirect_uris の上限。登録時の上限（McpOAuthClientRegistrationService）と揃える。 */
    private const MAX_REDIRECT_URIS = 10;

    private const CACHE_PREFIX = 'mcp.cimd.';

    /** ローカルホストを指す予約名（小文字で比較する） */
    private const BLOCKED_HOSTS = [
        'localhost',
        'localhost.localdomain',
        'ip6-localhost',
        '0.0.0.0',
        '::1',
        '[::1]',
    ];

    /** 社内ドメイン・mDNS などのサフィックス（ホスト名ベースの簡易判定） */
    private const BLOCKED_HOST_SUFFIXES = [
        '.localhost',
        '.local',
        '.localdomain',
        '.internal',
        '.intranet',
        '.home.arpa',
    ];

    public function __construct(
        private ClientInterface $httpClient,
        private CacheItemPoolInterface $cache,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array{name: string, redirect_uris: array<int, string>}|null
     */
    public function fetch(string $clientId): ?array
    {
        $parts = $this->clientIdParts($clientId);
        if ($parts === null) {
            return null;
        }

        $cacheKey = self::CACHE_PREFIX . hash('sha256', $clientId);
        $item = $this->cache->getItem($cacheKey);
        if ($item->isHit()) {
            $cached = $item->get();

            return is_array($cached) ? self::normalize($cached) : null;
        }

        $document = $this->download($clientId, $parts['host']);
        if ($document === null) {
            return null;
        }

        $item->set($document);
        $item->expiresAfter(self::CACHE_TTL_SECONDS);
        $this->cache->save($item);

        return $document;
    }

    /**
     * client_id が CIMD の取得対象として妥当か。妥当なら parse_url の結果を返す。
     *
     * ここで弾いた場合は一切通信しない（SSRF の第一段）。
     *
     * @return array{scheme: string, host: string}|null
     */
    private function clientIdParts(string $clientId): ?array
    {
        if ($clientId === '' || strlen($clientId) > 512) {
            return null;
        }

        $parts = parse_url($clientId);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        // フラグメント付きの client_id は文書 URL として扱わない。
        if (isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        if (!$this->isAllowedHost($host)) {
            return null;
        }

        return ['scheme' => 'https', 'host' => $host];
    }

    /**
     * ホスト名ベースの簡易 SSRF 判定。
     *
     * DNS は解決しない（クラスコメント参照）。リテラル IP はその場で private / reserved を弾き、
     * ホスト名は「localhost 系の予約名」「社内サフィックス」「ドットを含まない単一ラベル」を拒否する。
     */
    private function isAllowedHost(string $host): bool
    {
        if ($host === '' || in_array($host, self::BLOCKED_HOSTS, true)) {
            return false;
        }

        foreach (self::BLOCKED_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        $literalIp = trim($host, '[]');
        if (filter_var($literalIp, FILTER_VALIDATE_IP) !== false) {
            // private / reserved（10.0.0.0/8、192.168.0.0/16、169.254.0.0/16 等）は拒否。
            return filter_var(
                $literalIp,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        // 公開ホスト名は FQDN を前提にする（`intranet` のような単一ラベルは社内 DNS を指し得る）。
        return str_contains($host, '.');
    }

    /**
     * 文書を取得して検証する。失敗はすべて null。
     *
     * @return array{name: string, redirect_uris: array<int, string>}|null
     */
    private function download(string $clientId, string $host): ?array
    {
        try {
            $response = $this->httpClient->request('GET', $clientId, [
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::TIMEOUT_SECONDS,
                // 追うと許可判定済みのホスト以外（内部 IP 等）へ誘導され得るため追わない。
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => ['Accept' => 'application/json'],
                // 本文を読みながら上限で打ち切る（64KB を超える応答を丸ごと受け取らない）。
                'stream' => true,
            ]);
        } catch (\Throwable $e) {
            $this->rejected($clientId, 'request failed: ' . $e->getMessage());

            return null;
        }

        if ($response->getStatusCode() !== 200) {
            $this->rejected($clientId, 'unexpected status ' . $response->getStatusCode());

            return null;
        }

        if (!$this->isJsonContentType($response->getHeaderLine('Content-Type'))) {
            $this->rejected($clientId, 'Content-Type is not application/json');

            return null;
        }

        $body = $this->readBody($response->getBody());
        if ($body === null) {
            $this->rejected($clientId, 'response body is too large');

            return null;
        }

        $document = json_decode($body, true);
        if (!is_array($document)) {
            $this->rejected($clientId, 'response body is not a JSON object');

            return null;
        }

        // 文書は取得先 URL の client_id を名乗っていなければならない（取り違え防止）。
        if (($document['client_id'] ?? null) !== $clientId) {
            $this->rejected($clientId, 'client_id in the document does not match the URL');

            return null;
        }

        $redirectUris = $this->redirectUris($document['redirect_uris'] ?? null);
        if ($redirectUris === null) {
            $this->rejected($clientId, 'redirect_uris is missing or invalid');

            return null;
        }

        $name = $document['client_name'] ?? null;
        $name = is_string($name) && trim($name) !== '' ? trim($name) : $host;

        return ['name' => $name, 'redirect_uris' => $redirectUris];
    }

    /**
     * @return array<int, string>|null
     */
    private function redirectUris(mixed $value): ?array
    {
        if (!is_array($value) || $value === [] || count($value) > self::MAX_REDIRECT_URIS) {
            return null;
        }

        $uris = [];
        foreach ($value as $uri) {
            if (!is_string($uri) || !McpRedirectUri::isValidRedirectUri($uri)) {
                return null;
            }
            $uris[] = $uri;
        }

        return array_values(array_unique($uris));
    }

    /**
     * 応答サイズの上限。Content-Length に頼らず読みながら打ち切る。
     */
    private function readBody(StreamInterface $stream): ?string
    {
        $body = '';
        while (!$stream->eof()) {
            $body .= $stream->read(8192);
            if (strlen($body) > self::MAX_RESPONSE_BYTES) {
                return null;
            }
        }

        return $body;
    }

    private function isJsonContentType(string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'application/json';
    }

    /**
     * キャッシュ済みの値を呼び出し側の形に正規化する（古い形式の防御）。
     *
     * @param array<mixed> $cached
     *
     * @return array{name: string, redirect_uris: array<int, string>}|null
     */
    private static function normalize(array $cached): ?array
    {
        $name = $cached['name'] ?? null;
        $uris = $cached['redirect_uris'] ?? null;
        if (!is_string($name) || !is_array($uris) || $uris === []) {
            return null;
        }

        $validated = [];
        foreach ($uris as $uri) {
            if (!is_string($uri)) {
                return null;
            }
            $validated[] = $uri;
        }

        return ['name' => $name, 'redirect_uris' => $validated];
    }

    /**
     * 失敗をログに残す。クライアントへは理由を返さない。
     *
     * 運用時に原因を追えるようログにだけ残す（client_id は公開情報）。
     */
    private function rejected(string $clientId, string $reason): void
    {
        $this->logger?->info('CIMD was rejected', ['client_id' => $clientId, 'reason' => $reason]);
    }
}
