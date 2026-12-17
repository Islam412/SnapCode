<?php

namespace App\Exceptions;

use RuntimeException;

class ExternalApiException extends RuntimeException
{
    public const TYPE_MISSING_KEY = 'missing_key';
    public const TYPE_LOCAL_RATE_LIMIT = 'local_rate_limit';
    public const TYPE_UNAUTHORIZED = 'unauthorized';
    public const TYPE_RATE_LIMITED = 'rate_limited';
    public const TYPE_SERVER_ERROR = 'server_error';
    public const TYPE_TIMEOUT = 'timeout';
    public const TYPE_NETWORK_ERROR = 'network_error';
    public const TYPE_INVALID_RESPONSE = 'invalid_response';
    public const TYPE_HTTP_ERROR = 'http_error';

    public function __construct(
        string $message,
        public readonly string $provider,
        public readonly string $type,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfter = null,
        public readonly int $attempts = 1,
    ) {
        parent::__construct($message);
    }

    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'type' => $this->type,
            'http_status' => $this->httpStatus,
            'retry_after' => $this->retryAfter,
            'message' => $this->getMessage(),
        ];
    }
}
