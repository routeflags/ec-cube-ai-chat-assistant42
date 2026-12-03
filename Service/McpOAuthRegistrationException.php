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
 * 動的クライアント登録（RFC 7591）のエラー応答。
 *
 * `error` は RFC 7591 3.2.2 が定める `invalid_redirect_uri` か
 * `invalid_client_metadata` のいずれかに限る。内部情報は含めない。
 */
final class McpOAuthRegistrationException extends RuntimeException
{
    public const INVALID_REDIRECT_URI = 'invalid_redirect_uri';
    public const INVALID_CLIENT_METADATA = 'invalid_client_metadata';

    public function __construct(private string $error, string $description = '')
    {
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
}
