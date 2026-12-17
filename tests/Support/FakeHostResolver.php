<?php

namespace Tests\Support;

use App\Services\Http\HostResolver;

class FakeHostResolver implements HostResolver
{
    /**
     * @param  array<string, string|array<int, string>>  $map
     */
    public function __construct(private readonly array $map = []) {}

    public function resolve(string $host): array
    {
        $host = strtolower(trim($host, '[]'));

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        if (array_key_exists($host, $this->map)) {
            return (array) $this->map[$host];
        }

        return ['93.184.216.34'];
    }
}
