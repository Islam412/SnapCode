<?php

namespace App\Services\Http;

use App\Exceptions\ExternalApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ExternalHttpClient
{
    /**
     * Send a GET request with timeout and retry/backoff on transient failures.
     */
    public function get(string $url, array $query = [], array $headers = [], string $provider = 'http'): HttpResponse
    {
        return $this->send('GET', $url, $headers, ['query' => $query], $provider);
    }

    /**
     * Send a JSON POST request with timeout and retry/backoff on transient failures.
     */
    public function postJson(string $url, array $payload = [], array $headers = [], string $provider = 'http', ?int $timeout = null): HttpResponse
    {
        return $this->send('POST', $url, $headers, ['json' => $payload], $provider, $timeout);
    }

    private function send(string $method, string $url, array $headers, array $options, string $provider, ?int $timeoutOverride = null): HttpResponse
    {
        $maxAttempts = max(1, (int) config('snapcode.http.retries', 3));
        $baseDelayMs = max(0, (int) config('snapcode.http.retry_delay_ms', 500));
        $timeout = max(1, $timeoutOverride ?? (int) config('snapcode.http.timeout', 20));
        $connectTimeout = max(1, (int) config('snapcode.http.connect_timeout', 10));

        $requestHeaders = array_merge(['Accept' => 'application/json'], $headers);

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $pending = Http::withHeaders($requestHeaders)
                    ->timeout($timeout)
                    ->connectTimeout($connectTimeout);

                $response = $method === 'GET'
                    ? $pending->get($url, $options['query'] ?? [])
                    : $pending->post($url, $options['json'] ?? []);

                $status = $response->status();
                $json = $response->json();

                if ($status === 429 || $status >= 500) {
                    if ($attempt < $maxAttempts) {
                        $this->backoff($attempt, $baseDelayMs);
                        continue;
                    }

                    $message = $this->extractErrorMessage($json)
                        ?: ($status === 429 ? 'Rate limit exceeded by provider.' : 'Provider server error.');

                    throw new ExternalApiException(
                        sprintf('%s (HTTP %d)', $message, $status),
                        $provider,
                        $status === 429 ? ExternalApiException::TYPE_RATE_LIMITED : ExternalApiException::TYPE_SERVER_ERROR,
                        $status,
                        $this->retryAfter($response->header('Retry-After')),
                        $attempt
                    );
                }

                if ($status === 401 || $status === 403) {
                    throw new ExternalApiException(
                        $this->extractErrorMessage($json) ?: 'Provider rejected the API credentials (HTTP '.$status.').',
                        $provider,
                        ExternalApiException::TYPE_UNAUTHORIZED,
                        $status,
                        null,
                        $attempt
                    );
                }

                if ($status >= 400 && $status !== 404) {
                    throw new ExternalApiException(
                        $this->extractErrorMessage($json) ?: sprintf('Provider returned HTTP %d.', $status),
                        $provider,
                        ExternalApiException::TYPE_HTTP_ERROR,
                        $status,
                        null,
                        $attempt
                    );
                }

                return new HttpResponse($status, $json, $response->headers(), $attempt);
            } catch (ExternalApiException $e) {
                throw $e;
            } catch (ConnectionException $e) {
                if ($attempt < $maxAttempts) {
                    $this->backoff($attempt, $baseDelayMs);
                    continue;
                }

                $isTimeout = str_contains(strtolower($e->getMessage()), 'timed out')
                    || str_contains(strtolower($e->getMessage()), 'timeout');

                throw new ExternalApiException(
                    $isTimeout ? 'Request timed out.' : 'Network error while contacting provider.',
                    $provider,
                    $isTimeout ? ExternalApiException::TYPE_TIMEOUT : ExternalApiException::TYPE_NETWORK_ERROR,
                    null,
                    null,
                    $attempt
                );
            }
        }

        // Unreachable, but keeps static analysis happy.
        throw new ExternalApiException('Request failed.', $provider, ExternalApiException::TYPE_NETWORK_ERROR);
    }

    private function backoff(int $attempt, int $baseDelayMs): void
    {
        if ($baseDelayMs <= 0) {
            return;
        }

        $delayMs = $baseDelayMs * (2 ** ($attempt - 1));
        usleep($delayMs * 1000);
    }

    private function retryAfter(?string $header): ?int
    {
        if ($header === null || ! is_numeric($header)) {
            return null;
        }

        return max(0, (int) $header);
    }

    private function extractErrorMessage(mixed $json): ?string
    {
        if (is_array($json)) {
            if (isset($json['error']) && is_array($json['error'])) {
                $nested = $json['error']['message'] ?? null;
                if (is_string($nested) && trim($nested) !== '') {
                    return trim($nested);
                }
            }

            foreach (['message', 'error', 'detail'] as $key) {
                if (isset($json[$key]) && is_string($json[$key]) && trim($json[$key]) !== '') {
                    return trim($json[$key]);
                }
            }
        }

        return null;
    }
}
