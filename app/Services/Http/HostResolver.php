<?php

namespace App\Services\Http;

interface HostResolver
{
    /**
     * Resolve a hostname to its IP addresses (IPv4 and IPv6).
     *
     * @return array<int, string>
     */
    public function resolve(string $host): array;
}
