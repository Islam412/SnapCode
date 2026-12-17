<?php

namespace Tests\Unit;

use App\Exceptions\ExternalApiException;
use App\Services\Search\ProviderRateLimiter;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ProviderRateLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('outbound-rate:openfacts');
        config(['snapcode.rate_limits.openfacts_per_minute' => 2]);
    }

    public function test_it_allows_requests_up_to_the_limit_then_blocks_locally(): void
    {
        $limiter = new ProviderRateLimiter;

        $limiter->hit('openbeautyfacts');
        $limiter->hit('openfoodfacts');

        try {
            $limiter->hit('openproductsfacts');
            $this->fail('Expected ExternalApiException for local rate limit.');
        } catch (ExternalApiException $e) {
            $this->assertSame(ExternalApiException::TYPE_LOCAL_RATE_LIMIT, $e->type);
            $this->assertSame(429, $e->httpStatus);
            $this->assertGreaterThan(0, $e->retryAfter);
        }
    }

    public function test_zero_limit_disables_throttling(): void
    {
        config(['snapcode.rate_limits.openfacts_per_minute' => 0]);
        $limiter = new ProviderRateLimiter;

        for ($i = 0; $i < 20; $i++) {
            $limiter->hit('openbeautyfacts');
        }

        $this->assertTrue(true);
    }
}
