<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Search\BarcodeValidator;
use App\Services\Search\ProductSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class SearchController extends Controller
{
    public function __construct(
        private readonly ProductSearchService $search,
        private readonly BarcodeValidator $barcodeValidator,
    ) {}

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => ['nullable', 'string', 'max:64', 'regex:/^[0-9\s\-]+$/'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'size' => ['nullable', 'string', 'max:100'],
            'shade' => ['nullable', 'string', 'max:100'],
        ], [
            'barcode.regex' => 'الباركود لازم يكون أرقام فقط (ممكن مسافات أو شرطات).',
        ]);

        $barcode = $this->barcodeValidator->normalize($validated['barcode'] ?? null);

        if ($barcode !== null && ! $this->barcodeValidator->isValid($barcode)) {
            throw ValidationException::withMessages([
                'barcode' => ['الباركود غير صحيح: رقم التحقق (check digit) غلط أو الطول غير مدعوم (EAN-8 / UPC-A / EAN-13 / GTIN-14).'],
            ]);
        }

        $nameEn = trim((string) ($validated['name_en'] ?? ''));
        $nameAr = trim((string) ($validated['name_ar'] ?? ''));

        if ($barcode === null && $nameEn === '' && $nameAr === '') {
            throw ValidationException::withMessages([
                'name_en' => ['أدخل باركود صحيح أو اسم المنتج بالإنجليزي أو العربي.'],
            ]);
        }

        $input = [
            'barcode' => $barcode,
            'name_en' => $nameEn !== '' ? $nameEn : null,
            'name_ar' => $nameAr !== '' ? $nameAr : null,
            'brand' => isset($validated['brand']) ? trim((string) $validated['brand']) : null,
            'size' => isset($validated['size']) ? trim((string) $validated['size']) : null,
            'shade' => isset($validated['shade']) ? trim((string) $validated['shade']) : null,
        ];

        // Optional idempotency: retries with the same Idempotency-Key and the
        // same input return the stored response without creating a new product
        // or calling the external APIs again.
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        $cacheKey = null;
        if ($idempotencyKey !== '') {
            $cacheKey = 'search:idempotency:'.hash('sha256', $idempotencyKey.'|'.json_encode($input));
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return response()->json($cached);
            }
        }

        $result = $this->search->search($input);

        $product = $result['product'];
        unset($result['product']);

        $payload = $result + [
            'product' => [
                'id' => $product->id,
                'status' => $product->status,
                'barcode' => $product->barcode,
                'name_en' => $product->name_en,
                'name_ar' => $product->name_ar,
                'brand' => $product->brand,
                'size' => $product->size,
                'variant' => $product->variant,
                'reference_image_url' => $product->reference_image_url,
                'confidence' => $product->confidence,
                'match_reason' => $product->match_reason,
                'needs_review_reason' => $product->needs_review_reason,
                'error_message' => $product->error_message,
                'is_api_error' => $product->is_api_error,
                'processed_at' => $product->processed_at?->toIso8601String(),
            ],
        ];

        if ($cacheKey !== null) {
            Cache::put($cacheKey, $payload, now()->addDay());
        }

        return response()->json($payload);
    }
}
