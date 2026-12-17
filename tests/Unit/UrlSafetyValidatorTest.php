<?php

namespace Tests\Unit;

use App\Exceptions\UnsafeUrlException;
use App\Services\Http\UrlSafetyValidator;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeHostResolver;

class UrlSafetyValidatorTest extends TestCase
{
    private UrlSafetyValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new UrlSafetyValidator(new FakeHostResolver([
            'cdn.example' => ['93.184.216.34'],
            'internal.test' => ['192.168.1.10'],
            'mixed.test' => ['93.184.216.34', '10.0.0.5'],
            'v6public.test' => ['2606:4700:4700::1111'],
            'v6local.test' => ['fc00::1'],
        ]));
    }

    public function test_public_and_private_ip_detection(): void
    {
        foreach (['8.8.8.8', '93.184.216.34', '1.1.1.1', '2606:4700:4700::1111', '::ffff:93.184.216.34', '::ffff:5db8:d822'] as $ip) {
            $this->assertTrue($this->validator->isPublicIp($ip), $ip.' should be public');
        }

        foreach ([
            '0.0.0.0',
            '10.0.0.1',
            '100.64.0.1',
            '127.0.0.1',
            '169.254.169.254',
            '172.16.0.1',
            '172.31.255.255',
            '192.0.2.10',
            '192.168.1.1',
            '198.18.0.1',
            '224.0.0.1',
            '240.0.0.1',
            '255.255.255.255',
            '::1',
            '::',
            'fc00::1',
            'fd12:3456::1',
            'fe80::1',
            'ff02::1',
            '::ffff:127.0.0.1',
            '::ffff:7f00:1',
            '::ffff:10.0.0.1',
            '64:ff9b::7f00:1',
            '2002:7f00:1::',
            '2001:0:4136:e378:8000:63bf:3fff:fdd2',
            'not-an-ip',
        ] as $ip) {
            $this->assertFalse($this->validator->isPublicIp($ip), $ip.' should be blocked');
        }
    }

    public function test_it_accepts_public_urls_and_returns_host_and_ips(): void
    {
        $checked = $this->validator->validate('https://cdn.example/path/image.jpg?x=1');

        $this->assertSame('https', $checked['scheme']);
        $this->assertSame('cdn.example', $checked['host']);
        $this->assertSame(443, $checked['port']);
        $this->assertSame(['93.184.216.34'], $checked['ips']);
    }

    public function test_it_rejects_internal_and_malformed_urls(): void
    {
        $unsafe = [
            'http://127.0.0.1/image.jpg',
            'http://localhost/image.jpg',
            'http://foo.localhost/image.jpg',
            'http://service.local/image.jpg',
            'http://service.internal/image.jpg',
            'https://internal.test/image.jpg',
            'https://mixed.test/image.jpg',
            'https://v6local.test/image.jpg',
            'ftp://cdn.example/image.jpg',
            'file:///etc/passwd',
            'https://user:pass@cdn.example/image.jpg',
            'not-a-url',
            '',
        ];

        foreach ($unsafe as $url) {
            try {
                $this->validator->validate($url);
                $this->fail('Expected UnsafeUrlException for '.$url);
            } catch (UnsafeUrlException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
