<?php

namespace App\Services\Review;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSource;
use App\Services\Images\ProductImageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductReviewService
{
    public const PER_PAGE_DEFAULT = 20;

    public const PER_PAGE_MAX = 100;

    private const TEXT_FIELDS = [
        'name_en',
        'name_ar',
        'description_en',
        'description_ar',
        'short_description_en',
        'short_description_ar',
    ];

    public function __construct(private readonly ProductImageService $images) {}

    /**
     * Paginated review list with per-status counts (counts respect the search
     * term but ignore the selected status so the tabs stay useful).
     *
     * @param  array{status?: string|null, q?: string|null, page?: int|null, per_page?: int|null}  $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>, counts: array<string, int>}
     */
    public function list(array $filters): array
    {
        $query = Product::query();
        $this->applySearch($query, (string) ($filters['q'] ?? ''));

        $counts = (clone $query)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();

        $status = (string) ($filters['status'] ?? 'all');
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $perPage = (int) ($filters['per_page'] ?? self::PER_PAGE_DEFAULT);
        $perPage = max(1, min(self::PER_PAGE_MAX, $perPage));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $total = (clone $query)->count();

        $products = $query
            ->with(['images' => fn ($relation) => $relation->orderBy('position')->orderBy('id')])
            ->orderByRaw("CASE status
                WHEN 'needs_review' THEN 0
                WHEN 'processing' THEN 1
                WHEN 'pending' THEN 2
                WHEN 'failed' THEN 3
                WHEN 'not_found' THEN 4
                WHEN 'approved' THEN 5
                ELSE 6 END")
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'data' => $products->map(fn (Product $product) => $this->listPayload($product))->all(),
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $total === 0 ? null : (($page - 1) * $perPage) + 1,
                'to' => min($total, $page * $perPage),
            ],
            'counts' => $counts + ['all' => array_sum($counts)],
        ];
    }

    /**
     * Full review payload for one product: current values, sheet values,
     * images, sources and approval readiness.
     *
     * @return array{product: array<string, mixed>, images: array<int, array<string, mixed>>, sources: array<int, array<string, mixed>>, review: array<string, mixed>}
     */
    public function detail(Product $product): array
    {
        $product->load(['images', 'sources']);

        $images = $this->images->presentImages($product);

        return [
            'product' => $this->productPayload($product),
            'images' => $images,
            'sources' => $product->sources
                ->sortByDesc('id')
                ->values()
                ->map(fn (ProductSource $source) => [
                    'id' => $source->id,
                    'url' => $source->url,
                    'title' => $source->title,
                    'provider' => $source->provider,
                    'source_type' => $source->source_type,
                    'snippet' => $source->snippet !== null ? mb_substr($source->snippet, 0, 400) : null,
                ])
                ->all(),
            'review' => $this->reviewState($product, $images),
        ];
    }

    /**
     * Update the editable product text fields (and the reference image URL).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Product $product, array $data): Product
    {
        foreach ([...self::TEXT_FIELDS, 'reference_image_url'] as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field];
            $value = is_string($value) ? trim($value) : $value;
            $product->{$field} = $value === '' ? null : $value;
        }

        $product->save();

        return $product->fresh();
    }

    /**
     * Approve the product for export. Both names are required; a main image is
     * picked automatically when processed images exist but none is selected.
     *
     * @return array{product: Product, warnings: array<int, string>}
     */
    public function approve(Product $product): array
    {
        $product->refresh();

        $errors = [];
        if (trim((string) $product->name_en) === '') {
            $errors['name_en'] = ['الاسم بالإنجليزي مطلوب قبل الاعتماد.'];
        }
        if (trim((string) $product->name_ar) === '') {
            $errors['name_ar'] = ['الاسم بالعربي مطلوب قبل الاعتماد.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $kept = $product->images()
            ->whereIn('status', [ProductImage::STATUS_PROCESSED, ProductImage::STATUS_VERIFIED])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        if ($kept->isNotEmpty() && ! $kept->contains(fn (ProductImage $image) => (bool) $image->is_main)) {
            $this->images->setMain($product, $kept->first());
        }

        $product->status = Product::STATUS_APPROVED;
        $product->save();

        $warnings = [];
        if ($kept->isEmpty()) {
            $warnings[] = 'مفيش صور جاهزة للمنتج — MainImageLink هيفضل زي ما هو في الشيت عند التصدير.';
        }
        if ($product->images()->where('needs_review', true)->count() > 0) {
            $warnings[] = 'فيه صور معلّمة للمراجعة — راجعها قبل التصدير لو محتاج.';
        }

        return ['product' => $product->fresh(), 'warnings' => $warnings];
    }

    public function unapprove(Product $product): Product
    {
        $product->status = Product::STATUS_NEEDS_REVIEW;
        $product->save();

        return $product->fresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $images
     * @return array<string, mixed>
     */
    private function reviewState(Product $product, array $images): array
    {
        $kept = collect($images)->whereIn('status', [
            ProductImage::STATUS_PROCESSED,
            ProductImage::STATUS_VERIFIED,
        ]);

        $flagged = $kept->where('needs_review', true)->count();

        $warnings = [];
        if ($kept->isEmpty()) {
            $warnings[] = 'مفيش صور جاهزة — تقدر ترفع صورة يدوي أو تعتمد النصوص فقط.';
        }
        if ($flagged > 0) {
            $warnings[] = sprintf('%d صورة معلّمة للمراجعة (قصّ/خلفية/منتج أبيض).', $flagged);
        }
        if (trim((string) $product->name_en) === '') {
            $warnings[] = 'الاسم بالإنجليزي فاضي.';
        }
        if (trim((string) $product->name_ar) === '') {
            $warnings[] = 'الاسم بالعربي فاضي.';
        }

        return [
            'can_approve' => trim((string) $product->name_en) !== '' && trim((string) $product->name_ar) !== '',
            'warnings' => $warnings,
            'processed_images' => $kept->count(),
            'flagged_images' => $flagged,
            'is_approved' => $product->status === Product::STATUS_APPROVED,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listPayload(Product $product): array
    {
        return [
            'id' => $product->id,
            'import_batch_id' => $product->import_batch_id,
            'row_number' => $product->row_number,
            'productid' => $product->productid,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'name_en' => $product->name_en,
            'name_ar' => $product->name_ar,
            'brand' => $product->brand,
            'size' => $product->size,
            'status' => $product->status,
            'confidence' => $product->confidence,
            'duplicate_sku' => $product->duplicate_sku,
            'needs_review_reason' => $product->needs_review_reason,
            'images_count' => $product->images->whereIn('status', [
                ProductImage::STATUS_PROCESSED,
                ProductImage::STATUS_VERIFIED,
            ])->count(),
            'main_image_url' => $this->images->mainImageUrl($product),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productPayload(Product $product): array
    {
        $payload = [
            'id' => $product->id,
            'import_batch_id' => $product->import_batch_id,
            'row_number' => $product->row_number,
            'productid' => $product->productid,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'brand' => $product->brand,
            'line' => $product->line,
            'variant' => $product->variant,
            'size' => $product->size,
            'status' => $product->status,
            'confidence' => $product->confidence,
            'duplicate_sku' => $product->duplicate_sku,
            'needs_review_reason' => $product->needs_review_reason,
            'match_reason' => $product->match_reason,
            'error_message' => $product->error_message,
            'is_api_error' => $product->is_api_error,
            'reference_image_url' => $product->reference_image_url,
            'text_sources' => $product->text_sources ?? [],
            'text_generated_at' => $product->text_generated_at?->toIso8601String(),
            'processed_at' => $product->processed_at?->toIso8601String(),
            'updated_at' => $product->updated_at?->toIso8601String(),
            'original' => is_array($product->original_data) ? $product->original_data : [],
        ];

        foreach (self::TEXT_FIELDS as $field) {
            $payload[$field] = $product->{$field};
        }

        return $payload;
    }

    private function applySearch(Builder $query, string $term): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        $like = '%'.$term.'%';

        $query->where(function ($nested) use ($like): void {
            $nested->where('name_en', 'like', $like)
                ->orWhere('name_ar', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhere('barcode', 'like', $like)
                ->orWhere('productid', 'like', $like);
        });
    }
}
