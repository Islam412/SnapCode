<?php

namespace App\Services\Search;

use App\Exceptions\ExternalApiException;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSource;
use App\Services\SettingsService;

class ProductSearchService
{
    public function __construct(
        private readonly BarcodeLookupService $barcodes,
        private readonly WebSearchService $web,
        private readonly SearchQueryBuilder $queryBuilder,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Run the search pipeline for a single product: barcode lookup first (if a
     * barcode is given), then web + image search fallback. Persists the search
     * outcome on the product and its sources/candidate images.
     *
     * @param  array{barcode?: string|null, name_en?: string|null, name_ar?: string|null, brand?: string|null, size?: string|null, shade?: string|null}  $input
     * @return array<string, mixed>
     */
    public function search(array $input): array
    {
        $product = Product::create([
            'barcode' => $this->cleanString($input['barcode'] ?? null),
            'name_en' => $this->cleanString($input['name_en'] ?? null),
            'name_ar' => $this->cleanString($input['name_ar'] ?? null),
            'brand' => $this->cleanString($input['brand'] ?? null),
            'size' => $this->cleanString($input['size'] ?? null),
            'variant' => $this->cleanString($input['shade'] ?? null),
            'status' => Product::STATUS_PROCESSING,
        ]);

        return $this->searchExisting($product, $input);
    }

    /**
     * Same search pipeline as search(), but for an already existing product
     * (used by the bulk import job). Persisted sources/candidates are upserted
     * by URL so rerunning an interrupted job does not duplicate rows.
     *
     * @param  array{barcode?: string|null, name_en?: string|null, name_ar?: string|null, brand?: string|null, size?: string|null, shade?: string|null}  $input
     * @param  bool  $propagateRateLimit  Rethrow provider/local rate-limit errors
     *                                    so a bulk job can release and back off
     *                                    instead of failing the product.
     * @return array<string, mixed>
     */
    public function searchExisting(Product $product, array $input, bool $propagateRateLimit = false): array
    {
        $barcode = $this->cleanString($input['barcode'] ?? null);

        $apiCalls = 0;
        $cacheHits = 0;
        $estimatedCost = 0.0;
        $apiErrors = [];
        $barcodeAttempts = [];
        $barcodeMatch = null;
        $webQueriesUsed = [];
        $imageQueriesUsed = [];
        $webResults = [];
        $knowledgeGraph = null;
        $imageCandidates = [];

        // 1) Barcode path: exact barcode match across Open Beauty/Food/Products Facts.
        if ($barcode !== null) {
            $lookup = $this->barcodes->lookup($barcode, $product);
            $barcodeAttempts = $lookup['attempts'];
            $apiErrors = array_merge($apiErrors, $lookup['api_errors']);

            [$barcodeCalls, $barcodeCacheHits] = $this->countBarcodeAttempts($barcodeAttempts);
            $apiCalls += $barcodeCalls;
            $cacheHits += $barcodeCacheHits;

            if ($lookup['match'] !== null) {
                $barcodeMatch = $lookup['match'];

                return $this->applyBarcodeMatch(
                    $product,
                    $barcodeMatch,
                    $barcodeAttempts,
                    $apiErrors,
                    $apiCalls,
                    $cacheHits,
                    $estimatedCost
                );
            }

            if ($propagateRateLimit) {
                foreach ($barcodeAttempts as $attempt) {
                    if (($attempt['status'] ?? null) !== 'error') {
                        continue;
                    }

                    $type = (string) ($attempt['error_type'] ?? '');
                    if (in_array($type, [
                        ExternalApiException::TYPE_LOCAL_RATE_LIMIT,
                        ExternalApiException::TYPE_RATE_LIMITED,
                    ], true)) {
                        throw new ExternalApiException(
                            (string) ($attempt['message'] ?? 'Provider rate limit reached.'),
                            (string) ($attempt['provider'] ?? 'openfacts'),
                            $type,
                            isset($attempt['http_status']) ? (int) $attempt['http_status'] : null,
                            isset($attempt['retry_after']) ? (int) $attempt['retry_after'] : null,
                            max(1, (int) ($attempt['attempts'] ?? 1))
                        );
                    }
                }
            }
        }

        // 2) Web + image fallback using queries built from brand/name_en/name_ar/size/shade.
        $queries = $this->queryBuilder->build([
            'barcode' => $barcode,
            'brand' => $input['brand'] ?? null,
            'name_en' => $input['name_en'] ?? null,
            'name_ar' => $input['name_ar'] ?? null,
            'size' => $input['size'] ?? null,
            'shade' => $input['shade'] ?? null,
        ]);

        foreach ($queries['web'] as $query) {
            $webQueriesUsed[] = $query;

            try {
                $call = $this->web->webSearch($query['query'], $product, ['hl' => $query['hl']]);
                $this->accountCall($call, $apiCalls, $cacheHits, $estimatedCost);

                $data = $call['data'];
                foreach (($data['organic'] ?? []) as $item) {
                    $link = $item['link'] ?? null;
                    if (! is_string($link) || $link === '' || isset($webResults[$link])) {
                        continue;
                    }

                    $webResults[$link] = [
                        'title' => (string) ($item['title'] ?? ''),
                        'link' => $link,
                        'snippet' => (string) ($item['snippet'] ?? ''),
                        'position' => (int) ($item['position'] ?? 0),
                        'domain' => (string) ($item['domain'] ?? ''),
                        'query' => $query['query'],
                    ];
                }

                if ($knowledgeGraph === null && ! empty($data['knowledge_graph'])) {
                    $knowledgeGraph = $data['knowledge_graph'];
                    $knowledgeGraph['query'] = $query['query'];
                }
            } catch (ExternalApiException $e) {
                if ($propagateRateLimit && $this->isRateLimitError($e)) {
                    throw $e;
                }

                $apiCalls += $this->accountError($e);
                $error = $e->toArray();
                $error['operation'] = 'web_search';
                $error['query'] = $query['query'];
                $apiErrors[] = $error;

                if ($this->shouldStopWebQueries($e)) {
                    break;
                }
            }
        }

        $imageList = [];
        $seenImageUrls = [];

        foreach ($queries['image'] as $query) {
            $imageQueriesUsed[] = $query;

            try {
                $call = $this->web->imageSearch($query['query'], $product, ['hl' => $query['hl']]);
                $this->accountCall($call, $apiCalls, $cacheHits, $estimatedCost);

                $data = $call['data'];
                foreach (($data['images'] ?? []) as $image) {
                    $url = $image['image_url'] ?? null;
                    if (! is_string($url) || $url === '' || isset($seenImageUrls[$url])) {
                        continue;
                    }
                    $seenImageUrls[$url] = true;
                    $imageList[] = $image;
                }
            } catch (ExternalApiException $e) {
                if ($propagateRateLimit && $this->isRateLimitError($e)) {
                    throw $e;
                }

                $apiCalls += $this->accountError($e);
                $error = $e->toArray();
                $error['operation'] = 'image_search';
                $error['query'] = $query['query'];
                $apiErrors[] = $error;
            }
        }

        $webResults = array_values($webResults);

        // Persist web sources (deduplicated by URL already).
        $savedSourceUrls = [];
        foreach (array_slice($webResults, 0, 20) as $result) {
            if (isset($savedSourceUrls[$result['link']])) {
                continue;
            }
            $savedSourceUrls[$result['link']] = true;

            ProductSource::updateOrCreate(
                [
                    'product_id' => $product->id,
                    'url' => $result['link'],
                ],
                [
                    'title' => $this->truncate($result['title'], 255),
                    'provider' => $this->web->providerName(),
                    'source_type' => 'web',
                    'snippet' => $result['snippet'] !== '' ? $result['snippet'] : null,
                    'fetched_at' => now(),
                ]
            );
        }

        if (is_array($knowledgeGraph)) {
            $kgUrl = $knowledgeGraph['description_link'] ?? $knowledgeGraph['website'] ?? null;
            if (is_string($kgUrl) && $kgUrl !== '' && ! isset($savedSourceUrls[$kgUrl])) {
                ProductSource::updateOrCreate(
                    [
                        'product_id' => $product->id,
                        'url' => $kgUrl,
                    ],
                    [
                        'title' => $this->truncate((string) ($knowledgeGraph['title'] ?? ''), 255),
                        'provider' => $this->web->providerName(),
                        'source_type' => 'knowledge_graph',
                        'snippet' => isset($knowledgeGraph['description']) ? (string) $knowledgeGraph['description'] : null,
                        'fetched_at' => now(),
                    ]
                );
            }
        }

        // Persist candidate images (download/filtering happens in the image phase).
        $maxCandidates = max(1, (int) $this->settings->get('image_max_candidates', 10));
        foreach (array_slice($imageList, 0, $maxCandidates) as $index => $image) {
            $row = ProductImage::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'source_url' => $image['image_url'],
                ],
                [
                    'provider' => $this->web->providerName(),
                    'source_page_url' => $image['page_url'] ?? null,
                    'title' => $this->truncate((string) ($image['title'] ?? ''), 255),
                    'width' => $image['image_width'] ?? null,
                    'height' => $image['image_height'] ?? null,
                    'position' => $index,
                    'is_main' => false,
                    'status' => ProductImage::STATUS_CANDIDATE,
                ]
            );

            $imageCandidates[] = $this->formatImageCandidate($row) + [
                'domain' => (string) ($image['domain'] ?? ''),
                'source' => $image['source'] ?? null,
            ];
        }

        $hasResults = $webResults !== [] || $imageCandidates !== [] || $knowledgeGraph !== null;
        $hasErrors = $apiErrors !== [];
        $errorSummary = $hasErrors ? $this->summarizeErrors($apiErrors) : null;

        if ($hasResults) {
            $product->status = Product::STATUS_NEEDS_REVIEW;
            $product->confidence = null;
            $product->match_reason = sprintf(
                'Found %d web result(s) and %d image candidate(s) via web search; needs review.',
                count($webResults),
                count($imageCandidates)
            );
            $product->is_api_error = $hasErrors;
            $product->error_message = $errorSummary;
        } elseif ($hasErrors) {
            $product->status = Product::STATUS_FAILED;
            $product->confidence = null;
            $product->match_reason = 'Search failed because of API error(s).';
            $product->is_api_error = true;
            $product->error_message = $errorSummary;
        } else {
            $product->status = Product::STATUS_NOT_FOUND;
            $product->confidence = null;
            $product->match_reason = $barcode !== null
                ? 'No exact barcode match and no web/image results.'
                : 'No web/image results found.';
            $product->is_api_error = false;
            $product->error_message = null;
        }

        $product->search_queries = [
            'type' => $barcode !== null ? 'barcode_then_web' : 'web',
            'barcode_attempts' => $barcodeAttempts,
            'web_queries' => $webQueriesUsed,
            'image_queries' => $imageQueriesUsed,
        ];
        $product->processed_at = now();
        $product->save();

        return [
            'product' => $product->fresh(),
            'barcode_match' => null,
            'barcode_attempts' => $barcodeAttempts,
            'web_queries' => $webQueriesUsed,
            'image_queries' => $imageQueriesUsed,
            'web_results' => $webResults,
            'knowledge_graph' => $knowledgeGraph,
            'image_candidates' => $imageCandidates,
            'api_errors' => $apiErrors,
            'api_calls' => $apiCalls,
            'cache_hits' => $cacheHits,
            'estimated_cost_usd' => round($estimatedCost, 6),
        ];
    }

    /**
     * @param  array<string, mixed>  $match
     * @param  array<int, array<string, mixed>>  $barcodeAttempts
     * @param  array<int, array<string, mixed>>  $apiErrors
     * @return array<string, mixed>
     */
    private function applyBarcodeMatch(
        Product $product,
        array $match,
        array $barcodeAttempts,
        array $apiErrors,
        int $apiCalls,
        int $cacheHits,
        float $estimatedCost
    ): array {
        $fields = $match['fields'] ?? [];

        $product->fill([
            'name_en' => $fields['product_name_en'] ?? $fields['product_name'] ?? $product->name_en,
            'name_ar' => $fields['product_name_ar'] ?? $product->name_ar,
            'brand' => $fields['brands'] ?? $product->brand,
            'size' => $fields['quantity'] ?? $product->size,
            'status' => Product::STATUS_NEEDS_REVIEW,
            'confidence' => 1.0,
            'is_api_error' => false,
            'error_message' => null,
            'match_reason' => sprintf(
                'Exact barcode match in %s (%s).',
                $match['provider_name'],
                $match['code']
            ),
            'search_queries' => [
                'type' => 'barcode',
                'barcode_attempts' => $barcodeAttempts,
                'web_queries' => [],
                'image_queries' => [],
            ],
            'processed_at' => now(),
        ]);
        $product->save();

        $title = $fields['product_name'] ?? $fields['product_name_en'] ?? $product->name_en;

        $snippetParts = [];
        foreach (['brands' => 'Brands', 'categories' => 'Categories', 'quantity' => 'Quantity'] as $key => $label) {
            if (! empty($fields[$key])) {
                $snippetParts[] = $label.': '.$fields[$key];
            }
        }

        ProductSource::updateOrCreate(
            [
                'product_id' => $product->id,
                'url' => $match['source_url'],
            ],
            [
                'title' => $this->truncate((string) ($title ?? ''), 255),
                'provider' => $match['provider'],
                'source_type' => 'barcode_db',
                'snippet' => $snippetParts !== [] ? implode(' | ', $snippetParts) : null,
                'fetched_at' => now(),
            ]
        );

        $candidateUrls = [];
        foreach (['image_front_url', 'image_url'] as $imageField) {
            $url = $fields[$imageField] ?? null;
            if (is_string($url) && $url !== '') {
                // Open Facts APIs default to .400.jpg thumbnails; ask for the full
                // size so the image pipeline does not reject them as too small.
                $url = $this->upgradeOpenFactsImageUrl($url);
                if (! isset($candidateUrls[$url])) {
                    $candidateUrls[$url] = true;
                }
            }
        }

        $imageCandidates = [];
        $position = 0;
        foreach (array_keys($candidateUrls) as $url) {
            $isMain = $position === 0;
            $row = ProductImage::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'source_url' => $url,
                ],
                [
                    'provider' => $match['provider'],
                    'source_page_url' => $match['source_url'],
                    'title' => $this->truncate((string) ($title ?? ''), 255),
                    'position' => $position,
                    'is_main' => $isMain,
                    'status' => ProductImage::STATUS_CANDIDATE,
                ]
            );
            $position++;

            $imageCandidates[] = $this->formatImageCandidate($row) + [
                'domain' => $this->domain($url),
                'source' => $match['provider_name'],
            ];
        }

        return [
            'product' => $product->fresh(),
            'barcode_match' => $match,
            'barcode_attempts' => $barcodeAttempts,
            'web_queries' => [],
            'image_queries' => [],
            'web_results' => [],
            'knowledge_graph' => null,
            'image_candidates' => $imageCandidates,
            'api_errors' => $apiErrors,
            'api_calls' => $apiCalls,
            'cache_hits' => $cacheHits,
            'estimated_cost_usd' => round($estimatedCost, 6),
        ];
    }

    private function upgradeOpenFactsImageUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || ! str_contains($host, 'facts.org')) {
            return $url;
        }

        return (string) preg_replace('/\.(100|200|400)\.(jpe?g|png|webp)$/i', '.full.$2', $url);
    }

    /**
     * @param  array{data: array, cached: bool, cost_usd: float}  $call
     */
    private function accountCall(array $call, int &$apiCalls, int &$cacheHits, float &$estimatedCost): void
    {
        if ($call['cached']) {
            $cacheHits++;
        } else {
            $apiCalls++;
            $estimatedCost += (float) ($call['cost_usd'] ?? 0.0);
        }
    }

    private function accountError(ExternalApiException $e): int
    {
        if (in_array($e->type, [
            ExternalApiException::TYPE_MISSING_KEY,
            ExternalApiException::TYPE_LOCAL_RATE_LIMIT,
        ], true)) {
            return 0;
        }

        return max(1, $e->attempts);
    }

    private function isRateLimitError(ExternalApiException $e): bool
    {
        return in_array($e->type, [
            ExternalApiException::TYPE_LOCAL_RATE_LIMIT,
            ExternalApiException::TYPE_RATE_LIMITED,
        ], true);
    }

    private function shouldStopWebQueries(ExternalApiException $e): bool
    {
        return in_array($e->type, [
            ExternalApiException::TYPE_MISSING_KEY,
            ExternalApiException::TYPE_LOCAL_RATE_LIMIT,
            ExternalApiException::TYPE_UNAUTHORIZED,
            ExternalApiException::TYPE_RATE_LIMITED,
        ], true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $attempts
     * @return array{0: int, 1: int} [apiCalls, cacheHits]
     */
    private function countBarcodeAttempts(array $attempts): array
    {
        $apiCalls = 0;
        $cacheHits = 0;

        foreach ($attempts as $attempt) {
            if (($attempt['status'] ?? null) === 'error') {
                $type = $attempt['error_type'] ?? null;
                if (in_array($type, [ExternalApiException::TYPE_MISSING_KEY, ExternalApiException::TYPE_LOCAL_RATE_LIMIT], true)) {
                    continue;
                }
                $apiCalls += max(1, (int) ($attempt['attempts'] ?? 1));
                continue;
            }

            if (! empty($attempt['cached'])) {
                $cacheHits++;
            } else {
                $apiCalls++;
            }
        }

        return [$apiCalls, $cacheHits];
    }

    /**
     * @param  array<int, array<string, mixed>>  $apiErrors
     */
    private function summarizeErrors(array $apiErrors): string
    {
        $parts = [];

        foreach ($apiErrors as $error) {
            $parts[] = sprintf(
                '%s %s: %s',
                $error['provider'] ?? 'provider',
                $error['operation'] ?? '',
                $error['message'] ?? 'API error'
            );
        }

        $summary = implode('; ', $parts);

        return $this->truncate($summary, 2000) ?? 'API error';
    }

    /**
     * @return array<string, mixed>
     */
    private function formatImageCandidate(ProductImage $image): array
    {
        return [
            'id' => $image->id,
            'image_url' => $image->source_url,
            'page_url' => $image->source_page_url,
            'title' => $image->title,
            'width' => $image->width,
            'height' => $image->height,
            'provider' => $image->provider,
            'position' => $image->position,
            'domain' => $this->domain((string) ($image->source_page_url ?: $image->source_url)),
        ];
    }

    private function domain(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? (string) preg_replace('/^www\./i', '', $host) : '';
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function truncate(?string $value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr($value, 0, $length);
    }
}
