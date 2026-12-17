<?php

namespace App\Services\Search\Contracts;

use App\Exceptions\ExternalApiException;

interface WebSearchProvider
{
    public function name(): string;

    /**
     * @return array{query: string, organic: array<int, array<string, mixed>>, knowledge_graph: array<string, mixed>|null, related_searches: array<int, string>, credits: float, estimated_cost_usd: float, http_status: int}
     *
     * @throws ExternalApiException
     */
    public function searchWeb(string $query, array $options = []): array;

    /**
     * @return array{query: string, images: array<int, array<string, mixed>>, credits: float, estimated_cost_usd: float, http_status: int}
     *
     * @throws ExternalApiException
     */
    public function searchImages(string $query, array $options = []): array;
}
