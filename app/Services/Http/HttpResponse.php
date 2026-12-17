<?php

namespace App\Services\Http;

class HttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly mixed $json,
        public readonly array $headers = [],
        public readonly int $attempts = 1,
    ) {}
}
