<?php

namespace App\Mcp\OAuth;

use RuntimeException;

class McpOAuthException extends RuntimeException
{
    public function __construct(
        public readonly string $oauthError,
        public readonly string $oauthDescription,
        public readonly int $statusCode = 400,
    ) {
        parent::__construct($oauthDescription);
    }
}
