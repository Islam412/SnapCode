<?php

namespace App\Services\Http;

use App\Exceptions\UnsafeUrlException;

class UrlSafetyValidator
{
    /**
     * IPv4 ranges that must never be contacted (private, loopback, link-local,
     * CGNAT, documentation, benchmarking, multicast and reserved ranges).
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private const BLOCKED_V4 = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.88.99.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * Validate a URL and return its parsed host/port plus resolved public IPs.
     *
     * @return array{url: string, scheme: string, host: string, port: int, ips: array<int, string>}
     *
     * @throws UnsafeUrlException
     */
    public function validate(string $url): array
    {
        $url = trim($url);
        $parts = parse_url($url);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new UnsafeUrlException('Invalid image URL.');
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new UnsafeUrlException('Only http and https URLs are allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrlException('URLs with credentials are not allowed.');
        }

        $host = strtolower(rtrim(trim((string) $parts['host']), '.'));
        $host = trim($host, '[]');

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new UnsafeUrlException('Local or internal hostnames are not allowed.');
        }

        $ips = $this->resolver->resolve($host);
        if ($ips === []) {
            throw new UnsafeUrlException('Hostname could not be resolved.');
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp((string) $ip)) {
                throw new UnsafeUrlException('URL resolves to a private or internal network address.');
            }
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        return [
            'url' => $url,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'ips' => array_values(array_map('strval', $ips)),
        ];
    }

    public function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');

        // IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1).
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $match)) {
            $ip = $match[1];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }

            foreach (self::BLOCKED_V4 as [$network, $prefix]) {
                $mask = (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
                if (($long & $mask) === (ip2long($network) & $mask)) {
                    return false;
                }
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            if ($packed === false || strlen($packed) !== 16) {
                return false;
            }

            // IPv4-mapped ::ffff:0:0/96 (both dotted and hex notation): validate
            // the embedded IPv4 address. Must run before the PHP range flags
            // because PHP treats ::ffff:0:0/96 as reserved.
            if (
                substr($packed, 0, 10) === str_repeat("\0", 10)
                && ord($packed[10]) === 0xff
                && ord($packed[11]) === 0xff
            ) {
                $embedded = @inet_ntop(substr($packed, 12, 4));

                return is_string($embedded) && $this->isPublicIp($embedded);
            }

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }

            $first = ord($packed[0]);
            $second = ord($packed[1]);

            // Multicast ff00::/8
            if ($first === 0xff) {
                return false;
            }
            // Unique local fc00::/7
            if (($first & 0xfe) === 0xfc) {
                return false;
            }
            // Link-local fe80::/10
            if ($first === 0xfe && ($second & 0xc0) === 0x80) {
                return false;
            }
            // IPv4-compatible ::/96 addresses (mapped IPv4 handled above).
            if (substr($packed, 0, 12) === str_repeat("\0", 12)) {
                return false;
            }
            // 6to4 (2002::/16) and Teredo (2001:0000::/32) can tunnel to IPv4.
            if ($first === 0x20 && $second === 0x02) {
                return false;
            }
            if ($first === 0x20 && $second === 0x01 && substr($packed, 2, 2) === "\0\0") {
                return false;
            }
            // NAT64 prefixes (64:ff9b::/96 and 64:ff9b:1::/48).
            if (
                $first === 0x00
                && $second === 0x64
                && ord($packed[2]) === 0xff
                && ord($packed[3]) === 0x9b
            ) {
                return false;
            }

            return true;
        }

        return false;
    }
}
