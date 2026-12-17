<?php

namespace App\Services\Images;

use App\Exceptions\BackgroundRemovalException;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Images\Contracts\BackgroundRemover;
use App\Services\SettingsService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProductImageService
{
    private const EXTENSIONS = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF => 'gif',
    ];

    public function __construct(
        private readonly SafeImageDownloader $downloader,
        private readonly PerceptualHash $phash,
        private readonly BackgroundRemover $remover,
        private readonly WhiteBackgroundComposer $composer,
        private readonly CutoutAnalyzer $analyzer,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Process candidate images for a product: safe download, validate, store
     * original, dedupe with perceptual hash, remove background with rembg model
     * fallback, composite on white 1200x1200 (never upscaling), keep 3-5 best.
     *
     * @return array{product: Product, summary: array<string, mixed>, images: array<int, array<string, mixed>>}
     */
    public function process(Product $product): array
    {
        $diskName = (string) $this->settings->get('image_disk', config('snapcode.images.disk', 'public'));
        $disk = Storage::disk($diskName);

        $minLongSide = max(1, (int) $this->settings->get('image_min_long_side', 800));
        $maxCandidates = max(1, (int) $this->settings->get('image_max_candidates', 10));
        $minPerProduct = max(1, (int) $this->settings->get('images_min_per_product', 3));
        $maxPerProduct = max($minPerProduct, (int) $this->settings->get('images_max_per_product', 5));
        $outputSize = max(200, (int) $this->settings->get('image_output_size', 1200));
        $padding = max(0, (int) $this->settings->get('image_padding_percent', 8));
        $quality = max(1, min(100, (int) $this->settings->get('image_jpg_quality', 92)));
        $phashMaxDistance = max(0, (int) config('snapcode.images.phash_max_distance', 8));
        $models = array_values(array_filter(array_map('trim', (array) config('snapcode.rembg.models', []))));

        $summary = [
            'candidates' => 0,
            'processed' => 0,
            'kept' => 0,
            'flagged' => 0,
            'rejected' => 0,
            'failed' => 0,
            'models_used' => [],
        ];
        $modelsUsed = [];

        // Include previously failed images so a rerun (e.g. after a temporary
        // rembg/network failure) retries them instead of getting stuck.
        $candidates = $product->images()
            ->whereIn('status', [ProductImage::STATUS_CANDIDATE, ProductImage::STATUS_FAILED])
            ->orderBy('position')
            ->orderBy('id')
            ->limit($maxCandidates)
            ->get();

        $summary['candidates'] = $candidates->count();

        // Existing kept hashes (for reruns / partial processing).
        $hashes = [];
        $existingProcessed = $product->images()
            ->whereIn('status', [ProductImage::STATUS_PROCESSED, ProductImage::STATUS_VERIFIED])
            ->whereNotNull('phash')
            ->get();
        foreach ($existingProcessed as $existing) {
            $hashes[(string) $existing->phash] = $existing->id;
        }

        foreach ($candidates as $image) {
            $sourceUrl = trim((string) $image->source_url);

            if ($sourceUrl === '') {
                $this->markFailed($image, 'missing_source_url');
                $summary['failed']++;
                continue;
            }

            try {
                $download = $this->downloader->download($sourceUrl);
            } catch (ImageDownloadException $e) {
                $this->markFailed($image, 'download_'.$e->reason, $e->getMessage());
                Log::warning('Product image download failed', [
                    'product_id' => $product->id,
                    'image_id' => $image->id,
                    'reason' => $e->reason,
                    'error' => $e->getMessage(),
                ]);
                $summary['failed']++;
                continue;
            }

            $bytes = $download->bytes;
            $info = @getimagesizefromstring($bytes);

            if ($info === false || ! isset(self::EXTENSIONS[(int) ($info[2] ?? 0)])) {
                $this->markFailed($image, 'corrupt_image', 'File is not a supported image.');
                $summary['failed']++;
                continue;
            }

            $width = (int) $info[0];
            $height = (int) $info[1];
            $type = (int) $info[2];
            $decoded = @imagecreatefromstring($bytes);

            if ($decoded === false) {
                $this->markFailed($image, 'corrupt_image', 'Image could not be decoded.');
                $summary['failed']++;
                continue;
            }

            $image->width = $width;
            $image->height = $height;

            if (max($width, $height) < $minLongSide) {
                imagedestroy($decoded);
                $image->status = ProductImage::STATUS_REJECTED;
                $image->rejection_reason = sprintf('too_small: %dx%d (minimum long side %dpx)', $width, $height, $minLongSide);
                $image->is_main = false;
                $image->save();
                $summary['rejected']++;
                continue;
            }

            $extension = self::EXTENSIONS[$type];
            $originalPath = sprintf('products/%d/original/%d.%s', $product->id, $image->id, $extension);
            $disk->put($originalPath, $bytes);
            $image->original_path = $originalPath;

            $hash = $this->phash->hashFromImage($decoded);
            imagedestroy($decoded);
            $image->phash = $hash;

            $duplicateOf = null;
            $minDistance = PHP_INT_MAX;

            foreach ($hashes as $existingHash => $existingId) {
                $distance = $this->phash->distance($hash, (string) $existingHash);
                if ($distance <= $phashMaxDistance && $distance < $minDistance) {
                    $minDistance = $distance;
                    $duplicateOf = $existingId;
                }
            }

            if ($duplicateOf !== null) {
                $disk->delete($originalPath);
                $image->original_path = null;
                $image->status = ProductImage::STATUS_REJECTED;
                $image->rejection_reason = sprintf('duplicate_phash (distance %d, matches image #%d)', $minDistance, $duplicateOf);
                $image->is_main = false;
                $image->save();
                $summary['rejected']++;
                continue;
            }

            $hashes[$hash] = $image->id;
            $image->save();

            // Background removal with model fallback.
            $tmpIn = tempnam(sys_get_temp_dir(), 'snapcode_in_');
            $tmpOut = tempnam(sys_get_temp_dir(), 'snapcode_out_');

            try {
                file_put_contents($tmpIn, $bytes);

                $usedModel = null;
                $lastError = $models === [] ? 'No rembg models configured.' : null;

                foreach ($models as $model) {
                    try {
                        $this->remover->remove($tmpIn, $tmpOut, $model);
                        $usedModel = $model;
                        $modelsUsed[$model] = true;
                        break;
                    } catch (BackgroundRemovalException $e) {
                        $lastError = $e->getMessage();
                        Log::warning('rembg model failed', [
                            'product_id' => $product->id,
                            'image_id' => $image->id,
                            'model' => $model,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                if ($usedModel === null) {
                    $this->cleanupFiles($disk, $image, $originalPath, null);
                    $this->markFailed($image, 'rembg_failed: '.mb_substr((string) $lastError, 0, 180));
                    $summary['failed']++;
                    continue;
                }

                $cutoutBytes = @file_get_contents($tmpOut);
                $cutout = $cutoutBytes !== false ? @imagecreatefromstring($cutoutBytes) : false;

                if ($cutout === false) {
                    $this->cleanupFiles($disk, $image, $originalPath, null);
                    $this->markFailed($image, 'rembg_invalid_output');
                    $summary['failed']++;
                    continue;
                }

                $analysis = $this->analyzer->analyze($cutout);
                $composed = $this->composer->compose($cutout, $outputSize, $padding, $quality);
                imagedestroy($cutout);

                $processedPath = sprintf('products/%d/processed/%d.jpg', $product->id, $image->id);
                $disk->put($processedPath, $composed['jpeg']);

                $flags = $analysis['flags'];
                $image->processed_path = $processedPath;
                $image->status = ProductImage::STATUS_PROCESSED;
                $image->rejection_reason = null;
                $image->needs_review = $flags !== [];
                $image->review_note = $flags !== [] ? mb_substr(implode(', ', $flags), 0, 255) : null;
                $image->match_confidence = null;
                $image->match_reason = null;
                $image->is_main = false;
                $image->save();
                $summary['processed']++;
            } finally {
                @unlink($tmpIn);
                @unlink($tmpOut);
            }
        }

        // Select the best images within the per-product limit.
        $processed = $product->images()
            ->where('status', ProductImage::STATUS_PROCESSED)
            ->get();

        $sorted = $processed->sort(function (ProductImage $a, ProductImage $b): int {
            $aFlag = $a->needs_review ? 0 : 1;
            $bFlag = $b->needs_review ? 0 : 1;

            if ($aFlag !== $bFlag) {
                return $bFlag <=> $aFlag;
            }

            $aArea = (int) $a->width * (int) $a->height;
            $bArea = (int) $b->width * (int) $b->height;

            if ($aArea !== $bArea) {
                return $bArea <=> $aArea;
            }

            return [$a->position, $a->id] <=> [$b->position, $b->id];
        })->values();

        $kept = $sorted->take($maxPerProduct);
        $extra = $sorted->slice($maxPerProduct);

        $product->images()->update(['is_main' => false]);

        foreach ($kept as $index => $image) {
            $image->position = $index;
            $image->is_main = $index === 0;
            $image->save();
        }

        foreach ($extra as $image) {
            $this->cleanupFiles($disk, $image, $image->original_path, $image->processed_path);
            $image->status = ProductImage::STATUS_REJECTED;
            $image->rejection_reason = sprintf('over_limit (max %d images per product)', $maxPerProduct);
            $image->is_main = false;
            $image->save();
        }

        $keptCount = $kept->count();
        $flaggedCount = $kept->where('needs_review', true)->count();

        $summary['kept'] = $keptCount;
        $summary['flagged'] = $flaggedCount;
        $summary['rejected'] += $extra->count();
        $summary['models_used'] = array_keys($modelsUsed);

        $reasons = [];
        if ($keptCount < $minPerProduct) {
            $reasons[] = sprintf('Only %d valid image(s) kept (minimum %d).', $keptCount, $minPerProduct);
        }
        if ($flaggedCount > 0) {
            $reasons[] = sprintf('%d image(s) flagged for review (bad cut-out/white product).', $flaggedCount);
        }
        if ($summary['failed'] > 0) {
            $reasons[] = sprintf('%d image(s) failed to download or process.', $summary['failed']);
        }

        if ($keptCount > 0) {
            $product->status = Product::STATUS_NEEDS_REVIEW;
        }
        $product->needs_review_reason = $reasons !== [] ? mb_substr(implode(' ', $reasons), 0, 255) : null;
        $product->processed_at = now();
        $product->save();

        Log::info('Product images processed', ['product_id' => $product->id] + $summary);

        return [
            'product' => $product->fresh(),
            'summary' => $summary,
            'images' => $this->presentImages($product),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function presentImages(Product $product): array
    {
        $urlFor = fn (?string $path): ?string => $this->publicUrl($path);

        return $product->images()
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (ProductImage $image) => [
                'id' => $image->id,
                'status' => $image->status,
                'source_url' => $image->source_url,
                'source_page_url' => $image->source_page_url,
                'title' => $image->title,
                'provider' => $image->provider,
                'width' => $image->width,
                'height' => $image->height,
                'position' => $image->position,
                'is_main' => $image->is_main,
                'is_manual' => $image->is_manual,
                'needs_review' => $image->needs_review,
                'review_note' => $image->review_note,
                'rejection_reason' => $image->rejection_reason,
                'match_confidence' => $image->match_confidence,
                'match_reason' => $image->match_reason,
                'phash' => $image->phash,
                'original_url' => $urlFor($image->original_path),
                'processed_url' => $urlFor($image->processed_path),
                'original_path' => $image->original_path,
                'processed_path' => $image->processed_path,
            ])
            ->all();
    }

    /**
     * Public URL of the product's main processed image, falling back to the
     * first processed image, the original file and finally the sheet reference.
     */
    public function mainImageUrl(Product $product): ?string
    {
        $images = $product->relationLoaded('images')
            ? $product->images
            : $product->images()->orderBy('position')->orderBy('id')->get();

        $kept = $images
            ->whereIn('status', [ProductImage::STATUS_PROCESSED, ProductImage::STATUS_VERIFIED])
            ->sortBy(fn (ProductImage $image) => sprintf('%05d-%05d', (int) $image->position, (int) $image->id))
            ->values();

        $main = $kept->firstWhere('is_main', true) ?? $kept->first();

        $path = $main?->processed_path ?: $main?->original_path;
        if (is_string($path) && $path !== '') {
            return $this->publicUrl($path);
        }

        $reference = trim((string) $product->reference_image_url);

        return $reference !== '' ? $reference : null;
    }

    /**
     * Make one of the kept images the main image and move it to position 0.
     */
    public function setMain(Product $product, ProductImage $image): void
    {
        $this->assertKeptImage($product, $image);

        $kept = $this->keptImages($product)
            ->reject(fn (ProductImage $row) => $row->id === $image->id)
            ->prepend($image)
            ->values();

        $this->applyOrder($product, $kept, $image->id);
    }

    /**
     * Apply a new order for the kept images. The first image becomes the main
     * image so moving an image to the top also selects it.
     *
     * @param  array<int, int>  $imageIds
     */
    public function reorder(Product $product, array $imageIds): void
    {
        $kept = $this->keptImages($product)->keyBy('id');

        $imageIds = array_values(array_map('intval', $imageIds));
        $unique = array_values(array_unique($imageIds));

        if ($unique === [] || count($unique) !== count($imageIds) || count($unique) !== $kept->count() || array_diff($unique, $kept->keys()->all()) !== []) {
            throw ValidationException::withMessages([
                'image_ids' => ['ترتيب الصور لازم يشمل كل صور المنتج الجاهزة بدون تكرار.'],
            ]);
        }

        $ordered = array_map(fn (int $id) => $kept[$id], $unique);

        $this->applyOrder($product, $ordered, $unique[0]);
    }

    /**
     * Delete an image row and its files, then renumber the remaining kept images.
     */
    public function deleteImage(Product $product, ProductImage $image): void
    {
        if ((int) $image->product_id !== (int) $product->id) {
            abort(404);
        }

        $diskName = (string) $this->settings->get('image_disk', config('snapcode.images.disk', 'public'));
        $disk = Storage::disk($diskName);

        $disk->delete(array_values(array_filter([
            (string) $image->original_path,
            (string) $image->processed_path,
        ])));

        $image->delete();

        $remaining = $this->keptImages($product);

        if ($remaining->isNotEmpty()) {
            $mainId = $remaining->firstWhere('is_main', true)?->id ?? $remaining->first()->id;
            $this->applyOrder($product, $remaining->values(), (int) $mainId);
        }
    }

    /**
     * Add a manually uploaded image: validate it, dedupe with the kept images,
     * remove the background (falling back to the original file), composite on
     * white, and make it the main image.
     *
     * @return array<string, mixed>
     */
    public function addManualImage(Product $product, UploadedFile $file): array
    {
        $diskName = (string) $this->settings->get('image_disk', config('snapcode.images.disk', 'public'));
        $disk = Storage::disk($diskName);

        $maxBytes = max(1, (int) config('snapcode.images.max_bytes', 15 * 1024 * 1024));
        if ((int) $file->getSize() > $maxBytes) {
            throw ValidationException::withMessages([
                'image' => [sprintf('حجم الصورة أكبر من الحد المسموح (%d ميجابايت).', (int) floor($maxBytes / 1024 / 1024))],
            ]);
        }

        $realPath = $file->getRealPath();
        $bytes = $realPath !== false ? (string) file_get_contents($realPath) : '';
        $info = $bytes !== '' ? @getimagesizefromstring($bytes) : false;

        if ($bytes === '' || $info === false || ! isset(self::EXTENSIONS[(int) ($info[2] ?? 0)])) {
            throw ValidationException::withMessages([
                'image' => ['الملف مش صورة صالحة (JPG / PNG / WEBP / GIF).'],
            ]);
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $type = (int) $info[2];
        $minLongSide = max(1, (int) $this->settings->get('image_min_long_side', 800));

        if (max($width, $height) < $minLongSide) {
            throw ValidationException::withMessages([
                'image' => [sprintf('أبعاد الصورة %d×%d أصغر من الحد الأدنى (%dpx لأطول ضلع).', $width, $height, $minLongSide)],
            ]);
        }

        $decoded = @imagecreatefromstring($bytes);
        if ($decoded === false) {
            throw ValidationException::withMessages([
                'image' => ['الصورة مش قابلة للقراءة. جرّب ملف تاني.'],
            ]);
        }

        $hash = $this->phash->hashFromImage($decoded);
        $phashMaxDistance = max(0, (int) config('snapcode.images.phash_max_distance', 8));

        foreach ($this->keptImages($product) as $existing) {
            if ($existing->phash !== null && $this->phash->distance($hash, (string) $existing->phash) <= $phashMaxDistance) {
                imagedestroy($decoded);

                throw ValidationException::withMessages([
                    'image' => [sprintf('الصورة مكررة تقريبًا للصورة #%d. ارفع صورة مختلفة.', $existing->id)],
                ]);
            }
        }

        $image = ProductImage::create([
            'product_id' => $product->id,
            'provider' => 'manual',
            'title' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
            'width' => $width,
            'height' => $height,
            'phash' => $hash,
            'position' => 0,
            'is_main' => false,
            'status' => ProductImage::STATUS_CANDIDATE,
            'is_manual' => true,
        ]);

        $extension = self::EXTENSIONS[$type];
        $originalPath = sprintf('products/%d/original/%d.%s', $product->id, $image->id, $extension);
        $disk->put($originalPath, $bytes);
        $image->original_path = $originalPath;

        $outputSize = max(200, (int) $this->settings->get('image_output_size', 1200));
        $padding = max(0, (int) $this->settings->get('image_padding_percent', 8));
        $quality = max(1, min(100, (int) $this->settings->get('image_jpg_quality', 92)));
        $models = array_values(array_filter(array_map('trim', (array) config('snapcode.rembg.models', []))));

        $tmpIn = tempnam(sys_get_temp_dir(), 'snapcode_manual_in_');
        $tmpOut = tempnam(sys_get_temp_dir(), 'snapcode_manual_out_');

        try {
            file_put_contents($tmpIn, $bytes);

            $usedModel = null;
            $lastError = $models === [] ? 'No rembg models configured.' : null;

            foreach ($models as $model) {
                try {
                    $this->remover->remove($tmpIn, $tmpOut, $model);
                    $usedModel = $model;
                    break;
                } catch (BackgroundRemovalException $e) {
                    $lastError = $e->getMessage();
                    Log::warning('rembg model failed for manual upload', [
                        'product_id' => $product->id,
                        'image_id' => $image->id,
                        'model' => $model,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $cutout = false;
            if ($usedModel !== null) {
                $cutoutBytes = @file_get_contents($tmpOut);
                $cutout = $cutoutBytes !== false ? @imagecreatefromstring($cutoutBytes) : false;
            }

            $usedOriginal = false;
            if ($cutout === false) {
                // Keep the upload usable: composite the original file and flag
                // it for manual review instead of dropping the image.
                $cutout = $decoded;
                $usedOriginal = true;
                Log::warning('Manual image kept without background removal', [
                    'product_id' => $product->id,
                    'image_id' => $image->id,
                    'error' => $lastError,
                ]);
            } else {
                imagedestroy($decoded);
            }

            $analysis = $this->analyzer->analyze($cutout);
            $composed = $this->composer->compose($cutout, $outputSize, $padding, $quality);
            imagedestroy($cutout);

            $processedPath = sprintf('products/%d/processed/%d.jpg', $product->id, $image->id);
            $disk->put($processedPath, $composed['jpeg']);

            $flags = $analysis['flags'];
            if ($usedOriginal) {
                $flags[] = 'rembg_failed_used_original';
            }

            $image->processed_path = $processedPath;
            $image->status = ProductImage::STATUS_PROCESSED;
            $image->needs_review = $flags !== [];
            $image->review_note = $flags !== [] ? mb_substr(implode(', ', array_unique($flags)), 0, 255) : null;
            $image->save();

            $this->applyOrder($product, $this->keptImages($product)->sortBy(fn (ProductImage $row) => $row->id === $image->id ? -1 : $row->position)->values(), $image->id);
        } catch (\Throwable $e) {
            $disk->delete(array_filter([$originalPath, $image->processed_path]));
            $image->delete();

            throw $e;
        } finally {
            @unlink($tmpIn);
            @unlink($tmpOut);
        }

        $product->status = Product::STATUS_NEEDS_REVIEW;
        $product->save();

        return collect($this->presentImages($product))->firstWhere('id', $image->id) ?? [];
    }

    /**
     * @return \Illuminate\Support\Collection<int, ProductImage>
     */
    private function keptImages(Product $product)
    {
        return $product->images()
            ->whereIn('status', [ProductImage::STATUS_PROCESSED, ProductImage::STATUS_VERIFIED])
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    private function assertKeptImage(Product $product, ProductImage $image): void
    {
        if ((int) $image->product_id !== (int) $product->id
            || ! in_array($image->status, [ProductImage::STATUS_PROCESSED, ProductImage::STATUS_VERIFIED], true)) {
            abort(404);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ProductImage>|array<int, ProductImage>  $ordered
     */
    private function applyOrder(Product $product, $ordered, int $mainId): void
    {
        $product->images()->update(['is_main' => false]);

        $index = 0;
        foreach ($ordered as $row) {
            $position = $index++;
            $isMain = (int) $row->id === $mainId;

            // Use a direct query update: the in-memory model may already hold
            // these values, which would make Eloquent skip saving them.
            ProductImage::query()->whereKey($row->id)->update([
                'position' => $position,
                'is_main' => $isMain,
            ]);

            $row->position = $position;
            $row->is_main = $isMain;
            $row->syncOriginalAttributes(['position', 'is_main']);
        }
    }

    private function publicUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $publicBase = trim((string) $this->settings->get('image_public_base_url', ''));
        if ($publicBase !== '') {
            return rtrim($publicBase, '/').'/'.ltrim($path, '/');
        }

        $diskName = (string) $this->settings->get('image_disk', config('snapcode.images.disk', 'public'));

        return Storage::disk($diskName)->url($path);
    }

    private function markFailed(ProductImage $image, string $reason, ?string $message = null): void
    {
        $image->status = ProductImage::STATUS_FAILED;
        $image->rejection_reason = mb_substr($reason.($message !== null && $message !== '' ? ': '.$message : ''), 0, 255);
        $image->needs_review = false;
        $image->is_main = false;
        $image->save();
    }

    private function cleanupFiles(FilesystemAdapter $disk, ProductImage $image, ?string $originalPath, ?string $processedPath): void
    {
        if ($originalPath !== null && $originalPath !== '') {
            $disk->delete($originalPath);
        }
        if ($processedPath !== null && $processedPath !== '') {
            $disk->delete($processedPath);
        }

        $image->original_path = null;
        $image->processed_path = null;
    }
}
