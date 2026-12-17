<?php

namespace App\Services\Ai;

use App\Exceptions\ExternalApiException;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Images\ImageDownloadException;
use App\Services\Images\ProductImageService;
use App\Services\Images\SafeImageDownloader;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProductVisionVerifier
{
    private const PROMPT_VERSION = 'vision-v1';

    private const MAX_SEND_SIDE = 1024;

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly SafeImageDownloader $downloader,
        private readonly SettingsService $settings,
        private readonly ProductImageService $images,
    ) {}

    /**
     * Verify the product's kept images with the Gemini vision model.
     *
     * Compares each processed candidate image (and the sheet reference image
     * when available) against the product facts: same brand, line, variant /
     * colour and size. Each image gets {is_match, confidence, reason}; the
     * product confidence is the best candidate confidence. Images or products
     * below the configured threshold are flagged for review.
     *
     * @return array{product: Product, images: array<int, array<string, mixed>>, summary: array<string, mixed>}
     *
     * @throws ValidationException|ExternalApiException
     */
    public function verify(Product $product): array
    {
        $threshold = (float) $this->settings->get('vision_match_threshold', config('snapcode.vision.match_threshold', 0.85));
        $threshold = max(0.0, min(1.0, $threshold));
        $maxImages = max(1, (int) config('snapcode.vision.max_images', 5));

        $candidates = $product->images()
            ->where('status', ProductImage::STATUS_PROCESSED)
            ->orderBy('position')
            ->orderBy('id')
            ->limit($maxImages)
            ->get();

        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages([
                'images' => ['مفيش صور جاهزة للتحقق. اعمل معالجة الصور الأول.'],
            ]);
        }

        $diskName = (string) $this->settings->get('image_disk', config('snapcode.images.disk', 'public'));
        $disk = Storage::disk($diskName);
        $reference = $this->loadReferenceImage($product);

        $parts = [[
            'text' => $this->buildPrompt($product, $candidates->count(), $reference !== null),
        ]];

        if ($reference !== null) {
            $parts[] = ['text' => 'Reference image (exact catalog product):'];
            $parts[] = $this->inlineImage($reference);
        }

        $prepared = [];
        foreach ($candidates as $position => $image) {
            $bytes = $image->processed_path ? $disk->get($image->processed_path) : null;
            if (! is_string($bytes) || $bytes === '') {
                continue;
            }

            $jpeg = $this->normalizeToJpeg($bytes, self::MAX_SEND_SIDE, 85);
            if ($jpeg === null) {
                continue;
            }

            $index = $position + 1;
            $prepared[$index] = $image;
            $parts[] = ['text' => sprintf('Candidate image %d:', $index)];
            $parts[] = ['inline_data' => ['mime_type' => 'image/jpeg', 'data' => base64_encode($jpeg)]];
        }

        if ($prepared === []) {
            throw ValidationException::withMessages([
                'images' => ['ملفات الصور الجاهزة مش موجودة على القرص. أعد معالجة الصور.'],
            ]);
        }

        $cacheQuery = $this->cacheQuery($product, $prepared, $reference !== null);

        $call = $this->gemini->generateJson(
            'vision_match',
            $cacheQuery,
            $parts,
            $this->responseSchema(),
            $product,
            max(512, (int) config('snapcode.gemini.max_output_tokens', 1500))
        );

        $results = $this->parseResults($call['data'], array_keys($prepared));

        $matchedCount = 0;
        $flaggedCount = 0;
        $best = null;
        $summaryResults = [];

        foreach ($prepared as $index => $image) {
            $result = $results[$index] ?? null;

            if ($result === null) {
                $result = [
                    'is_match' => false,
                    'confidence' => 0.0,
                    'reason' => 'No vision result was returned for this image.',
                ];
            }

            $confidence = round(max(0.0, min(1.0, (float) $result['confidence'])), 3);
            $isMatch = (bool) $result['is_match'];
            $reason = trim((string) $result['reason']);
            if ($reason === '') {
                $reason = $isMatch ? 'Matches the product.' : 'Does not match the product.';
            }

            $flagged = ! $isMatch || $confidence < $threshold;
            if ($flagged) {
                $flaggedCount++;
            } else {
                $matchedCount++;
            }

            $image->match_confidence = $confidence;
            $image->match_reason = mb_substr($reason, 0, 1000);
            $hasCutoutNote = trim((string) $image->review_note) !== '';
            $image->needs_review = $hasCutoutNote || $flagged;
            $image->save();

            $candidate = [
                'image_id' => $image->id,
                'index' => $index,
                'is_match' => $isMatch,
                'confidence' => $confidence,
                'reason' => $reason,
                'flagged' => $flagged,
                'flagged_by_vision' => $flagged,
                'position' => $image->position,
            ];
            $summaryResults[] = $candidate;

            // Prefer confident matches; otherwise keep the highest confidence.
            $rank = [$isMatch && ! $flagged ? 1 : 0, $confidence];
            if ($best === null || $rank > $best['rank']) {
                $best = ['rank' => $rank, 'result' => $candidate];
            }
        }

        $productConfidence = $best !== null ? (float) $best['result']['confidence'] : 0.0;
        $productMatched = $matchedCount > 0;
        $bestReason = $best !== null ? (string) $best['result']['reason'] : 'No image was verified.';

        $product->confidence = $productConfidence;
        $product->match_reason = sprintf(
            'Vision (%s): %s',
            $call['model'],
            $bestReason
        );

        $baseReason = preg_replace('/\s*Vision check:.*$/s', '', (string) $product->needs_review_reason) ?? '';
        $baseReason = trim($baseReason);

        if ($productMatched) {
            $product->needs_review_reason = $baseReason !== '' ? mb_substr($baseReason, 0, 255) : null;
        } else {
            $bestIsMatch = (bool) ($best['result']['is_match'] ?? false);
            $visionReason = $bestIsMatch
                ? sprintf(
                    'Vision check: low confidence %.2f < threshold %.2f (%s).',
                    $productConfidence,
                    $threshold,
                    $bestReason
                )
                : sprintf(
                    'Vision check: no matching image (%s; best confidence %.2f, threshold %.2f).',
                    $bestReason,
                    $productConfidence,
                    $threshold
                );
            $product->needs_review_reason = mb_substr(
                $baseReason !== '' ? $baseReason.' '.$visionReason : $visionReason,
                0,
                255
            );
        }

        if (! in_array($product->status, [Product::STATUS_NOT_FOUND, Product::STATUS_FAILED], true)) {
            $product->status = Product::STATUS_NEEDS_REVIEW;
        }

        $product->save();

        Log::info('Product images verified with vision', [
            'product_id' => $product->id,
            'model' => $call['model'],
            'checked' => count($summaryResults),
            'matched' => $matchedCount,
            'flagged' => $flaggedCount,
            'confidence' => $productConfidence,
            'threshold' => $threshold,
            'reference_used' => $reference !== null,
            'cached' => $call['cached'],
        ]);

        return [
            'product' => $product->fresh(),
            'images' => $this->images->presentImages($product),
            'summary' => [
                'checked' => count($summaryResults),
                'matched' => $matchedCount,
                'flagged' => $flaggedCount,
                'reference_used' => $reference !== null,
                'confidence' => $productConfidence,
                'threshold' => $threshold,
                'model' => $call['model'],
                'cached' => $call['cached'],
                'cost_usd' => $call['cost_usd'],
                'results' => $summaryResults,
            ],
        ];
    }

    private function buildPrompt(Product $product, int $candidateCount, bool $hasReference): string
    {
        $facts = array_filter([
            'Brand' => $product->brand,
            'Product line' => $product->line,
            'Variant / shade' => $product->variant,
            'Size' => $product->size,
            'Name (English)' => $product->name_en,
            'Name (Arabic)' => $product->name_ar,
            'Barcode' => $product->barcode,
        ], fn ($value) => is_string($value) && trim($value) !== '');

        $factsText = $facts === []
            ? '(no extra facts were provided)'
            : implode("\n", array_map(
                fn ($key, $value) => sprintf('- %s: %s', $key, trim((string) $value)),
                array_keys($facts),
                $facts
            ));

        $referenceNote = $hasReference
            ? 'Image 1 is the reference image of the exact product from the store catalog. '
                .sprintf('Images 2 to %d are candidate images.', $candidateCount + 1)
            : sprintf('Images 1 to %d are candidate images.', $candidateCount);

        return <<<PROMPT
You are verifying product images for an e-commerce catalog of cosmetics and personal care products sold in Egypt.

Product facts:
{$factsText}

{$referenceNote}

For EACH candidate image, decide whether it shows the SAME product as the facts (and the reference image when present):
- same brand
- same product line / type
- same variant / colour / shade
- same size / quantity

Reject images that show a different brand, line, shade, size, packaging variant, or that are not a product photo (banners, collages, people only, logos).
Be conservative: if you are not sure, set is_match to false and lower the confidence.

Return JSON matching the provided schema. For each candidate, "index" is its 1-based candidate number exactly as labelled above, "confidence" is between 0 and 1, and "reason" is a short factual explanation in English.
PROMPT;
    }

    /**
     * @param  array<int, ProductImage>  $prepared
     */
    private function cacheQuery(Product $product, array $prepared, bool $referenceUsed): string
    {
        $images = [];
        foreach ($prepared as $index => $image) {
            $images[] = [
                'index' => $index,
                'id' => $image->id,
                'phash' => $image->phash,
                'path' => $image->processed_path,
            ];
        }

        return hash('sha256', json_encode([
            'version' => self::PROMPT_VERSION,
            'product_id' => $product->id,
            'brand' => $product->brand,
            'line' => $product->line,
            'variant' => $product->variant,
            'size' => $product->size,
            'name_en' => $product->name_en,
            'name_ar' => $product->name_ar,
            'barcode' => $product->barcode,
            'reference_url' => $product->reference_image_url,
            'reference_used' => $referenceUsed,
            'images' => $images,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    /**
     * @param  array<int, int>  $expectedIndexes
     * @return array<int, array{is_match: bool, confidence: float, reason: string}>
     */
    private function parseResults(array $data, array $expectedIndexes): array
    {
        $raw = $data['images'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $results = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $index = (int) ($item['index'] ?? 0);
            if (! in_array($index, $expectedIndexes, true) || isset($results[$index])) {
                continue;
            }

            if (! isset($item['is_match'], $item['confidence'])) {
                continue;
            }

            $results[$index] = [
                'is_match' => filter_var($item['is_match'], FILTER_VALIDATE_BOOLEAN),
                'confidence' => is_numeric($item['confidence']) ? (float) $item['confidence'] : 0.0,
                'reason' => is_scalar($item['reason'] ?? null) ? (string) ($item['reason'] ?? '') : '',
            ];
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'images' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'index' => [
                                'type' => 'INTEGER',
                                'description' => '1-based candidate image number.',
                            ],
                            'is_match' => [
                                'type' => 'BOOLEAN',
                                'description' => 'True only if the candidate shows the same product.',
                            ],
                            'confidence' => [
                                'type' => 'NUMBER',
                                'description' => 'Match confidence between 0 and 1.',
                                'minimum' => 0,
                                'maximum' => 1,
                            ],
                            'reason' => [
                                'type' => 'STRING',
                                'description' => 'Short factual reason for the decision.',
                            ],
                        ],
                        'required' => ['index', 'is_match', 'confidence', 'reason'],
                    ],
                ],
            ],
            'required' => ['images'],
        ];
    }

    /**
     * Fetch and normalize the catalog reference image (MainImageLink) when set.
     *
     * @return array{mime_type: string, data: string}|null
     */
    private function loadReferenceImage(Product $product): ?array
    {
        $url = trim((string) $product->reference_image_url);
        if ($url === '') {
            return null;
        }

        try {
            $download = $this->downloader->download($url);
        } catch (ImageDownloadException $e) {
            Log::warning('Reference image could not be downloaded', [
                'product_id' => $product->id,
                'url' => $url,
                'reason' => $e->reason,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $maxBytes = max(1024, (int) config('snapcode.gemini.max_reference_bytes', 10 * 1024 * 1024));
        if (strlen($download->bytes) > $maxBytes) {
            Log::warning('Reference image is too large for vision input', [
                'product_id' => $product->id,
                'url' => $url,
                'bytes' => strlen($download->bytes),
                'max_bytes' => $maxBytes,
            ]);

            return null;
        }

        $jpeg = $this->normalizeToJpeg($download->bytes, self::MAX_SEND_SIDE, 85);
        if ($jpeg === null) {
            Log::warning('Reference image could not be decoded', [
                'product_id' => $product->id,
                'url' => $url,
            ]);

            return null;
        }

        return ['mime_type' => 'image/jpeg', 'data' => base64_encode($jpeg)];
    }

    /**
     * @param  array{mime_type: string, data: string}  $image
     * @return array<string, mixed>
     */
    private function inlineImage(array $image): array
    {
        return [
            'inline_data' => [
                'mime_type' => $image['mime_type'],
                'data' => $image['data'],
            ],
        ];
    }

    /**
     * Decode any GD-supported image and re-encode it as JPEG (white background,
     * longest side capped) so Gemini gets a predictable format and token size.
     */
    private function normalizeToJpeg(string $bytes, int $maxSide, int $quality): ?string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1.0, $maxSide / max(1, max($width, $height)));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $newWidth - 1, $newHeight - 1, $white);
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($source);

        ob_start();
        imagejpeg($canvas, null, max(1, min(100, $quality)));
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);

        return $jpeg !== '' ? $jpeg : null;
    }
}
