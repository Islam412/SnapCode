<?php

namespace App\Services\Ai;

use App\Exceptions\ExternalApiException;
use App\Models\Product;
use App\Models\ProductSource;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ProductTextGenerator
{
    private const PROMPT_VERSION = 'text-v1';

    private const MAX_TEXT_CHARS = 4000;

    private const MAX_SHORT_CHARS = 600;

    private const TEXT_FIELDS = [
        'name_en',
        'name_ar',
        'description_en',
        'description_ar',
        'short_description_en',
        'short_description_ar',
    ];

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Generate the commercial name and descriptions (Arabic + English) from
     * the product facts and saved sources only. Never invents ingredients or
     * medical claims; empty fields never overwrite existing data.
     *
     * @return array{product: Product, text: array<string, string|null>, sources: array<int, array<string, mixed>>, summary: array<string, mixed>}
     *
     * @throws ValidationException|ExternalApiException
     */
    public function generate(Product $product): array
    {
        $maxSources = max(1, (int) config('snapcode.text.max_sources', 12));
        $maxSourceChars = max(120, (int) config('snapcode.text.max_source_chars', 600));

        $sources = $product->sources()
            ->orderBy('id')
            ->limit($maxSources)
            ->get();

        $facts = $this->facts($product);

        if ($sources->isEmpty() && ! $this->hasUsableFacts($facts)) {
            throw ValidationException::withMessages([
                'product' => ['مفيش بيانات أو مصادر كفاية لتوليد النصوص. اعمل بحث للمنتج الأول.'],
            ]);
        }

        $parts = [[
            'text' => $this->buildPrompt($facts, $sources, $maxSourceChars),
        ]];

        $cacheQuery = $this->cacheQuery($product, $facts, $sources, $maxSourceChars);

        $call = $this->gemini->generateJson(
            'product_text',
            $cacheQuery,
            $parts,
            $this->responseSchema(),
            $product,
            max(1200, (int) config('snapcode.gemini.max_output_tokens', 3000))
        );

        $data = $call['data'];
        $text = [];
        foreach (self::TEXT_FIELDS as $field) {
            $raw = $data[$field] ?? '';
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            $limit = str_starts_with($field, 'name_') ? 255 : (str_starts_with($field, 'short_') ? self::MAX_SHORT_CHARS : self::MAX_TEXT_CHARS);
            $text[$field] = $value === '' ? null : mb_substr($value, 0, $limit);
        }

        $providedUrls = $sources->pluck('url')->filter()->values()->all();
        $usedUrls = is_array($data['source_urls'] ?? null) ? $data['source_urls'] : [];
        $usedUrls = array_values(array_intersect(
            $providedUrls,
            array_values(array_unique(array_filter(array_map(
                fn ($url) => is_string($url) ? trim($url) : '',
                $usedUrls
            ))))
        ));

        $updatedFields = [];
        foreach (self::TEXT_FIELDS as $field) {
            if ($text[$field] !== null && $text[$field] !== '') {
                $product->{$field} = $text[$field];
                $updatedFields[] = $field;
            }
        }

        if ($updatedFields === []) {
            Log::warning('Product text generation returned an empty result', [
                'product_id' => $product->id,
                'model' => $call['model'],
            ]);

            throw ValidationException::withMessages([
                'text' => ['الموديل رجّع ناتج فاضي، فمتغيرش أي بيانات. جرّب تاني أو راجع المصادر.'],
            ]);
        }

        // Record which saved sources the text is based on (all provided when the
        // model did not return a subset).
        $usedUrls = $usedUrls !== [] ? $usedUrls : $providedUrls;

        $product->text_sources = $usedUrls;
        $product->text_generated_at = now();

        $missingNames = [];
        foreach (['name_en', 'name_ar'] as $field) {
            if ($text[$field] === null) {
                $missingNames[] = $field;
            }
        }

        if ($missingNames !== []) {
            $note = sprintf('Text generation: missing %s.', implode(', ', $missingNames));
            $existing = trim((string) $product->needs_review_reason);
            $product->needs_review_reason = mb_substr(
                $existing !== '' && ! str_contains($existing, $note) ? $existing.' '.$note : ($existing !== '' ? $existing : $note),
                0,
                255
            );
        }

        $product->status = Product::STATUS_NEEDS_REVIEW;
        $product->save();

        $usedSources = $sources
            ->filter(fn (ProductSource $source) => in_array($source->url, $usedUrls, true))
            ->map(fn (ProductSource $source) => [
                'id' => $source->id,
                'url' => $source->url,
                'title' => $source->title,
                'provider' => $source->provider,
                'source_type' => $source->source_type,
            ])
            ->values()
            ->all();

        Log::info('Product text generated', [
            'product_id' => $product->id,
            'model' => $call['model'],
            'updated_fields' => $updatedFields,
            'sources' => count($usedUrls),
            'cached' => $call['cached'],
        ]);

        return [
            'product' => $product->fresh(),
            'text' => $text,
            'sources' => $usedSources,
            'summary' => [
                'model' => $call['model'],
                'cached' => $call['cached'],
                'cost_usd' => $call['cost_usd'],
                'updated_fields' => $updatedFields,
                'missing_fields' => array_values(array_filter(
                    self::TEXT_FIELDS,
                    fn (string $field) => $text[$field] === null
                )),
                'complete' => $missingNames === [],
                'sources_provided' => count($providedUrls),
                'sources_used' => count($usedUrls),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function facts(Product $product): array
    {
        $facts = [
            'Brand' => $product->brand,
            'Line' => $product->line,
            'Variant / shade' => $product->variant,
            'Size' => $product->size,
            'Barcode' => $product->barcode,
            'Current English name' => $product->name_en,
            'Current Arabic name' => $product->name_ar,
            'Sheet description (English)' => $product->description_en,
            'Sheet description (Arabic)' => $product->description_ar,
            'Sheet short description (English)' => $product->short_description_en,
            'Sheet short description (Arabic)' => $product->short_description_ar,
        ];

        $original = is_array($product->original_data) ? $product->original_data : [];
        foreach ([
            'name_en',
            'name_ar',
            'description_en',
            'description_ar',
            'short_description_en',
            'short_description_ar',
            'quantity',
            'measurement_unit',
            'tags',
            'collectionname',
        ] as $key) {
            if (isset($original[$key]) && is_scalar($original[$key])) {
                $value = trim((string) $original[$key]);
                if ($value !== '') {
                    $facts['Sheet '.$key] = $value;
                }
            }
        }

        $result = [];
        foreach ($facts as $label => $value) {
            $value = is_string($value) ? trim($value) : '';
            if ($value !== '') {
                $result[$label] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $facts
     */
    private function hasUsableFacts(array $facts): bool
    {
        foreach (['Brand', 'Line', 'Variant / shade', 'Size', 'Current English name', 'Current Arabic name'] as $key) {
            if (isset($facts[$key]) && $facts[$key] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $facts
     * @param  \Illuminate\Support\Collection<int, ProductSource>  $sources
     */
    private function buildPrompt(array $facts, $sources, int $maxSourceChars): string
    {
        $factsText = $facts === []
            ? '(no product facts were provided)'
            : implode("\n", array_map(
                fn ($label, $value) => sprintf('- %s: %s', $label, $value),
                array_keys($facts),
                $facts
            ));

        $sourcesText = '(no sources were provided)';
        if ($sources->isNotEmpty()) {
            $lines = [];
            foreach ($sources as $position => $source) {
                $snippet = trim((string) ($source->snippet ?? ''));
                if ($snippet !== '') {
                    $snippet = mb_substr($snippet, 0, $maxSourceChars);
                }

                $lines[] = sprintf(
                    "[S%d] %s\nURL: %s\nSource: %s%s",
                    $position + 1,
                    trim((string) $source->title) !== '' ? $source->title : '(no title)',
                    $source->url,
                    $source->provider ?: 'web',
                    $snippet !== '' ? "\nSnippet: ".$snippet : ''
                );
            }
            $sourcesText = implode("\n\n", $lines);
        }

        return <<<PROMPT
You write e-commerce product copy for a catalog of cosmetics and personal care products sold in Egypt.

Product facts (from the sheet / previous lookup):
{$factsText}

Sources found on the web (the only allowed external facts):
{$sourcesText}

Produce JSON matching the schema:
1. "name_en" and "name_ar": a natural commercial product name built from Brand + Line + Product type + Variant + Size.
   - English name: natural English. Arabic name: natural Egyptian/Arabic store wording, not a literal word-for-word translation.
   - Include only attributes that are present in the facts or sources; never invent a size, shade, variant, or product type.
   - Ignore internal trailing codes in names (e.g. "223", "616", "% 15"), they are not sizes or barcodes.
2. "description_en" and "description_ar": factual descriptions based ONLY on the product facts and the snippets above.
   - Use only claims, ingredients, benefits, usage, and specifications stated in the facts or sources.
   - Do NOT invent ingredients, concentrations, certifications, medical claims, or results.
   - If the sources do not mention ingredients or benefits, write a factual description about what the product is (brand, line, type, variant, size) without adding claims.
3. "short_description_en" and "short_description_ar": one or two short factual sentences for listing cards.
4. If you cannot write a field confidently from the given facts/sources, return an empty string for that field.
5. "source_urls": the URLs of the provided sources you actually used, copied exactly from the source list. Do not include any other URL.
PROMPT;
    }

    /**
     * @param  array<string, string>  $facts
     * @param  \Illuminate\Support\Collection<int, ProductSource>  $sources
     */
    private function cacheQuery(Product $product, array $facts, $sources, int $maxSourceChars): string
    {
        // Generated text fields (and the live product name/description columns
        // they overwrite) are excluded so rerunning the same product hits cache.
        $unstableKeys = [
            'Current English name',
            'Current Arabic name',
            'Sheet description (English)',
            'Sheet description (Arabic)',
            'Sheet short description (English)',
            'Sheet short description (Arabic)',
        ];
        $stableFacts = array_diff_key($facts, array_flip($unstableKeys));

        $sourcePayload = $sources->map(fn (ProductSource $source) => [
            'url' => $source->url,
            'title' => $source->title,
            'snippet' => mb_substr((string) ($source->snippet ?? ''), 0, $maxSourceChars),
            'provider' => $source->provider,
            'source_type' => $source->source_type,
        ])->values()->all();

        return hash('sha256', json_encode([
            'version' => self::PROMPT_VERSION,
            'product_id' => $product->id,
            'facts' => $stableFacts,
            'sources' => $sourcePayload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'name_en' => [
                    'type' => 'STRING',
                    'description' => 'Natural English commercial product name, or empty string if unknown.',
                ],
                'name_ar' => [
                    'type' => 'STRING',
                    'description' => 'Natural Arabic commercial product name, or empty string if unknown.',
                ],
                'description_en' => [
                    'type' => 'STRING',
                    'description' => 'Factual English description based only on the facts and sources.',
                ],
                'description_ar' => [
                    'type' => 'STRING',
                    'description' => 'Factual Arabic description based only on the facts and sources.',
                ],
                'short_description_en' => [
                    'type' => 'STRING',
                    'description' => 'Short factual English card description.',
                ],
                'short_description_ar' => [
                    'type' => 'STRING',
                    'description' => 'Short factual Arabic card description.',
                ],
                'source_urls' => [
                    'type' => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                    'description' => 'Provided source URLs used for the text.',
                ],
            ],
            'required' => [
                'name_en',
                'name_ar',
                'description_en',
                'description_ar',
                'short_description_en',
                'short_description_ar',
                'source_urls',
            ],
        ];
    }
}
