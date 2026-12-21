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

namespace Plugin\AiChatAssistant42\Tests\Unit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\DnsResolverInterface;
use Plugin\AiChatAssistant42\Service\McpClientMetadataDocumentFetcher;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * CIMD の取得を決定的に検証する（Guzzle MockHandler。ネットワークには出ない）。
 *
 * 取得条件は https のみ・3 秒・64KB・application/json・client_id 一致・redirect_uris 完全一致。
 * 1 つでも外れたら null（呼び出し側では未登録と同じ invalid_request）になることを確かめる。
 * SSRF 対策はホスト名ベースの判定に加えて、取得前の DNS 解決（公開 IP のみ許可）と
 * 解決済み IP へのピン止めを行う（#34）。DNS はフェイクに差し替えて外部に問い合わせない。
 */
class McpClientMetadataDocumentFetcherTest extends TestCase
{
    private const CLIENT_ID = 'https://client.example.com/oauth/client.json';
    private const REDIRECT_URI = 'https://client.example.com/callback';

    /** @var array<int, array{request: RequestInterface, options: array<string, mixed>}> */
    private array $history = [];

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->history = [];
        $this->cache = new ArrayAdapter();
    }

    /**
     * @param array<int, Response> $responses
     * @param array<int, string>   $resolvedIps DNS の解決結果（既定は公開 IP 1 件）
     */
    private function fetcher(array $responses, ?array $resolvedIps = null): McpClientMetadataDocumentFetcher
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        $resolver = new class ($resolvedIps ?? ['93.184.216.34']) implements DnsResolverInterface {
            /** @var array<int, string> */
            public array $hosts = [];

            /**
             * @param array<int, string> $ips
             */
            public function __construct(private array $ips)
            {
            }

            public function resolve(string $host): array
            {
                $this->hosts[] = $host;

                return $this->ips;
            }
        };

        return new McpClientMetadataDocumentFetcher(new Client(['handler' => $stack]), $this->cache, null, $resolver);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function document(array $overrides = [], string $clientId = self::CLIENT_ID): Response
    {
        $payload = $overrides + [
            'client_id' => $clientId,
            'client_name' => 'Example Client',
            'redirect_uris' => [self::REDIRECT_URI],
        ];

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($payload));
    }

    public function testValidDocumentIsAccepted(): void
    {
        $client = $this->fetcher([$this->document()])->fetch(self::CLIENT_ID);

        $this->assertSame(['name' => 'Example Client', 'redirect_uris' => [self::REDIRECT_URI]], $client);
        $this->assertCount(1, $this->history);
        $this->assertSame('GET', $this->history[0]['request']->getMethod());
        $this->assertSame(self::CLIENT_ID, (string) $this->history[0]['request']->getUri());
        // タイムアウト 3 秒、リダイレクト追従なし（SSRF の踏み台にしない）
        $this->assertSame(3, $this->history[0]['options']['timeout']);
        $this->assertSame(3, $this->history[0]['options']['connect_timeout']);
        $this->assertFalse($this->history[0]['options']['allow_redirects']);
    }

    public function testClientNameFallsBackToHostWhenAbsent(): void
    {
        $response = new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'client_id' => self::CLIENT_ID,
            'redirect_uris' => [self::REDIRECT_URI],
        ]));

        $client = $this->fetcher([$response])->fetch(self::CLIENT_ID);

        $this->assertSame('client.example.com', $client['name']);
    }

    public function testSuccessfulFetchIsCached(): void
    {
        $fetcher = $this->fetcher([$this->document()]);

        $first = $fetcher->fetch(self::CLIENT_ID);
        $second = $fetcher->fetch(self::CLIENT_ID);

        $this->assertSame($first, $second);
        // 2 回目はキャッシュから返るので HTTP は 1 回だけ
        $this->assertCount(1, $this->history);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function provideClientIdsThatAreNeverFetched(): array
    {
        return [
            'http URL' => ['http://client.example.com/oauth/client.json'],
            'localhost' => ['https://localhost/oauth/client.json'],
            'localhost suffix' => ['https://app.localhost/oauth/client.json'],
            'internal suffix' => ['https://metadata.internal/oauth/client.json'],
            'local suffix' => ['https://printer.local/oauth/client.json'],
            'ipv4 loopback' => ['https://127.0.0.1/oauth/client.json'],
            'ipv4 private' => ['https://192.168.0.10/oauth/client.json'],
            'ipv4 link local' => ['https://169.254.169.254/latest/meta-data'],
            'ipv6 loopback' => ['https://[::1]/oauth/client.json'],
            'single label host' => ['https://intranet/oauth/client.json'],
            'fragment' => ['https://client.example.com/oauth/client.json#x'],
            'userinfo' => ['https://user:pass@client.example.com/oauth/client.json'],
            'opaque client id' => ['mcp_0123456789abcdef0123456789abcdef'],
            'empty' => [''],
        ];
    }

    /**
     * @dataProvider provideClientIdsThatAreNeverFetched
     */
    public function testClientIdsThatFailTheSsrfCheckAreRejectedWithoutNetwork(string $clientId): void
    {
        // もし通信してしまえばこの応答が返って成功する。history が空であることで「通信していない」を確かめる。
        $client = $this->fetcher([$this->document([], $clientId)])->fetch($clientId);

        $this->assertNull($client);
        $this->assertSame([], $this->history);
    }

    public function testPublicIpLiteralIsAllowed(): void
    {
        $clientId = 'https://8.8.8.8/oauth/client.json';

        $client = $this->fetcher([$this->document([], $clientId)])->fetch($clientId);

        $this->assertNotNull($client);
        $this->assertCount(1, $this->history);
    }

    // ------------------------------------------------------------------
    //  DNS 解決後の内部 IP を弾く（#34）
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public function provideNonPublicResolvedIps(): array
    {
        return [
            'ipv4 loopback' => ['127.0.0.1'],
            'ipv4 private 10/8' => ['10.0.0.5'],
            'ipv4 private 172.16/12' => ['172.16.5.4'],
            'ipv4 private 192.168/16' => ['192.168.1.1'],
            'ipv4 link local' => ['169.254.169.254'],
            'ipv4 unspecified' => ['0.0.0.0'],
            'ipv4 cgnat' => ['100.64.0.1'],
            'ipv4 test net' => ['192.0.2.10'],
            'ipv4 multicast' => ['224.0.0.1'],
            'ipv4 reserved' => ['240.0.0.1'],
            'ipv6 loopback' => ['::1'],
            'ipv6 link local' => ['fe80::1'],
            'ipv6 unique local' => ['fd00::1'],
            'ipv4-mapped ipv6' => ['::ffff:127.0.0.1'],
            'ipv4-mapped private ipv6' => ['::ffff:10.0.0.1'],
            'ipv4-mapped hex ipv6' => ['::ffff:7f00:1'],
            'nat64' => ['64:ff9b::7f00:1'],
            'ipv6 multicast' => ['ff02::1'],
        ];
    }

    /**
     * @dataProvider provideNonPublicResolvedIps
     */
    public function testHostResolvingToNonPublicIpIsRejectedWithoutRequest(string $ip): void
    {
        $client = $this->fetcher([$this->document()], [$ip])->fetch(self::CLIENT_ID);

        $this->assertNull($client);
        $this->assertSame([], $this->history, '内部 IP に解決されるホストへは request() を呼ばない');
    }

    public function testHostWithMixedPublicAndPrivateAddressesIsRejected(): void
    {
        $client = $this->fetcher([$this->document()], ['93.184.216.34', '10.1.2.3'])->fetch(self::CLIENT_ID);

        $this->assertNull($client);
        $this->assertSame([], $this->history, '1 つでも内部 IP があれば拒否する');
    }

    public function testUnresolvableHostIsRejectedWithoutRequest(): void
    {
        $client = $this->fetcher([$this->document()], [])->fetch(self::CLIENT_ID);

        $this->assertNull($client);
        $this->assertSame([], $this->history, '解決できないホストへは通信しない');
    }

    public function testResolvedPublicIpIsPinnedWithCurlResolve(): void
    {
        $client = $this->fetcher([$this->document()], ['93.184.216.34'])->fetch(self::CLIENT_ID);

        $this->assertNotNull($client);
        $this->assertCount(1, $this->history);

        // Host ヘッダと TLS 検証は元のホスト名のまま
        $this->assertSame(self::CLIENT_ID, (string) $this->history[0]['request']->getUri());

        if (!defined('CURLOPT_RESOLVE')) {
            $this->markTestSkipped('curl 拡張が無いため CURLOPT_RESOLVE の確認をスキップする');
        }
        $options = $this->history[0]['options'];
        $this->assertArrayHasKey('curl', $options);
        $this->assertSame(
            ['client.example.com:443:93.184.216.34'],
            $options['curl'][CURLOPT_RESOLVE]
        );
    }

    /**
     * ポート付きの client_id でも URL のポートでピン止めする（#34 修正）。
     */
    public function testResolvedPublicIpIsPinnedOnTheUrlPort(): void
    {
        $clientId = 'https://client.example.com:8443/oauth/client.json';
        $client = $this->fetcher([$this->document([], $clientId)], ['93.184.216.34'])->fetch($clientId);

        $this->assertNotNull($client);
        $this->assertCount(1, $this->history);

        if (!defined('CURLOPT_RESOLVE')) {
            $this->markTestSkipped('curl 拡張が無いため CURLOPT_RESOLVE の確認をスキップする');
        }
        $options = $this->history[0]['options'];
        $this->assertSame(
            ['client.example.com:8443:93.184.216.34'],
            $options['curl'][CURLOPT_RESOLVE],
            '既定の 443 固定ではなく URL のポートを使う'
        );
    }

    public function testNonOkStatusIsRejected(): void
    {
        $client = $this->fetcher([new Response(404, ['Content-Type' => 'application/json'], '{}')])
            ->fetch(self::CLIENT_ID);

        $this->assertNull($client);
    }

    public function testRedirectIsNotFollowed(): void
    {
        $response = new Response(302, ['Location' => 'https://169.254.169.254/latest/meta-data']);

        $client = $this->fetcher([$response])->fetch(self::CLIENT_ID);

        $this->assertNull($client);
        // 追っていないので 1 リクエストで終わる
        $this->assertCount(1, $this->history);
    }

    public function testNonJsonContentTypeIsRejected(): void
    {
        $response = new Response(200, ['Content-Type' => 'text/html'], (string) json_encode([
            'client_id' => self::CLIENT_ID,
            'redirect_uris' => [self::REDIRECT_URI],
        ]));

        $this->assertNull($this->fetcher([$response])->fetch(self::CLIENT_ID));
    }

    public function testJsonContentTypeWithCharsetIsAccepted(): void
    {
        $response = new Response(
            200,
            ['Content-Type' => 'application/json; charset=utf-8'],
            (string) json_encode([
                'client_id' => self::CLIENT_ID,
                'redirect_uris' => [self::REDIRECT_URI],
            ])
        );

        $this->assertNotNull($this->fetcher([$response])->fetch(self::CLIENT_ID));
    }

    public function testOversizedResponseIsRejected(): void
    {
        $body = str_repeat('a', McpClientMetadataDocumentFetcher::MAX_RESPONSE_BYTES + 1);
        $response = new Response(200, ['Content-Type' => 'application/json'], $body);

        $this->assertNull($this->fetcher([$response])->fetch(self::CLIENT_ID));
    }

    public function testClientIdMismatchIsRejected(): void
    {
        $document = $this->document([], 'https://other.example.com/client.json');

        $this->assertNull($this->fetcher([$document])->fetch(self::CLIENT_ID));
    }

    public function testInvalidRedirectUriInDocumentIsRejected(): void
    {
        $document = $this->document(['redirect_uris' => ['http://evil.example.com/callback']]);

        $this->assertNull($this->fetcher([$document])->fetch(self::CLIENT_ID));
    }

    public function testMissingRedirectUrisIsRejected(): void
    {
        $response = new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'client_id' => self::CLIENT_ID,
        ]));

        $this->assertNull($this->fetcher([$response])->fetch(self::CLIENT_ID));
    }

    public function testInvalidJsonIsRejected(): void
    {
        $response = new Response(200, ['Content-Type' => 'application/json'], 'not json');

        $this->assertNull($this->fetcher([$response])->fetch(self::CLIENT_ID));
    }

    public function testFailuresAreNotCached(): void
    {
        // 失敗をキャッシュすると、一時的な障害の後も 1 時間ずっと拒否し続ける。
        $fetcher = $this->fetcher([
            new Response(500),
            $this->document(),
        ]);

        $this->assertNull($fetcher->fetch(self::CLIENT_ID));
        $this->assertNotNull($fetcher->fetch(self::CLIENT_ID));
        $this->assertCount(2, $this->history);
    }
}
