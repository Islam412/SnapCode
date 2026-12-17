<?php

namespace App\Services\Search;

use App\Exceptions\ExternalApiException;
use App\Models\Product;
use App\Services\Http\ExternalHttpClient;

class BarcodeLookupService
{
    public function __construct(
        private readonly ProviderCaller $caller,
        private readonly ExternalHttpClient $http,
        private readonly BarcodeValidator $validator,
    ) {}

    /**
     * Look up a barcode in Open Beauty Facts, then Open Food Facts, then Open
     * Products Facts. Accepts only an exact barcode match (canonical GTIN).
     *
     * @return array{
     *     match: array<string, mixed>|null,
     *     attempts: array<int, array<string, mixed>>,
     *     api_errors: array<int, array<string, mixed>>
     * }
     */
    public function lookup(string $barcode, ?Product $product = null): array
    {
        $attempts = [];
        $apiErrors = [];
        $match = null;

        $fields = config('snapcode.open_facts.fields', []);
        $userAgent = (string) config('snapcode.open_facts.user_agent');

        foreach (config('snapcode.open_facts.providers', []) as $provider) {
            $key = (string) $provider['key'];
            $name = (string) $provider['name'];
            $baseUrl = rtrim((string) $provider['base_url'], '/');
            $url = $baseUrl.'/api/v3/product/'.rawurlencode($barcode).'.json';

            $attempt = [
                'provider' => $key,
                'provider_name' => $name,
                'status' => 'not_found',
                'cached' => false,
                'http_status' => null,
                'matched_code' => null,
                'message' => null,
                'error_type' => null,
                'retry_after' => null,
            ];

            try {
                $call = $this->caller->call(
                    $key,
                    'barcode_lookup',
                    $barcode,
                    ['fields' => $fields, 'url' => $url],
                    function () use ($url, $fields, $userAgent, $key): array {
                        $response = $this->http->get(
                            $url,
                            ['fields' => implode(',', $fields)],
                            ['User-Agent' => $userAgent],
                            $key
                        );

                        if ($response->status === 200 && ! is_array($response->json)) {
                            throw new ExternalApiException(
                                'Provider returned an invalid JSON response.',
                                $key,
                                ExternalApiException::TYPE_INVALID_RESPONSE,
                                200,
                                null,
                                $response->attempts
                            );
                        }

                        return [
                            'data' => [
                                'http_status' => $response->status,
                                'body' => is_array($response->json) ? $response->json : null,
                            ],
                            'cost_usd' => 0.0,
                            'http_status' => $response->status,
                            'request_count' => $response->attempts,
                        ];
                    },
                    $product
                );

                $data = $call['data'];
                $httpStatus = $data['http_status'] ?? null;
                $attempt['cached'] = $call['cached'];
                $attempt['http_status'] = $httpStatus;

                if ($httpStatus === 404) {
                    $attempts[] = $attempt;
                    continue;
                }

                if ($httpStatus !== 200) {
                    throw new ExternalApiException(
                        sprintf('Provider returned HTTP %s.', (string) $httpStatus),
                        $key,
                        ExternalApiException::TYPE_HTTP_ERROR,
                        is_int($httpStatus) ? $httpStatus : null,
                        null,
                        1
                    );
                }

                $body = $data['body'] ?? null;
                if (! is_array($body)) {
                    throw new ExternalApiException(
                        'Provider returned an invalid JSON response.',
                        $key,
                        ExternalApiException::TYPE_INVALID_RESPONSE,
                        200,
                        null,
                        1
                    );
                }

                $status = $body['status'] ?? null;
                $productData = $body['product'] ?? null;

                if (! (($status === 'success') || ($status === 1)) || ! is_array($productData)) {
                    $attempts[] = $attempt;
                    continue;
                }

                $rawCode = $body['code'] ?? ($productData['code'] ?? null);
                $apiCode = is_string($rawCode) || is_int($rawCode)
                    ? (preg_replace('/\D+/', '', (string) $rawCode) ?? '')
                    : '';
                $attempt['matched_code'] = $apiCode !== '' ? $apiCode : null;

                if (! $this->validator->matches($barcode, $apiCode)) {
                    $attempt['status'] = 'mismatch';
                    $attempt['message'] = 'Returned barcode does not match the requested barcode.';
                    $attempts[] = $attempt;
                    continue;
                }

                $attempt['status'] = 'found';
                $attempts[] = $attempt;

                $match = [
                    'provider' => $key,
                    'provider_name' => $name,
                    'code' => $apiCode,
                    'source_url' => $baseUrl.'/product/'.rawurlencode($barcode),
                    'fields' => $this->pickFields($productData, $fields),
                    'cached' => $call['cached'],
                ];

                break;
            } catch (ExternalApiException $e) {
                $error = $e->toArray();
                $error['operation'] = 'barcode_lookup';
                $error['provider_name'] = $name;
                $error['attempts'] = $e->attempts;
                $apiErrors[] = $error;

                $attempt['status'] = 'error';
                $attempt['http_status'] = $e->httpStatus;
                $attempt['message'] = $e->getMessage();
                $attempt['error_type'] = $e->type;
                $attempt['attempts'] = $e->attempts;
                $attempt['retry_after'] = $e->retryAfter;
                $attempts[] = $attempt;
            }
        }

        return [
            'match' => $match,
            'attempts' => $attempts,
            'api_errors' => $apiErrors,
        ];
    }

    /**
     * Keep only requested scalar product fields (normalized to strings/null).
     */
    private function pickFields(array $productData, array $fields): array
    {
        $result = [];

        foreach ($fields as $field) {
            if (! array_key_exists($field, $productData)) {
                continue;
            }

            $value = $productData[$field];

            if ($value === null) {
                $result[$field] = null;
            } elseif (is_scalar($value)) {
                $string = trim((string) $value);
                $result[$field] = $string === '' ? null : $string;
            }
        }

        return $result;
    }
}
