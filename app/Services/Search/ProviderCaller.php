<?php

namespace App\Services\Search;

use App\Exceptions\ExternalApiException;
use App\Models\ApiUsage;
use App\Models\Product;
use App\Models\SearchCache;
use Closure;

class ProviderCaller
{
    public function __construct(private readonly ProviderRateLimiter $limiter) {}

    /**
     * Call an external provider with search caching, outbound rate limiting,
     * API usage recording, and normalized error handling.
     *
     * @param  Closure(): array{data: array, cost_usd?: float, http_status?: int|null, request_count?: int}  $fetcher
     * @return array{data: array, cached: bool, cost_usd: float}
     *
     * @throws ExternalApiException
     */
    public function call(
        string $provider,
        string $operation,
        string $query,
        array $params,
        Closure $fetcher,
        ?Product $product = null
    ): array {
        $cacheKey = $this->cacheKey($provider, $operation, $query, $params);
        $ttlDays = (int) config('snapcode.cache.search_ttl_days', 30);

        if ($ttlDays > 0) {
            $cached = SearchCache::query()->where('cache_key', $cacheKey)->first();

            if (
                $cached !== null
                && ($cached->expires_at === null || $cached->expires_at->isFuture())
                && is_array($cached->response)
            ) {
                return [
                    'data' => $cached->response,
                    'cached' => true,
                    'cost_usd' => 0.0,
                ];
            }
        }

        try {
            $this->limiter->hit($provider);

            $result = $fetcher();
            $data = $result['data'];
            $costUsd = (float) ($result['cost_usd'] ?? 0.0);

            if ($ttlDays > 0) {
                SearchCache::query()->updateOrCreate(
                    ['cache_key' => $cacheKey],
                    [
                        'provider' => $provider,
                        'operation' => $operation,
                        'query' => $query,
                        'response' => $data,
                        'expires_at' => now()->addDays($ttlDays),
                    ]
                );
            }

            $this->recordUsage(
                $product,
                $provider,
                $operation,
                'success',
                $result['http_status'] ?? null,
                (int) ($result['request_count'] ?? 1),
                $costUsd,
                null
            );

            return [
                'data' => $data,
                'cached' => false,
                'cost_usd' => $costUsd,
            ];
        } catch (ExternalApiException $e) {
            $this->recordUsage(
                $product,
                $provider,
                $operation,
                'error',
                $e->httpStatus,
                $e->attempts,
                0.0,
                $e->getMessage()
            );

            throw $e;
        }
    }

    private function cacheKey(string $provider, string $operation, string $query, array $params): string
    {
        $normalizedParams = $this->sortRecursive($params);

        return hash('sha256', json_encode(
            [$provider, $operation, trim($query), $normalizedParams],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    private function sortRecursive(array $value): array
    {
        ksort($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortRecursive($item);
            }
        }

        return $value;
    }

    private function recordUsage(
        ?Product $product,
        string $provider,
        string $operation,
        string $status,
        ?int $httpStatus,
        int $requestCount,
        float $costUsd,
        ?string $errorMessage
    ): void {
        ApiUsage::create([
            'product_id' => $product?->id,
            'import_batch_id' => $product?->import_batch_id,
            'provider' => $provider,
            'operation' => $operation,
            'status' => $status,
            'http_status' => $httpStatus,
            'request_count' => $requestCount,
            'estimated_cost_usd' => $costUsd,
            'error_message' => $errorMessage,
        ]);
    }
}
