<?php

namespace Tests\Feature;

use App\Exceptions\ExternalApiException;
use App\Services\Http\ExternalHttpClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExternalHttpClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'snapcode.http.retries' => 3,
            'snapcode.http.retry_delay_ms' => 0,
        ]);
    }

    public function test_it_retries_transient_server_errors_then_succeeds(): void
    {
        Http::fake([
            'https://provider.test/api' => Http::sequence()
                ->push(['error' => 'temporary'], 503)
                ->push(['ok' => true], 200),
        ]);

        $response = (new ExternalHttpClient)->get('https://provider.test/api', [], [], 'test');

        $this->assertSame(200, $response->status);
        $this->assertSame(['ok' => true], $response->json);
        $this->assertSame(2, $response->attempts);
        Http::assertSentCount(2);
    }

    public function test_it_throws_after_exhausting_retries_on_rate_limit(): void
    {
        Http::fake([
            'https://provider.test/api' => Http::response(['message' => 'Too many requests'], 429, ['Retry-After' => '7']),
        ]);

        try {
            (new ExternalHttpClient)->get('https://provider.test/api', [], [], 'test');
            $this->fail('Expected ExternalApiException.');
        } catch (ExternalApiException $e) {
            $this->assertSame(ExternalApiException::TYPE_RATE_LIMITED, $e->type);
            $this->assertSame(429, $e->httpStatus);
            $this->assertSame(7, $e->retryAfter);
            $this->assertSame(3, $e->attempts);
        }

        Http::assertSentCount(3);
    }

    public function test_it_does_not_retry_unauthorized_errors(): void
    {
        Http::fake([
            'https://provider.test/api' => Http::response(['message' => 'Invalid API key'], 401),
        ]);

        try {
            (new ExternalHttpClient)->get('https://provider.test/api', [], [], 'test');
            $this->fail('Expected ExternalApiException.');
        } catch (ExternalApiException $e) {
            $this->assertSame(ExternalApiException::TYPE_UNAUTHORIZED, $e->type);
            $this->assertSame(1, $e->attempts);
        }

        Http::assertSentCount(1);
    }

    public function test_it_returns_404_responses_to_the_caller(): void
    {
        Http::fake([
            'https://provider.test/api' => Http::response(['status' => 'failure'], 404),
        ]);

        $response = (new ExternalHttpClient)->get('https://provider.test/api', [], [], 'test');

        $this->assertSame(404, $response->status);
        $this->assertSame(['status' => 'failure'], $response->json);
    }
}
