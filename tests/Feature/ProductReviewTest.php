<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSource;
use App\Services\Images\Contracts\BackgroundRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBackgroundRemover;
use Tests\Support\ImageFixtures;
use Tests\TestCase;

class ProductReviewTest extends TestCase
{
    use RefreshDatabase;

    private FakeBackgroundRemover $remover;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        config([
            'snapcode.rembg.models' => ['birefnet-general', 'isnet-general-use'],
            'snapcode.images.phash_max_distance' => 8,
            'snapcode.images.max_bytes' => 15 * 1024 * 1024,
        ]);

        $this->remover = new FakeBackgroundRemover;
        $this->app->instance(BackgroundRemover::class, $this->remover);
    }

    public function test_review_list_filters_by_status_searches_and_counts_per_status(): void
    {
        $first = Product::create([
            'name_en' => 'Bionnex Cream',
            'name_ar' => 'كريم بايو نيكس',
            'sku' => 'SKU-1',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);
        $this->processedImage($first, 0, true, 1);

        $second = Product::create([
            'name_en' => 'Approved Product',
            'name_ar' => 'منتج معتمد',
            'sku' => 'SKU-2',
            'status' => Product::STATUS_APPROVED,
        ]);

        $third = Product::create([
            'name_en' => 'Vaseline Lip Care',
            'name_ar' => 'فازلين للشفايف',
            'sku' => 'SKU-9',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $fourth = Product::create([
            'name_en' => 'Missing Product',
            'sku' => 'SKU-404',
            'status' => Product::STATUS_NOT_FOUND,
        ]);

        $response = $this->getJson('/api/products?status=needs_review&per_page=10');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('counts.needs_review', 2)
            ->assertJsonPath('counts.approved', 1)
            ->assertJsonPath('counts.not_found', 1)
            ->assertJsonPath('counts.all', 4);

        // First product has a main processed image; second does not.
        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame('Bionnex Cream', $rows[$first->id]['name_en']);
        $this->assertSame(1, $rows[$first->id]['images_count']);
        $this->assertNotNull($rows[$first->id]['main_image_url']);
        $this->assertSame(0, $rows[$third->id]['images_count']);
        $this->assertNull($rows[$third->id]['main_image_url']);

        // Search ignores status for counts, then filters by status.
        $search = $this->getJson('/api/products?status=all&q=SKU-9');
        $search->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $third->id)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('counts.all', 1);

        // All statuses sorted with needs_review first and approved last.
        $all = $this->getJson('/api/products?status=all');
        $all->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.total', 4);
        $allIds = collect($all->json('data'))->pluck('id')->all();
        $this->assertContains($first->id, array_slice($allIds, 0, 2));
        $this->assertContains($third->id, array_slice($allIds, 0, 2));
        $this->assertSame($fourth->id, $allIds[2]);
        $this->assertSame($second->id, end($allIds));

        $page = $this->getJson('/api/products?status=needs_review&per_page=1&page=2');
        $page->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 1);

        $this->getJson('/api/products?status=unknown')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->getJson('/api/products?per_page=500')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_review_detail_exposes_original_sheet_values_current_values_images_and_sources(): void
    {
        $product = Product::create([
            'name_en' => 'Bionnex New Name',
            'name_ar' => 'اسم عربي جديد',
            'brand' => 'Bionnex',
            'size' => '50 ml',
            'confidence' => 0.91,
            'status' => Product::STATUS_NEEDS_REVIEW,
            'needs_review_reason' => '1 image(s) flagged for review.',
            'original_data' => [
                'productid' => 'P-100',
                'sku' => 'BEA1308',
                'name_en' => 'Bionnex Old Name 223',
                'name_ar' => 'الاسم العربي القديم',
                'description_en' => 'Old sheet description.',
                'MainImageLink' => 'https://cdn.example/original.webp',
                'quantity' => '50',
                'measurement_unit' => 'ml',
                'vendorname' => 'Vendor X',
            ],
            'text_sources' => ['https://shop.example/product'],
        ]);

        $this->processedImage($product, 0, true, 11, [
            'needs_review' => true,
            'review_note' => 'possible_white_product',
            'match_confidence' => 0.88,
            'match_reason' => 'Same product.',
            'original_path' => "products/{$product->id}/original/extra.jpg",
        ]);

        ProductSource::create([
            'product_id' => $product->id,
            'url' => 'https://shop.example/product',
            'title' => 'Shop Product',
            'provider' => 'serper',
            'source_type' => 'web',
            'snippet' => str_repeat('Useful description. ', 30),
            'fetched_at' => now(),
        ]);

        $response = $this->getJson("/api/products/{$product->id}");

        $response->assertOk()
            ->assertJsonPath('product.id', $product->id)
            ->assertJsonPath('product.name_en', 'Bionnex New Name')
            ->assertJsonPath('product.original.name_en', 'Bionnex Old Name 223')
            ->assertJsonPath('product.original.MainImageLink', 'https://cdn.example/original.webp')
            ->assertJsonPath('product.original.sku', 'BEA1308')
            ->assertJsonPath('product.text_sources.0', 'https://shop.example/product')
            ->assertJsonPath('images.0.is_main', true)
            ->assertJsonPath('images.0.needs_review', true)
            ->assertJsonPath('images.0.review_note', 'possible_white_product')
            ->assertJsonPath('sources.0.url', 'https://shop.example/product')
            ->assertJsonPath('review.can_approve', true)
            ->assertJsonPath('review.processed_images', 1)
            ->assertJsonPath('review.flagged_images', 1)
            ->assertJsonPath('review.is_approved', false);

        $this->assertNotEmpty($response->json('review.warnings'));
        $snippet = (string) $response->json('sources.0.snippet');
        $this->assertLessThanOrEqual(400, mb_strlen($snippet));

        $this->getJson('/api/products/999999')->assertNotFound();
    }

    public function test_review_update_edits_text_fields_and_validates_input(): void
    {
        $product = Product::create([
            'name_en' => 'Old EN',
            'name_ar' => 'قديم',
            'brand' => 'Bionnex',
            'status' => Product::STATUS_NEEDS_REVIEW,
            'original_data' => ['name_en' => 'Sheet EN', 'sku' => 'SKU-1'],
        ]);

        $response = $this->putJson("/api/products/{$product->id}", [
            'name_en' => '  Bionnex Commercial Name  ',
            'name_ar' => 'الاسم التجاري بالعربي',
            'description_en' => 'English description.',
            'description_ar' => 'وصف عربي.',
            'short_description_en' => 'Short EN.',
            'short_description_ar' => 'وصف قصير.',
            'reference_image_url' => 'https://cdn.example/ref.jpg',
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'تم حفظ التعديلات.')
            ->assertJsonPath('product.name_en', 'Bionnex Commercial Name')
            ->assertJsonPath('product.name_ar', 'الاسم التجاري بالعربي')
            ->assertJsonPath('product.description_en', 'English description.')
            ->assertJsonPath('product.description_ar', 'وصف عربي.')
            ->assertJsonPath('product.short_description_en', 'Short EN.')
            ->assertJsonPath('product.short_description_ar', 'وصف قصير.')
            ->assertJsonPath('product.reference_image_url', 'https://cdn.example/ref.jpg')
            ->assertJsonPath('product.original.name_en', 'Sheet EN');

        $product->refresh();
        $this->assertSame('Bionnex Commercial Name', $product->name_en);
        $this->assertSame('Sheet EN', $product->original_data['name_en']);

        // Partial update only changes the provided field; empty string clears.
        $this->putJson("/api/products/{$product->id}", ['description_en' => ''])
            ->assertOk()
            ->assertJsonPath('product.description_en', null)
            ->assertJsonPath('product.name_en', 'Bionnex Commercial Name');

        $this->putJson("/api/products/{$product->id}", [
            'reference_image_url' => 'ftp://cdn.example/ref.jpg',
        ])->assertStatus(422)->assertJsonValidationErrors('reference_image_url');

        $this->putJson("/api/products/{$product->id}", [
            'name_en' => str_repeat('a', 256),
        ])->assertStatus(422)->assertJsonValidationErrors('name_en');

        $this->putJson("/api/products/{$product->id}", [
            'short_description_en' => str_repeat('a', 1001),
        ])->assertStatus(422)->assertJsonValidationErrors('short_description_en');
    }

    public function test_approve_requires_names_sets_main_image_and_can_be_reverted(): void
    {
        $product = Product::create([
            'name_en' => 'Bionnex Cream',
            'name_ar' => null,
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $this->postJson("/api/products/{$product->id}/approve")
            ->assertStatus(422)
            ->assertJsonValidationErrors('name_ar');

        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $product->fresh()->status);

        $first = $this->processedImage($product, 0, false, 21, ['needs_review' => true]);
        $second = $this->processedImage($product, 1, false, 22);

        $this->putJson("/api/products/{$product->id}", ['name_ar' => 'كريم بايو نيكس'])->assertOk();

        $approved = $this->postJson("/api/products/{$product->id}/approve");

        $approved->assertOk()
            ->assertJsonPath('message', 'تم اعتماد المنتج.')
            ->assertJsonPath('product.status', Product::STATUS_APPROVED)
            ->assertJsonPath('review.is_approved', true);

        $this->assertNotEmpty($approved->json('warnings'));
        $this->assertTrue($first->fresh()->is_main);
        $this->assertFalse($second->fresh()->is_main);
        $this->assertSame(0, (int) $first->fresh()->position);
        $this->assertSame(Product::STATUS_APPROVED, $product->fresh()->status);

        $this->postJson("/api/products/{$product->id}/unapprove")
            ->assertOk()
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW);

        // Approving a product without images is allowed but warns.
        $noImages = Product::create([
            'name_en' => 'Text Only',
            'name_ar' => 'نصوص فقط',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $noImagesResponse = $this->postJson("/api/products/{$noImages->id}/approve");
        $noImagesResponse->assertOk()
            ->assertJsonPath('product.status', Product::STATUS_APPROVED);
        $this->assertStringContainsString('مفيش صور جاهزة', implode(' ', $noImagesResponse->json('warnings')));
        $this->assertTrue($noImagesResponse->json('review.can_approve'));
    }

    public function test_set_main_and_reorder_update_positions_and_validate_image_ownership(): void
    {
        $product = Product::create([
            'name_en' => 'Three Images',
            'name_ar' => 'ثلاث صور',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $one = $this->processedImage($product, 0, true, 31);
        $two = $this->processedImage($product, 1, false, 32);
        $three = $this->processedImage($product, 2, false, 33);

        $response = $this->postJson("/api/products/{$product->id}/images/{$three->id}/main");

        $response->assertOk()->assertJsonPath('images.0.id', $three->id);
        $this->assertSame([$three->id, $one->id, $two->id], array_column($response->json('images'), 'id'));
        $this->assertSame([0, 1, 2], array_column($response->json('images'), 'position'));
        $this->assertSame([true, false, false], array_column($response->json('images'), 'is_main'));
        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $product->fresh()->status);

        $reordered = $this->postJson("/api/products/{$product->id}/images/reorder", [
            'image_ids' => [$two->id, $three->id, $one->id],
        ]);

        $reordered->assertOk();
        $this->assertSame([$two->id, $three->id, $one->id], array_column($reordered->json('images'), 'id'));
        $this->assertSame([true, false, false], array_column($reordered->json('images'), 'is_main'));
        $this->assertTrue($two->fresh()->is_main);
        $this->assertSame(0, (int) $two->fresh()->position);
        $this->assertFalse($one->fresh()->is_main);

        // Duplicate, missing or foreign ids are rejected.
        $this->postJson("/api/products/{$product->id}/images/reorder", [
            'image_ids' => [$two->id, $two->id, $one->id],
        ])->assertStatus(422)->assertJsonValidationErrors('image_ids.1');

        $this->postJson("/api/products/{$product->id}/images/reorder", [
            'image_ids' => [$two->id, $one->id],
        ])->assertStatus(422);

        $other = Product::create([
            'name_en' => 'Other',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);
        $foreign = $this->processedImage($other, 0, true, 34);

        $this->postJson("/api/products/{$product->id}/images/reorder", [
            'image_ids' => [$foreign->id, $two->id, $one->id],
        ])->assertStatus(422);

        $this->postJson("/api/products/{$product->id}/images/{$foreign->id}/main")
            ->assertNotFound();
    }

    public function test_delete_image_removes_files_and_reassigns_main(): void
    {
        $product = Product::create([
            'name_en' => 'Delete Image',
            'name_ar' => 'حذف صورة',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $main = $this->processedImage($product, 0, true, 41, ['with_files' => true]);
        $next = $this->processedImage($product, 1, false, 42, ['with_files' => true]);
        $rejected = ProductImage::create([
            'product_id' => $product->id,
            'provider' => 'serper',
            'source_url' => 'https://cdn.example/bad.jpg',
            'position' => 2,
            'is_main' => false,
            'status' => ProductImage::STATUS_REJECTED,
            'rejection_reason' => 'too_small: 100x100',
        ]);

        Storage::disk('public')->assertExists((string) $main->original_path);
        Storage::disk('public')->assertExists((string) $main->processed_path);

        $response = $this->deleteJson("/api/products/{$product->id}/images/{$main->id}");

        $response->assertOk();
        $this->assertDatabaseMissing('product_images', ['id' => $main->id]);
        Storage::disk('public')->assertMissing((string) $main->original_path);
        Storage::disk('public')->assertMissing((string) $main->processed_path);
        $this->assertTrue($next->fresh()->is_main);
        $this->assertSame(0, (int) $next->fresh()->position);
        $this->assertSame($next->id, $response->json('images.0.id'));
        $this->assertSame($rejected->id, $response->json('images.1.id'));

        // Deleting a rejected image does not affect the main image.
        $this->deleteJson("/api/products/{$product->id}/images/{$rejected->id}")
            ->assertOk()
            ->assertJsonPath('images.0.id', $next->id)
            ->assertJsonPath('images.0.is_main', true);

        $other = Product::create(['name_en' => 'Other', 'status' => Product::STATUS_NEEDS_REVIEW]);
        $foreign = $this->processedImage($other, 0, true, 43);
        $this->deleteJson("/api/products/{$product->id}/images/{$foreign->id}")
            ->assertNotFound();
    }

    public function test_manual_image_upload_processes_and_becomes_main(): void
    {
        $product = Product::create([
            'name_en' => 'Manual Upload',
            'name_ar' => 'رفع يدوي',
            'status' => Product::STATUS_APPROVED,
        ]);
        $existing = $this->processedImage($product, 0, true, 51, ['with_files' => true]);

        $upload = UploadedFile::fake()->createWithContent(
            'manual.jpg',
            ImageFixtures::jpeg(1200, 1000, 77)
        );

        $response = $this->post("/api/products/{$product->id}/images/upload", ['image' => $upload], [
            'Accept' => 'application/json',
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'تم رفع الصورة ومعالجتها واختيارها كصورة رئيسية.')
            ->assertJsonPath('image.is_manual', true)
            ->assertJsonPath('image.status', ProductImage::STATUS_PROCESSED)
            ->assertJsonPath('image.is_main', true)
            ->assertJsonPath('images.0.id', $response->json('image.id'))
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW);

        $newId = $response->json('image.id');
        $newImage = ProductImage::findOrFail($newId);

        $this->assertSame(0, (int) $newImage->position);
        $this->assertSame(1200, (int) $newImage->width);
        $this->assertSame(1000, (int) $newImage->height);
        $this->assertFalse($newImage->needs_review);
        $this->assertSame(16, strlen((string) $newImage->phash));
        Storage::disk('public')->assertExists((string) $newImage->original_path);
        Storage::disk('public')->assertExists((string) $newImage->processed_path);
        $this->assertSame(1, (int) $existing->fresh()->position);
        $this->assertFalse($existing->fresh()->is_main);

        $jpeg = Storage::disk('public')->get((string) $newImage->processed_path);
        $info = getimagesizefromstring($jpeg);
        $this->assertSame(1200, $info[0]);
        $this->assertSame(1200, $info[1]);
        $this->assertSame(IMAGETYPE_JPEG, $info[2]);
        $this->assertSame(1200, $response->json('image.width'));
        $this->assertSame(1000, $response->json('image.height'));
        $this->assertSame('birefnet-general', $this->remover->calls[0]['model']);

        // Uploading the exact same image again is rejected as a duplicate.
        $duplicate = UploadedFile::fake()->createWithContent(
            'manual-again.jpg',
            ImageFixtures::jpeg(1200, 1000, 77)
        );

        $this->post("/api/products/{$product->id}/images/upload", ['image' => $duplicate], [
            'Accept' => 'application/json',
        ])->assertStatus(422)->assertJsonValidationErrors('image');
    }

    public function test_manual_upload_validation_and_rembg_fallback(): void
    {
        $product = Product::create([
            'name_en' => 'Upload Errors',
            'name_ar' => 'أخطاء الرفع',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $this->post("/api/products/{$product->id}/images/upload", [], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('image');

        $corrupt = UploadedFile::fake()->createWithContent('not-image.jpg', ImageFixtures::corrupt());
        $this->post("/api/products/{$product->id}/images/upload", ['image' => $corrupt], [
            'Accept' => 'application/json',
        ])->assertStatus(422)->assertJsonValidationErrors('image');

        $small = UploadedFile::fake()->createWithContent(
            'small.jpg',
            ImageFixtures::jpeg(400, 300, 61)
        );
        $this->post("/api/products/{$product->id}/images/upload", ['image' => $small], [
            'Accept' => 'application/json',
        ])->assertStatus(422)->assertJsonValidationErrors('image');

        $this->assertSame(0, $product->images()->count());

        // When all rembg models fail the uploaded image is kept on white with
        // the original pixels and flagged for manual review.
        $this->remover->failModels = ['birefnet-general', 'isnet-general-use'];

        $upload = UploadedFile::fake()->createWithContent(
            'fallback.jpg',
            ImageFixtures::jpeg(1000, 900, 62)
        );
        $response = $this->post("/api/products/{$product->id}/images/upload", ['image' => $upload], [
            'Accept' => 'application/json',
        ]);

        $response->assertOk()
            ->assertJsonPath('image.status', ProductImage::STATUS_PROCESSED)
            ->assertJsonPath('image.needs_review', true);

        $note = (string) $response->json('image.review_note');
        $this->assertStringContainsString('rembg_failed_used_original', $note);
        $this->assertStringContainsString('cutout_bg_not_removed', $note);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function processedImage(Product $product, int $position, bool $isMain, int $seed, array $attributes = []): ProductImage
    {
        $withFiles = (bool) ($attributes['with_files'] ?? false);
        unset($attributes['with_files']);

        $originalPath = $attributes['original_path'] ?? "products/{$product->id}/original/{$seed}.jpg";
        $processedPath = "products/{$product->id}/processed/{$seed}.jpg";

        if ($withFiles) {
            Storage::disk('public')->put($originalPath, ImageFixtures::jpeg(900, 900, $seed));
            Storage::disk('public')->put($processedPath, ImageFixtures::jpeg(900, 900, $seed + 1));
        }

        return ProductImage::create(array_merge([
            'product_id' => $product->id,
            'provider' => 'serper',
            'source_url' => "https://cdn.example/image-{$seed}.jpg",
            'title' => "Image {$seed}",
            'original_path' => $originalPath,
            'processed_path' => $processedPath,
            'width' => 900,
            'height' => 900,
            'phash' => substr(hash('sha256', 'phash-'.$seed), 0, 16),
            'position' => $position,
            'is_main' => $isMain,
            'status' => ProductImage::STATUS_PROCESSED,
        ], $attributes));
    }
}
