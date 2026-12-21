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
 * - 取得前にホスト名を DNS 解決し、解決した **すべての** IP が公開アドレスでなければ
 *   拒否する（内部 IP・ループバック・リンクレート・IP 射影 IPv6・マルチキャスト等を弾く）。
 * - 解決した IP を cURL の `CURLOPT_RESOLVE` で接続先に固定し、DNS 解決結果が後から
 *   差し替わる余地（TOCTOU）を小さくする。Host ヘッダと TLS 検証は元のホスト名のまま。
 * - 上記の IP ピン止めは cURL 拡張が無い環境ではスキップされる（その場合もホスト名
 *   ベースの判定と公開 IP 判定は行う）。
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

    /**
     * PHP の `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` が拾わない
     * 公開されない IPv4 レンジ（CGNAT・文書用・ベンチマーク・マルチキャスト等）。
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private const NON_PUBLIC_IPV4_RANGES = [
        ['100.64.0.0', 10],   // CGNAT (RFC 6598)
        ['192.0.0.0', 24],    // IETF protocol assignments
        ['192.0.2.0', 24],    // TEST-NET-1
        ['198.18.0.0', 15],   // benchmarking (RFC 2544)
        ['198.51.100.0', 24], // TEST-NET-2
        ['203.0.113.0', 24],  // TEST-NET-3
        ['224.0.0.0', 4],     // multicast
        ['240.0.0.0', 4],     // reserved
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
        private ?DnsResolverInterface $dnsResolver = null,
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
        // 取得前に DNS 解決し、内部 IP を向くホストには一切通信しない（#34）。
        $ips = $this->resolveHost($host);
        if ($ips === null) {
            $this->rejected($clientId, 'host did not resolve');

            return null;
        }

        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                $this->rejected($clientId, 'host resolves to a non-public address: ' . $ip);

                return null;
            }
        }

        $options = [
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            // 追うと許可判定済みのホスト以外（内部 IP 等）へ誘導され得るため追わない。
            'allow_redirects' => false,
            'http_errors' => false,
            'headers' => ['Accept' => 'application/json'],
            // 本文を読みながら上限で打ち切る（64KB を超える応答を丸ごと受け取らない）。
            'stream' => true,
        ];
        // 解決済みの IP に接続先を固定して TOCTOU を小さくする（cURL がある環境のみ）。
        // ポート付きの client_id（例: https://host:8443/...）でもピン止めが効くよう、
        // URL のポート（未指定なら https の既定 443）を使う。
        $port = parse_url($clientId, PHP_URL_PORT);
        $curl = $this->resolvePinOption($host, is_int($port) ? $port : 443, $ips);
        if ($curl !== null) {
            $options['curl'] = $curl;
        }

        try {
            $response = $this->httpClient->request('GET', $clientId, $options);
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
     * ホスト名を DNS 解決する。リテラル IP はそのまま返す。
     *
     * @return array<int, string>|null 解決できなければ null
     */
    private function resolveHost(string $host): ?array
    {
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return [$literal];
        }

        $resolver = $this->dnsResolver ?? new SystemDnsResolver();
        try {
            $ips = $resolver->resolve($host);
        } catch (\Throwable) {
            return null;
        }

        return $ips === [] ? null : array_values($ips);
    }

    /**
     * 公開 IP アドレスか。
     *
     * IPv4 射影 IPv6（`::ffff:127.0.0.1`）は IPv4 として判定する。
     * IPv4 互換 IPv6・NAT64・マルチキャストも公開アドレスとして扱わない。
     */
    private function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');

        // IPv4 射影 IPv6（ドット表記）
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m) === 1) {
            return $this->isPublicIpv4($m[1]);
        }

        // 16 進表記の IPv4 射影（::ffff:7f00:1）は解釈せず拒否する
        if (stripos($ip, '::ffff:') !== false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $this->isPublicIpv4($ip);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }

        // IPv4 互換 IPv6（::a.b.c.d / ::7f00:1）と NAT64（64:ff9b::/96）は拒否
        if (str_starts_with($ip, '::') || stripos($ip, '64:ff9b:') === 0) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // マルチキャスト（ff00::/8）は PHP のフラグで落ちない
        $packed = @inet_pton($ip);
        if ($packed === false || (ord($packed[0]) & 0xff) === 0xff) {
            return false;
        }

        return true;
    }

    private function isPublicIpv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }

        foreach (self::NON_PUBLIC_IPV4_RANGES as [$network, $bits]) {
            $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
            if (($long & $mask) === (ip2long($network) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 接続先 IP を固定する cURL オプション（TOCTOU 緩和）。
     *
     * 解決済みの公開 IP に接続させる。Host ヘッダと TLS の証明書検証は
     * 元のホスト名のまま（cURL が URL のホストを使う）。ポートは URL のものを
     * 使う（既定 443）。
     *
     * @param array<int, string> $ips
     *
     * @return array<int, mixed>|null
     */
    private function resolvePinOption(string $host, int $port, array $ips): ?array
    {
        if (!defined('CURLOPT_RESOLVE') || $ips === []) {
            return null;
        }

        $address = $ips[0];
        $formatted = str_contains($address, ':') ? '[' . $address . ']' : $address;

        return [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, $formatted)]];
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
