<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Images\ProductImageService;
use Illuminate\Http\JsonResponse;

class ProductImageController extends Controller
{
    public function __construct(private readonly ProductImageService $images) {}

    public function show(Product $product): JsonResponse
    {
        return response()->json([
            'product' => $this->productPayload($product),
            'images' => $this->images->presentImages($product),
        ]);
    }

    public function process(Product $product): JsonResponse
    {
        if ($product->images()->count() === 0) {
            return response()->json([
                'message' => 'مفيش صور مرشحة للمنتج ده. اعمل بحث الأول عشان نجيب صور مرشحة.',
            ], 422);
        }

        $result = $this->images->process($product);

        return response()->json([
            'product' => $this->productPayload($result['product']),
            'summary' => $result['summary'],
            'images' => $result['images'],
        ]);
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
            'size' => $product->size,
            'variant' => $product->variant,
            'confidence' => $product->confidence,
            'match_reason' => $product->match_reason,
            'needs_review_reason' => $product->needs_review_reason,
            'error_message' => $product->error_message,
            'is_api_error' => $product->is_api_error,
            'processed_at' => $product->processed_at?->toIso8601String(),
        ];
    }
}
