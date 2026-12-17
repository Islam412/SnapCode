<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Images\ProductImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function setMain(Product $product, ProductImage $image): JsonResponse
    {
        $this->ensureBelongsToProduct($product, $image);

        $this->images->setMain($product, $image);

        return response()->json($this->imagesResponse($product));
    }

    public function reorder(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'image_ids' => ['required', 'array', 'min:1'],
            'image_ids.*' => ['integer', 'distinct'],
        ], [
            'image_ids.required' => 'ابعت ترتيب الصور (image_ids).',
            'image_ids.min' => 'ابعت صورة واحدة على الأقل.',
            'image_ids.*.distinct' => 'ترتيب الصور فيه تكرار.',
            'image_ids.*.integer' => 'أرقام الصور لازم تكون أرقام صحيحة.',
        ]);

        $this->images->reorder($product, $validated['image_ids']);

        return response()->json($this->imagesResponse($product));
    }

    public function destroy(Product $product, ProductImage $image): JsonResponse
    {
        $this->ensureBelongsToProduct($product, $image);

        $this->images->deleteImage($product, $image);

        return response()->json($this->imagesResponse($product));
    }

    public function upload(Request $request, Product $product): JsonResponse
    {
        $maxKb = (int) floor(max(1, (int) config('snapcode.images.max_bytes', 15 * 1024 * 1024)) / 1024);

        $validated = $request->validate([
            'image' => ['required', 'file', 'image', 'mimetypes:image/jpeg,image/png,image/webp,image/gif', 'max:'.$maxKb],
        ], [
            'image.required' => 'اختر صورة أولًا.',
            'image.file' => 'الملف مش مرفوع صح. جرّب تاني.',
            'image.image' => 'الملف لازم يكون صورة.',
            'image.mimetypes' => 'الصيغة المدعومة: JPG / PNG / WEBP / GIF.',
            'image.max' => sprintf('حجم الصورة أكبر من الحد المسموح (%d ميجابايت).', (int) floor($maxKb / 1024)),
        ]);

        $image = $this->images->addManualImage($product, $validated['image']);

        return response()->json([
            'product' => $this->productPayload($product->fresh()),
            'image' => $image,
            'images' => $this->images->presentImages($product),
            'message' => 'تم رفع الصورة ومعالجتها واختيارها كصورة رئيسية.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function imagesResponse(Product $product): array
    {
        return [
            'product' => $this->productPayload($product->fresh()),
            'images' => $this->images->presentImages($product),
        ];
    }

    private function ensureBelongsToProduct(Product $product, ProductImage $image): void
    {
        if ((int) $image->product_id !== (int) $product->id) {
            abort(404);
        }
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
