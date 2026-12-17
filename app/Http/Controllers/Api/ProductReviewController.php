<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Review\ProductReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductReviewController extends Controller
{
    public function __construct(private readonly ProductReviewService $review) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:all,pending,processing,needs_review,not_found,failed,approved'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->review->list($validated));
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json($this->review->detail($product));
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'name_ar' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'short_description_en' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'short_description_ar' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reference_image_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url:http,https'],
        ], [
            'reference_image_url.url' => 'رابط الصورة المرجعية لازم يبدأ بـ http:// أو https:// ويكون رابط صحيح.',
        ]);

        $product = $this->review->update($product, $validated);

        return response()->json($this->review->detail($product) + [
            'message' => 'تم حفظ التعديلات.',
        ]);
    }

    public function approve(Product $product): JsonResponse
    {
        $result = $this->review->approve($product);

        return response()->json($this->review->detail($result['product']) + [
            'message' => 'تم اعتماد المنتج.',
            'warnings' => $result['warnings'],
        ]);
    }

    public function unapprove(Product $product): JsonResponse
    {
        $product = $this->review->unapprove($product);

        return response()->json($this->review->detail($product) + [
            'message' => 'تم إلغاء اعتماد المنتج ورجّعه للمراجعة.',
        ]);
    }
}
