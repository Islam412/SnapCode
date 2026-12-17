<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ExternalApiException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Ai\ProductTextGenerator;
use App\Services\Ai\ProductVisionVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ProductAiController extends Controller
{
    public function verifyImages(Request $request, Product $product, ProductVisionVerifier $verifier): JsonResponse
    {
        $validated = $request->validate([
            'reference_image_url' => ['nullable', 'string', 'max:2048', 'url:http,https'],
        ], [
            'reference_image_url.url' => 'رابط الصورة المرجعية لازم يبدأ بـ http:// أو https:// ويكون رابط صحيح.',
        ]);

        $referenceUrl = trim((string) ($validated['reference_image_url'] ?? ''));
        if ($referenceUrl !== '' && $referenceUrl !== (string) $product->reference_image_url) {
            $product->reference_image_url = $referenceUrl;
            $product->save();
        }

        try {
            $result = $verifier->verify($product);
        } catch (ExternalApiException $e) {
            return $this->aiError($e, 'vision_verify', $product);
        }

        return response()->json([
            'product' => $this->productPayload($result['product']),
            'images' => $result['images'],
            'summary' => $result['summary'],
        ]);
    }

    public function generateText(Product $product, ProductTextGenerator $generator): JsonResponse
    {
        try {
            $result = $generator->generate($product);
        } catch (ExternalApiException $e) {
            return $this->aiError($e, 'text_generate', $product);
        }

        return response()->json([
            'product' => $this->productPayload($result['product']),
            'text' => $result['text'],
            'sources' => $result['sources'],
            'summary' => $result['summary'],
        ]);
    }

    private function aiError(ExternalApiException $e, string $operation, Product $product): JsonResponse
    {
        Log::warning('Product AI request failed', [
            'product_id' => $product->id,
            'operation' => $operation,
            'provider' => $e->provider,
            'type' => $e->type,
            'http_status' => $e->httpStatus,
            'message' => $e->getMessage(),
        ]);

        $status = match ($e->type) {
            ExternalApiException::TYPE_MISSING_KEY,
            ExternalApiException::TYPE_UNAUTHORIZED => 422,
            ExternalApiException::TYPE_LOCAL_RATE_LIMIT,
            ExternalApiException::TYPE_RATE_LIMITED => 429,
            default => 502,
        };

        $message = match ($e->type) {
            ExternalApiException::TYPE_MISSING_KEY => $e->getMessage(),
            ExternalApiException::TYPE_UNAUTHORIZED => 'مفتاح Gemini API مرفوض. راجع المفتاح في صفحة الإعدادات.',
            ExternalApiException::TYPE_LOCAL_RATE_LIMIT => 'تم تجاوز الحد المحلي لاستدعاءات Gemini. استنى شوية وجرّب تاني.',
            ExternalApiException::TYPE_RATE_LIMITED => 'Gemini رفض الطلب بسبب تجاوز حد الاستخدام. استنى شوية وجرّب تاني.',
            ExternalApiException::TYPE_TIMEOUT => 'انتهت مهلة الاتصال بـ Gemini. جرّب تاني.',
            ExternalApiException::TYPE_NETWORK_ERROR => 'مشكلة شبكة أثناء الاتصال بـ Gemini. جرّب تاني.',
            ExternalApiException::TYPE_INVALID_RESPONSE => 'رد Gemini غير صالح أو مش JSON متوقع. جرّب تاني.',
            default => 'حصل خطأ من Gemini: '.$e->getMessage(),
        };

        return response()->json([
            'message' => $message,
            'error' => $e->toArray(),
        ], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function productPayload(Product $product): array
    {
        return [
            'id' => $product->id,
            'status' => $product->status,
            'barcode' => $product->barcode,
            'name_en' => $product->name_en,
            'name_ar' => $product->name_ar,
            'brand' => $product->brand,
            'line' => $product->line,
            'size' => $product->size,
            'variant' => $product->variant,
            'description_en' => $product->description_en,
            'description_ar' => $product->description_ar,
            'short_description_en' => $product->short_description_en,
            'short_description_ar' => $product->short_description_ar,
            'reference_image_url' => $product->reference_image_url,
            'confidence' => $product->confidence,
            'match_reason' => $product->match_reason,
            'needs_review_reason' => $product->needs_review_reason,
            'text_sources' => $product->text_sources,
            'text_generated_at' => $product->text_generated_at?->toIso8601String(),
            'processed_at' => $product->processed_at?->toIso8601String(),
        ];
    }
}
