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

use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpOAuthClientRegistrationService;
use Plugin\AiChatAssistant42\Service\McpOAuthRegistrationException;
use Plugin\AiChatAssistant42\Service\RateLimitExceededException;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * 動的クライアント登録（DCR / RFC 7591）。
 *
 * POST /ai-chat-assistant/oauth/register
 *
 * 公開クライアント（`token_endpoint_auth_method: none`）だけを登録する。
 * 検証と保存は McpOAuthClientRegistrationService に任せ、ここは HTTP の接着に限る。
 * 登録は書き込みを伴うため、IP 単位でレート制限をかける（RateLimitService 'register'）。
 */
class McpOAuthRegisterController
{
    public function __construct(
        private McpOAuthClientRegistrationService $registrationService,
        private RateLimitService $rateLimitService,
        private ?McpAvailability $mcpAvailability = null,
    ) {
    }

    /**
     * POST /ai-chat-assistant/oauth/register
     */
    public function register(Request $request): JsonResponse
    {
        if ($this->isMcpDisabled()) {
            return $this->disabledResponse();
        }

        $rateLimited = $this->enforceRateLimit($request);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        $metadata = json_decode((string) $request->getContent(), true);
        if (!is_array($metadata)) {
            return $this->errorResponse(new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                'Request body must be a JSON object'
            ));
        }

        try {
            $response = $this->registrationService->register($metadata, $request->getClientIp());
        } catch (McpOAuthRegistrationException $e) {
            return $this->errorResponse($e);
        }

        // RFC 7591 3.2.1。登録結果はキャッシュさせない。
        return new JsonResponse($response, 201, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * 登録のレート制限。超過時は 429（RFC 6749 5.2 のエラー形式で返す）。
     */
    private function enforceRateLimit(Request $request): ?JsonResponse
    {
        try {
            $this->rateLimitService->enforce($request->getClientIp() ?? 'unknown', 'register');
        } catch (RateLimitExceededException $e) {
            $response = $this->errorResponse(new McpOAuthRegistrationException(
                'temporarily_unavailable',
                'Too many registration requests. Try again later.'
            ));
            $response->setStatusCode(429);
            $response->headers->set('Retry-After', (string) $e->getRetryAfterSeconds());

            return $response;
        }

        return null;
    }

    private function errorResponse(McpOAuthRegistrationException $e): JsonResponse
    {
        return new JsonResponse([
            'error' => $e->getError(),
            'error_description' => $e->getErrorDescription(),
        ], 400, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /**
     * MCP を停止しているか（設定未注入時は有効として扱う）。
     */
    private function isMcpDisabled(): bool
    {
        return $this->mcpAvailability !== null && !$this->mcpAvailability->isEnabled();
    }

    /**
     * MCP の公開を停止しているときの応答（404）。登録も行わない。
     */
    private function disabledResponse(): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'mcp_disabled', 'error_description' => 'MCP is disabled for this store.'],
            404,
            ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']
        );
    }
}
