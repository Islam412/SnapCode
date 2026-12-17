<?php

namespace App\Services\Search;

use App\Models\Product;
use App\Services\Search\Contracts\WebSearchProvider;

class WebSearchService
{
    public function __construct(
        private readonly WebSearchProvider $provider,
        private readonly ProviderCaller $caller,
    ) {}

    public function providerName(): string
    {
        return $this->provider->name();
    }

    /**
     * @return array{data: array, cached: bool, cost_usd: float}
     */
    public function webSearch(string $query, ?Product $product = null, array $options = []): array
    {
        $params = [
            'gl' => $options['gl'] ?? config('snapcode.serper.gl', 'eg'),
            'hl' => $options['hl'] ?? config('snapcode.serper.hl', 'en'),
            'num' => $options['num'] ?? null,
        ];

        return $this->caller->call(
            $this->provider->name(),
            'web_search',
            $query,
            $params,
            function () use ($query, $options): array {
                $data = $this->provider->searchWeb($query, $options);

                return [
                    'data' => $data,
                    'cost_usd' => (float) ($data['estimated_cost_usd'] ?? 0.0),
                    'http_status' => (int) ($data['http_status'] ?? 200),
                    'request_count' => 1,
                ];
            },
            $product
        );
    }

    /**
     * @return array{data: array, cached: bool, cost_usd: float}
     */
    public function imageSearch(string $query, ?Product $product = null, array $options = []): array
    {
        $num = $options['num'] ?? config('snapcode.serper.images_num', 20);

        $params = [
            'gl' => $options['gl'] ?? config('snapcode.serper.gl', 'eg'),
            'hl' => $options['hl'] ?? config('snapcode.serper.hl', 'en'),
            'num' => $num,
        ];

        return $this->caller->call(
            $this->provider->name(),
            'image_search',
            $query,
            $params,
            function () use ($query, $options, $num): array {
                $data = $this->provider->searchImages($query, ['num' => $num] + $options);

                return [
                    'data' => $data,
                    'cost_usd' => (float) ($data['estimated_cost_usd'] ?? 0.0),
                    'http_status' => (int) ($data['http_status'] ?? 200),
                    'request_count' => 1,
                ];
            },
            $product
        );
    }
}
