<?php

namespace App\Services\Ai;

use App\Exceptions\ExternalApiException;
use App\Models\Product;
use App\Services\Http\ExternalHttpClient;
use App\Services\Search\ProviderCaller;
use App\Services\SettingsService;

class GeminiClient
{
    public function __construct(
        private readonly ExternalHttpClient $http,
        private readonly ProviderCaller $caller,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Call Gemini generateContent and decode its structured JSON response.
     *
     * The request uses responseMimeType=application/json plus a responseSchema
     * so the model must return JSON matching the schema. Responses are cached
     * (like search results) so reruns on the same product cost nothing.
     *
     * @param  array<int, array<string, mixed>>  $parts  Gemini content parts (text / inline_data).
     * @param  array<string, mixed>  $schema  OpenAPI-subset response schema.
     * @return array{data: array<string, mixed>, cached: bool, cost_usd: float, model: string}
     *
     * @throws ExternalApiException
     */
    public function generateJson(
        string $operation,
        string $cacheQuery,
        array $parts,
        array $schema,
        ?Product $product = null,
        ?int $maxOutputTokens = null,
    ): array {
        $apiKey = trim((string) config('snapcode.gemini.api_key', ''));

        if ($apiKey === '') {
            throw new ExternalApiException(
                'مفتاح Gemini API غير مضبوط. أضفه من صفحة الإعدادات (Settings) ثم أعد المحاولة.',
                'gemini',
                ExternalApiException::TYPE_MISSING_KEY
            );
        }

        $model = $this->model();
        $baseUrl = rtrim(
            (string) config('snapcode.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'),
            '/'
        );
        $url = sprintf('%s/models/%s:generateContent', $baseUrl, rawurlencode($model));
        $timeout = max(5, (int) config('snapcode.gemini.timeout', 60));

        $payload = [
            'contents' => [
                ['role' => 'user', 'parts' => array_values($parts)],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema,
                'temperature' => (float) config('snapcode.gemini.temperature', 0.1),
                'maxOutputTokens' => max(
                    128,
                    $maxOutputTokens ?? (int) config('snapcode.gemini.max_output_tokens', 1500)
                ),
            ],
        ];

        $call = $this->caller->call(
            'gemini',
            $operation,
            $cacheQuery,
            ['model' => $model],
            function () use ($url, $payload, $apiKey, $timeout): array {
                $response = $this->http->postJson(
                    $url,
                    $payload,
                    ['x-goog-api-key' => $apiKey],
                    'gemini',
                    $timeout
                );

                if ($response->status !== 200) {
                    throw new ExternalApiException(
                        sprintf('Gemini returned HTTP %d.', $response->status),
                        'gemini',
                        ExternalApiException::TYPE_HTTP_ERROR,
                        $response->status
                    );
                }

                $text = $this->extractText($response->json);
                if ($text === null) {
                    throw new ExternalApiException(
                        'Gemini returned no text content (it may have been blocked or truncated).',
                        'gemini',
                        ExternalApiException::TYPE_INVALID_RESPONSE,
                        $response->status
                    );
                }

                $decoded = json_decode($text, true);
                if (! is_array($decoded)) {
                    throw new ExternalApiException(
                        'Gemini returned invalid JSON.',
                        'gemini',
                        ExternalApiException::TYPE_INVALID_RESPONSE,
                        $response->status
                    );
                }

                return [
                    'data' => $decoded,
                    'cost_usd' => (float) config('snapcode.gemini.cost_per_call_usd', 0.002),
                    'http_status' => $response->status,
                    'request_count' => 1,
                ];
            },
            $product
        );

        return $call + ['model' => $model];
    }

    /**
     * Resolve the model name from settings (falling back to config) and strip
     * the optional "models/" prefix.
     */
    public function model(): string
    {
        $model = trim((string) $this->settings->get(
            'gemini_model',
            (string) config('snapcode.gemini.model', 'gemini-3.8-flash')
        ));
        $model = preg_replace('#^models/#i', '', $model) ?? $model;

        return $model !== '' ? $model : 'gemini-3.8-flash';
    }

    /**
     * Extract and concatenate the text parts from a generateContent response.
     */
    private function extractText(mixed $json): ?string
    {
        if (! is_array($json)) {
            return null;
        }

        $candidate = $json['candidates'][0] ?? null;
        if (! is_array($candidate)) {
            return null;
        }

        $parts = $candidate['content']['parts'] ?? null;
        if (! is_array($parts)) {
            return null;
        }

        $text = '';
        foreach ($parts as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }

        $text = trim($text);

        return $text === '' ? null : $text;
    }
}
