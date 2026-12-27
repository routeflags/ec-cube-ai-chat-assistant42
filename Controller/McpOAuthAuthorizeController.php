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

namespace Plugin\AiChatAssistant42\Controller;

use Eccube\Controller\AbstractController;
use Eccube\Entity\Customer;
use Plugin\AiChatAssistant42\Repository\McpAuditRepository;
use Plugin\AiChatAssistant42\Service\McpAuthorizeRequest;
use Plugin\AiChatAssistant42\Service\McpAuthorizeValidator;
use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpOAuthException;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpOAuthService;
use Plugin\AiChatAssistant42\Service\McpPkce;
use Plugin\AiChatAssistant42\Service\RateLimitExceededException;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * MCP OAuth の認可エンドポイント（同意画面）。
 *
 * GET  : 検証 → 未ログインなら会員ログインへ誘導 / ログイン済みなら同意画面
 * POST : CSRF 検証 → 許可なら認可コード発行（redirect_uri?code&state）/ 拒否なら access_denied
 *
 * 検証自体は McpAuthorizeValidator（SQLite の Unit で検証済み）が担い、
 * ここはログイン・セッション・CSRF・Twig というカーネル依存の接着に限る。
 * Unit ではテストダブルで分岐（遷移先・ステータス・描画変数）だけを確認し、
 * 実カーネルでのログイン誘導・描画・CSRF は Docker で確認する
 * （Documents/MCP_OAUTH_DESIGN.md 11 章）。
 */
class McpOAuthAuthorizeController extends AbstractController
{
    private const TEMPLATE_CONSENT = '@AiChatAssistant42/default/oauth_authorize.twig';
    private const TEMPLATE_ERROR = '@AiChatAssistant42/default/oauth_error.twig';

    /**
     * 同意画面・エラー画面に必ず付けるヘッダ。
     *
     * 同意画面は 1 クリックで会員の注文履歴の参照と注文確定の権限を渡すため、
     * iframe に重ねて誤クリックさせる攻撃の標的になる（#37）。POST は
     * `_token` で CSRF を守っているが、同一セッション内で画面を重ねる攻撃は
     * CSRF トークンでは防げない。
     *
     * @var array<string, string>
     */
    private const SECURITY_HEADERS = [
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "frame-ancestors 'none'",
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(
        private McpOAuthService $oauthService,
        private McpAuthorizeValidator $validator,
        private ShopContextService $shopContextService,
        private RateLimitService $rateLimitService,
        private ?McpAuditRepository $auditRepository = null,
        private ?McpAvailability $mcpAvailability = null,
    ) {
    }

    /**
     * GET /ai-chat-assistant/oauth/authorize
     */
    public function authorize(Request $request): Response
    {
        if ($this->isMcpDisabled()) {
            return $this->withSecurityHeaders($this->disabledResponse());
        }

        return $this->withSecurityHeaders($this->handleAuthorize($request));
    }

    /**
     * GET の本体。返すすべての応答（同意画面・エラー・429・ログイン誘導）に
     * ヘッダを付けるため、公開メソッドは withSecurityHeaders() で包む。
     */
    private function handleAuthorize(Request $request): Response
    {
        $rateLimited = $this->enforceRateLimit($request);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        try {
            $authorize = $this->validator->validate($request->query->all(), $this->resourceUrl(), $this->shopContextService->getBaseUrl());
        } catch (McpOAuthException $e) {
            return $this->errorResponse($e);
        }

        if (!$this->getUser() instanceof Customer) {
            return $this->redirectToLogin($authorize);
        }

        $response = $this->render(self::TEMPLATE_CONSENT, [
            'authorize' => $authorize,
            'params' => $authorize->toQuery(),
            'scopes' => McpOAuthScopes::describe($authorize->getScopes()),
            'shop_name' => $this->shopContextService->getShopName(),
            'form_action' => $this->generateUrl('mcp_oauth_authorize_consent'),
        ]);

        // 会員ごとの画面。共有キャッシュに残さない。
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * POST /ai-chat-assistant/oauth/authorize
     *
     * 同意画面の hidden フィールドも GET と同じ検証に通す（画面の値を信用しない）。
     */
    public function consent(Request $request): Response
    {
        if ($this->isMcpDisabled()) {
            return $this->withSecurityHeaders($this->disabledResponse());
        }

        return $this->withSecurityHeaders($this->handleConsent($request));
    }

    /**
     * POST の本体。
     */
    private function handleConsent(Request $request): Response
    {
        $rateLimited = $this->enforceRateLimit($request);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        // EC-CUBE の会員向け画面と同じく `_token` を AbstractController::isTokenValid() で検証する。
        // 不一致時は内部で AccessDeniedHttpException が飛ぶ（EC-CUBE のエラー画面になる）。
        if (!$this->isTokenValid()) {
            throw new AccessDeniedHttpException('CSRF token is invalid.');
        }

        try {
            $authorize = $this->validator->validate($request->request->all(), $this->resourceUrl(), $this->shopContextService->getBaseUrl());
        } catch (McpOAuthException $e) {
            $this->audit('oauth.authorize', 'error', $e->getError(), $request);

            return $this->errorResponse($e);
        }

        $customer = $this->getUser();
        if (!$customer instanceof Customer) {
            // 同意画面を開いた後にセッションが切れた場合。GET からやり直す。
            return $this->redirectToLogin($authorize);
        }

        if ($request->request->get('decision') !== 'approve') {
            $this->audit('oauth.authorize.deny', 'ok', null, $request);

            return $this->redirect($authorize->errorRedirect('access_denied', 'The resource owner denied the request'));
        }

        $code = $this->oauthService->issueCode(
            $authorize->getClientId(),
            $authorize->getRedirectUri(),
            $authorize->getScopeParameter(),
            $authorize->getCodeChallenge(),
            McpPkce::METHOD,
            $authorize->getResource(),
            (int) $customer->getId()
        );

        $this->audit('oauth.authorize.approve', 'ok', null, $request);

        return $this->redirect($authorize->codeRedirect($code));
    }

    /**
     * MCP を停止しているときの応答（404）。
     */
    private function disabledResponse(): Response
    {
        return $this->render(self::TEMPLATE_ERROR, [
            'message' => 'この店舗では外部 AI 接続（MCP）が停止されています。',
            'error' => 'mcp_disabled',
        ], new Response('', 404));
    }

    private function isMcpDisabled(): bool
    {
        return $this->mcpAvailability !== null && !$this->mcpAvailability->isEnabled();
    }

    /**
     * 同意画面・エラー画面向けの防御ヘッダを付ける（#37）。
     */
    private function withSecurityHeaders(Response $response): Response
    {
        foreach (self::SECURITY_HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /**
     * 未ログイン時の誘導。
     *
     * EC-CUBE 4.2 の会員ログインは `?return_url=` を解釈しない。ログイン後の戻り先は
     * flash `eccube.login.target.path` で渡す（Mypage/login.twig が hidden `_target_path`
     * として描画し、Symfony の DefaultAuthenticationSuccessHandler が遷移先に使う）。
     * セッションが使えず戻り先を保存できない場合だけ、開き直しを案内する画面にする。
     */
    private function redirectToLogin(McpAuthorizeRequest $authorize): Response
    {
        $returnUrl = $this->generateUrl('mcp_oauth_authorize') . '?' . http_build_query(
            $authorize->toQuery(),
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        try {
            $this->setLoginTargetPath($returnUrl);
        } catch (\Throwable) {
            return $this->render(self::TEMPLATE_ERROR, [
                'message' => 'ログイン後にこのページを開き直してください。',
                'error' => 'login_required',
                'login_url' => $this->generateUrl('mypage_login'),
                'return_url' => $returnUrl,
            ]);
        }

        return $this->redirectToRoute('mypage_login');
    }

    /**
     * 検証失敗時の応答。
     *
     * redirect_uri が検証できた場合のみ `error` と `state` を付けて戻す（RFC 6749 4.1.2.1）。
     * できていない場合は遷移せず 400 の画面を返す。
     */
    private function errorResponse(McpOAuthException $e): Response
    {
        $redirectUrl = $e->buildRedirectUrl();
        if ($redirectUrl !== null) {
            return $this->redirect($redirectUrl);
        }

        return $this->render(self::TEMPLATE_ERROR, [
            'message' => 'このアプリからの接続要求は受け付けられませんでした。',
            'error' => $e->getError(),
        ], new Response('', 400));
    }

    /**
     * /authorize のレート制限（設計書 5.8）。超過時は 429 の画面。
     */
    private function enforceRateLimit(Request $request): ?Response
    {
        $ip = $request->getClientIp() ?? 'unknown';

        try {
            $this->rateLimitService->enforce($ip, 'authorize');
        } catch (RateLimitExceededException) {
            return $this->render(self::TEMPLATE_ERROR, [
                'message' => 'リクエストが集中しています。しばらく待ってからもう一度お試しください。',
                'error' => 'temporarily_unavailable',
            ], new Response('', 429));
        }

        return null;
    }

    /**
     * この店舗の MCP エンドポイント URL（トークン行の `resource`）。
     */
    private function resourceUrl(): string
    {
        return $this->shopContextService->buildAbsolutePath('/mcp');
    }

    /**
     * 同意の結果を監査ログに残す。記録失敗は応答に影響させない。
     */
    private function audit(string $event, string $result, ?string $errorCode, Request $request): void
    {
        if ($this->auditRepository === null) {
            return;
        }

        $ip = $request->getClientIp();
        $this->auditRepository->record(
            $event,
            $result,
            $errorCode,
            null,
            $ip !== null ? hash('sha256', $ip) : null
        );
    }
}
