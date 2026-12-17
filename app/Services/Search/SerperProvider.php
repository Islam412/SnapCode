<?php

namespace App\Services\Search;

use App\Exceptions\ExternalApiException;
use App\Services\Http\ExternalHttpClient;
use App\Services\Search\Contracts\WebSearchProvider;
use App\Services\SettingsService;

class SerperProvider implements WebSearchProvider
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ExternalHttpClient $http,
    ) {}

    public function name(): string
    {
        return 'serper';
    }

    public function searchWeb(string $query, array $options = []): array
    {
        $apiKey = $this->requireApiKey();

        $payload = array_filter([
            'q' => $query,
            'gl' => $options['gl'] ?? config('snapcode.serper.gl', 'eg'),
            'hl' => $options['hl'] ?? config('snapcode.serper.hl', 'en'),
            'num' => $options['num'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        $response = $this->http->postJson(
            $this->endpoint('/search'),
            $payload,
            ['X-API-KEY' => $apiKey],
            'serper'
        );

        $this->ensureSuccessfulJson($response->status, $response->json, $response->attempts);

        $body = $response->json;

        $organic = [];
        foreach (($body['organic'] ?? []) as $item) {
            if (! is_array($item) || empty($item['link'])) {
                continue;
            }

            $link = (string) $item['link'];
            $organic[] = [
                'title' => (string) ($item['title'] ?? ''),
                'link' => $link,
                'snippet' => (string) ($item['snippet'] ?? ''),
                'position' => (int) ($item['position'] ?? 0),
                'domain' => $this->domain($link),
            ];
        }

        $knowledgeGraph = null;
        if (isset($body['knowledgeGraph']) && is_array($body['knowledgeGraph'])) {
            $kg = $body['knowledgeGraph'];
            $knowledgeGraph = [
                'title' => (string) ($kg['title'] ?? ''),
                'description' => (string) ($kg['description'] ?? ''),
                'website' => isset($kg['website']) ? (string) $kg['website'] : null,
                'image_url' => isset($kg['imageUrl']) ? (string) $kg['imageUrl'] : null,
                'description_source' => isset($kg['descriptionSource']) ? (string) $kg['descriptionSource'] : null,
                'description_link' => isset($kg['descriptionLink']) ? (string) $kg['descriptionLink'] : null,
            ];
        }

        $related = [];
        foreach (($body['relatedSearches'] ?? []) as $item) {
            if (is_array($item) && ! empty($item['query'])) {
                $related[] = (string) $item['query'];
            } elseif (is_string($item) && $item !== '') {
                $related[] = $item;
            }
        }

        $credits = (float) ($body['credits'] ?? 1);

        return [
            'query' => $query,
            'organic' => $organic,
            'knowledge_graph' => $knowledgeGraph,
            'related_searches' => $related,
            'credits' => $credits,
            'estimated_cost_usd' => round($credits * (float) config('snapcode.serper.cost_per_query_usd', 0.001), 6),
            'http_status' => $response->status,
        ];
    }

    public function searchImages(string $query, array $options = []): array
    {
        $apiKey = $this->requireApiKey();

        $num = (int) ($options['num'] ?? config('snapcode.serper.images_num', 20));
        $num = max(1, min(100, $num));

        $payload = [
            'q' => $query,
            'gl' => $options['gl'] ?? config('snapcode.serper.gl', 'eg'),
            'hl' => $options['hl'] ?? config('snapcode.serper.hl', 'en'),
            'num' => $num,
        ];

        $response = $this->http->postJson(
            $this->endpoint('/images'),
            $payload,
            ['X-API-KEY' => $apiKey],
            'serper'
        );

        $this->ensureSuccessfulJson($response->status, $response->json, $response->attempts);

        $body = $response->json;

        $images = [];
        foreach (($body['images'] ?? []) as $item) {
            if (! is_array($item) || empty($item['imageUrl'])) {
                continue;
            }

            $pageUrl = isset($item['link']) ? (string) $item['link'] : null;
            $images[] = [
                'title' => (string) ($item['title'] ?? ''),
                'image_url' => (string) $item['imageUrl'],
                'image_width' => isset($item['imageWidth']) ? (int) $item['imageWidth'] : null,
                'image_height' => isset($item['imageHeight']) ? (int) $item['imageHeight'] : null,
                'thumbnail_url' => isset($item['thumbnailUrl']) ? (string) $item['thumbnailUrl'] : null,
                'source' => isset($item['source']) ? (string) $item['source'] : null,
                'domain' => isset($item['domain'])
                    ? (string) $item['domain']
                    : ($pageUrl ? $this->domain($pageUrl) : null),
                'page_url' => $pageUrl,
                'position' => (int) ($item['position'] ?? 0),
            ];
        }

        $credits = (float) ($body['credits'] ?? 1);

        return [
            'query' => $query,
            'images' => $images,
            'credits' => $credits,
            'estimated_cost_usd' => round($credits * (float) config('snapcode.serper.cost_per_query_usd', 0.001), 6),
            'http_status' => $response->status,
        ];
    }

    private function requireApiKey(): string
    {
        $key = trim($this->settings->secretValue('serper_api_key'));

        if ($key === '') {
            throw new ExternalApiException(
                'Serper API key is not configured.',
                'serper',
                ExternalApiException::TYPE_MISSING_KEY,
                null,
                null,
                0
            );
        }

        return $key;
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('snapcode.serper.base_url', 'https://google.serper.dev'), '/').$path;
    }

    private function ensureSuccessfulJson(int $status, mixed $json, int $attempts): void
    {
        if ($status !== 200) {
            throw new ExternalApiException(
                sprintf('Serper returned HTTP %d.', $status),
                'serper',
                ExternalApiException::TYPE_HTTP_ERROR,
                $status,
                null,
                $attempts
            );
        }

        if (! is_array($json)) {
            throw new ExternalApiException(
                'Serper returned an invalid JSON response.',
                'serper',
                ExternalApiException::TYPE_INVALID_RESPONSE,
                $status,
                null,
                $attempts
            );
        }
    }

    private function domain(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? preg_replace('/^www\./i', '', $host) : '';
    }
}
