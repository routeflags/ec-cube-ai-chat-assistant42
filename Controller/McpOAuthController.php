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

use Plugin\AiChatAssistant42\Repository\McpAuditRepository;
use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpOAuthException;
use Plugin\AiChatAssistant42\Service\McpOAuthService;
use Plugin\AiChatAssistant42\Service\RateLimitExceededException;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * MCP OAuth のトークンエンドポイント。
 *
 * 認可画面（/authorize）は会員ログインとセッションが前提になるため別途。
 * ここはコード交換・リフレッシュ・失効のみを扱い、応答形式は RFC 6749 5.1/5.2 に合わせる。
 */
class McpOAuthController
{
    public function __construct(
        private McpOAuthService $oauthService,
        private ?RateLimitService $rateLimitService = null,
        private ?McpAuditRepository $auditRepository = null,
        private ?McpAvailability $mcpAvailability = null,
    ) {
    }

    /**
     * POST /ai-chat-assistant/oauth/token
     */
    public function token(Request $request): JsonResponse
    {
        if ($this->isMcpDisabled()) {
            return $this->disabledResponse();
        }

        if ($limited = $this->enforceRateLimit($request, 'token')) {
            return $limited;
        }

        $grantType = (string) $request->request->get('grant_type', '');
        $clientId = (string) $request->request->get('client_id', '');

        try {
            if ($clientId === '') {
                throw new McpOAuthException('invalid_request', 'client_id is required');
            }

            $tokens = match ($grantType) {
                'authorization_code' => $this->oauthService->exchangeCode(
                    (string) $request->request->get('code', ''),
                    (string) $request->request->get('code_verifier', ''),
                    $clientId,
                    (string) $request->request->get('redirect_uri', ''),
                    $request->request->get('resource')
                ),
                'refresh_token' => $this->oauthService->refresh(
                    (string) $request->request->get('refresh_token', ''),
                    $clientId
                ),
                default => throw new McpOAuthException('unsupported_grant_type', 'Unsupported grant_type'),
            };
        } catch (McpOAuthException $e) {
            $this->audit('oauth.token.' . $grantType, 'error', $e->getError(), $request);

            return $this->errorResponse($e);
        }

        $this->audit('oauth.token.' . $grantType, 'ok', null, $request);

        return $this->jsonResponse($tokens, 200);
    }

    /**
     * POST /ai-chat-assistant/oauth/revoke
     *
     * トークンの種類は問わず 200 を返す（RFC 7009）。存在しないトークンも 200。
     */
    public function revoke(Request $request): Response
    {
        if ($this->isMcpDisabled()) {
            return $this->disabledResponse();
        }

        if ($limited = $this->enforceRateLimit($request, 'revoke')) {
            return new Response('', 429, ['Cache-Control' => 'no-store']);
        }

        $this->oauthService->revoke((string) $request->request->get('token', ''));
        $this->audit('oauth.revoke', 'ok', null, $request);

        return new Response('', 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * トークンエンドポイントのレート制限。超過時は 429 + `temporarily_unavailable`。
     */
    private function enforceRateLimit(Request $request, string $tool): ?JsonResponse
    {
        if ($this->rateLimitService === null) {
            return null;
        }

        try {
            $this->rateLimitService->enforce($request->getClientIp() ?? 'unknown', $tool);
        } catch (RateLimitExceededException) {
            $this->audit('oauth.' . $tool, 'error', 'rate_limited', $request);

            return $this->jsonResponse([
                'error' => 'temporarily_unavailable',
                'error_description' => 'Too many requests',
            ], 429);
        }

        return null;
    }

    /**
     * 監査ログ。記録失敗は応答に影響させない（McpAuditRepository 側で握る）。
     */
    private function audit(string $event, string $result, ?string $errorCode, Request $request): void
    {
        if ($this->auditRepository === null) {
            return;
        }

        // IP はそのまま保存せずハッシュ化する（既存のツール監査と同じ扱い）。
        $ip = $request->getClientIp();
        $this->auditRepository->record(
            $event,
            $result,
            $errorCode,
            null,
            $ip !== null ? hash('sha256', $ip) : null
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(array $payload, int $status): JsonResponse
    {
        return new JsonResponse($payload, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function errorResponse(McpOAuthException $e): JsonResponse
    {
        return $this->jsonResponse([
            'error' => $e->getError(),
            'error_description' => $e->getErrorDescription(),
        ], 400);
    }

    private function isMcpDisabled(): bool
    {
        return $this->mcpAvailability !== null && !$this->mcpAvailability->isEnabled();
    }

    /**
     * MCP の公開を停止しているときの応答（404）。
     */
    private function disabledResponse(): JsonResponse
    {
        return $this->jsonResponse([
            'error' => 'mcp_disabled',
            'error_description' => 'MCP is disabled for this store.',
        ], 404);
    }
}
