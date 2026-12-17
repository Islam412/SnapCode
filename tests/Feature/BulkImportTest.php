<?php

namespace Tests\Feature;

use App\Jobs\ProcessProductJob;
use App\Models\ApiUsage;
use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSource;
use App\Models\Setting;
use App\Services\Http\HostResolver;
use App\Services\Images\Contracts\BackgroundRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\FakeBackgroundRemover;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImageFixtures;
use Tests\TestCase;

class BulkImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempFiles = [];

    private FakeBackgroundRemover $remover;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        config([
            'snapcode.http.retries' => 1,
            'snapcode.http.retry_delay_ms' => 0,
            'snapcode.http.connect_timeout' => 2,
            'snapcode.http.timeout' => 10,
            'snapcode.serper.api_key' => '',
            'snapcode.gemini.api_key' => '',
            'snapcode.rate_limits.openfacts_per_minute' => 100,
            'snapcode.rate_limits.serper_per_minute' => 100,
            'snapcode.rate_limits.gemini_per_minute' => 100,
            'snapcode.vision.max_images' => 5,
            'snapcode.vision.match_threshold' => 0.85,
            'snapcode.text.max_sources' => 12,
            'snapcode.text.max_source_chars' => 600,
            'snapcode.rembg.models' => ['birefnet-general', 'isnet-general-use'],
        ]);

        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 3);

        $this->app->instance(HostResolver::class, new FakeHostResolver([
            'cdn.example' => '93.184.216.34',
        ]));

        $this->remover = new FakeBackgroundRemover;
        $this->app->instance(BackgroundRemover::class, $this->remover);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_upload_previews_rows_auto_maps_columns_and_updates_mapping(): void
    {
        $path = $this->makeWorkbook([
            ['PID-1', 'SKU-1', 'Shampoo A 223', 'شامبو أ', '50', 'ml', 'Old desc en', 'وصف قديم', 'short en', 'short ar', 'https://cdn.example/ref1.webp'],
            ['PID-2', 'SKU-1', 'Cream B', 'كريم ب', '100', 'ml', '', '', '', '', 'https://cdn.example/ref2.webp'],
            ['PID-3', 'SKU-3', 'Mask C', 'ماسك ج', '20', 'g', '', '', '', '', ''],
        ]);

        $response = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('status', ImportBatch::STATUS_UPLOADED)
            ->assertJsonPath('total_rows', 3)
            ->assertJsonPath('selected_rows', 0)
            ->assertJsonPath('original_filename', 'products.xlsx')
            ->assertJsonPath('column_mapping.productid', 'productid')
            ->assertJsonPath('column_mapping.sku', 'sku')
            ->assertJsonPath('column_mapping.name_en', 'name_en')
            ->assertJsonPath('column_mapping.name_ar', 'name_ar')
            ->assertJsonPath('column_mapping.description_en', 'description_en')
            ->assertJsonPath('column_mapping.description_ar', 'description_ar')
            ->assertJsonPath('column_mapping.short_description_en', 'short_description_en')
            ->assertJsonPath('column_mapping.short_description_ar', 'short_description_ar')
            ->assertJsonPath('column_mapping.reference_image_url', 'MainImageLink')
            ->assertJsonPath('column_mapping.barcode', null)
            ->assertJsonPath('preview.0.row_number', 2)
            ->assertJsonPath('preview.0.values.productid', 'PID-1')
            ->assertJsonPath('preview.0.values.quantity', '50')
            ->assertJsonPath('preview.0.values.MainImageLink', 'https://cdn.example/ref1.webp')
            ->assertJsonPath('preview.2.row_number', 4)
            ->assertJsonCount(11, 'headers')
            ->assertJsonCount(3, 'preview')
            ->assertJsonCount(14, 'mapping_targets');

        $batchId = $response->json('id');

        $this->getJson("/api/imports/{$batchId}")
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_UPLOADED)
            ->assertJsonPath('total_rows', 3);

        $this->getJson('/api/imports')
            ->assertOk()
            ->assertJsonPath('data.0.id', $batchId);

        // Remap barcode to an existing column; the rest keeps its saved mapping.
        $this->putJson("/api/imports/{$batchId}", [
            'column_mapping' => ['barcode' => 'productid'],
        ])->assertOk()
            ->assertJsonPath('column_mapping.barcode', 'productid')
            ->assertJsonPath('column_mapping.sku', 'sku');

        $this->putJson("/api/imports/{$batchId}", [
            'column_mapping' => ['barcode' => 'does_not_exist'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['column_mapping.barcode']);
    }

    public function test_sample_workbook_preview_uses_real_headers_and_maps_reference_image(): void
    {
        $path = storage_path('samples/DRAFTTTTTT_omar_22.xlsx');

        if (! is_file($path)) {
            $this->markTestSkipped('Sample workbook is missing from storage/samples.');
        }

        $response = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'DRAFTTTTTT_omar_22.xlsx'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('total_rows', 717)
            ->assertJsonPath('column_mapping.reference_image_url', 'MainImageLink')
            ->assertJsonPath('column_mapping.name_en', 'name_en')
            ->assertJsonPath('column_mapping.name_ar', 'name_ar')
            ->assertJsonPath('column_mapping.description_ar', 'description_ar')
            ->assertJsonPath('preview.0.row_number', 2)
            ->assertJsonPath('preview.0.values.sku', 'HAR1257')
            ->assertJsonCount(39, 'headers')
            ->assertJsonCount(20, 'preview');

        // Stored as plain text values; IDs and SKUs are not altered.
        $this->assertSame('6a54d4f24882d', $response->json('preview.0.values.productid'));
        $this->assertSame('HAR1257', $response->json('preview.0.values.sku'));
    }

    public function test_start_creates_products_for_selected_rows_keeps_original_text_flags_duplicates_and_dispatches_jobs(): void
    {
        Queue::fake();
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 3);
        Setting::setValue('image_public_base_url', 'https://public.example');

        $existing = Product::create([
            'sku' => 'SKU-OTHER',
            'name_en' => 'Existing product',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $path = $this->makeWorkbook([
            ['PID-1', 'SKU-DUP', 'Shampoo A 223', 'شامبو أ', '50', 'ml', 'Desc en', 'وصف', 'Short en', 'Short ar', 'https://cdn.example/ref1.webp'],
            ['PID-2', 'SKU-DUP', 'Shampoo A 616', 'شامبو أ 616', '50', 'ml', '', '', '', '', ''],
            ['PID-3', 'SKU-OTHER', 'Cream C', 'كريم ج', '100', 'ml', '', '', '', '', ''],
        ]);

        $batchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $start = $this->postJson("/api/imports/{$batchId}/start", [
            'limit' => 2,
        ]);

        file_put_contents('C:/Users/lyvoo/AppData/Local/Temp/opencode/resp.json', $start->getContent());
        $start->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_QUEUED)
            ->assertJsonPath('total_rows', 3)
            ->assertJsonPath('selected_rows', 2)
            ->assertJsonPath('progress.total_rows', 3)
            ->assertJsonPath('progress.selected_rows', 2)
            ->assertJsonPath('progress.pending', 2)
            ->assertJsonPath('progress.done', 0)
            ->assertJsonPath('start_options.limit', 2);

        Queue::assertPushed(ProcessProductJob::class, 2);

        $products = Product::query()
            ->where('import_batch_id', $batchId)
            ->orderBy('row_number')
            ->get();

        $this->assertCount(2, $products);
        $this->assertSame([2, 3], $products->pluck('row_number')->map(fn ($n) => (int) $n)->all());

        $first = $products[0];
        $this->assertSame('PID-1', $first->productid);
        $this->assertSame('SKU-DUP', $first->sku);
        $this->assertSame('Shampoo A 223', $first->name_en);
        $this->assertSame('شامبو أ', $first->name_ar);
        $this->assertSame('Desc en', $first->description_en);
        $this->assertSame('وصف', $first->description_ar);
        $this->assertSame('Short en', $first->short_description_en);
        $this->assertSame('Short ar', $first->short_description_ar);
        $this->assertSame('https://cdn.example/ref1.webp', $first->reference_image_url);
        // Size is derived from quantity + measurement_unit, without inventing data.
        $this->assertSame('50 ml', $first->size);
        $this->assertNull($first->barcode);
        $this->assertSame(Product::STATUS_PENDING, $first->status);
        $this->assertTrue($first->duplicate_sku);
        $this->assertTrue($products[1]->duplicate_sku);

        // All sheet columns are preserved as plain text in original_data.
        $this->assertSame([
            'productid' => 'PID-1',
            'sku' => 'SKU-DUP',
            'name_en' => 'Shampoo A 223',
            'name_ar' => 'شامبو أ',
            'quantity' => '50',
            'measurement_unit' => 'ml',
            'description_en' => 'Desc en',
            'description_ar' => 'وصف',
            'short_description_en' => 'Short en',
            'short_description_ar' => 'Short ar',
            'MainImageLink' => 'https://cdn.example/ref1.webp',
        ], $first->original_data);

        // An existing product sharing a SKU with the workbook is also flagged,
        // never merged.
        $this->assertTrue($existing->fresh()->duplicate_sku);
        $this->assertSame(3, Product::count());

        // Starting or editing the mapping after start is rejected.
        $this->postJson("/api/imports/{$batchId}/start", ['limit' => 1])->assertStatus(422);
        $this->putJson("/api/imports/{$batchId}", [
            'column_mapping' => ['sku' => 'name_en'],
        ])->assertStatus(422);

        // Selecting specific sheet row numbers.
        $secondBatchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $this->postJson("/api/imports/{$secondBatchId}/start", [
            'row_numbers' => [4],
        ])->assertOk()
            ->assertJsonPath('selected_rows', 1);

        $this->assertDatabaseHas('products', [
            'import_batch_id' => $secondBatchId,
            'row_number' => 4,
            'productid' => 'PID-3',
            'size' => '100 ml',
        ]);

        // Limit larger than the sheet is rejected with a clear message.
        $thirdBatchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $this->postJson("/api/imports/{$thirdBatchId}/start", [
            'limit' => 99,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['limit']);

        // Missing/invalid uploads are rejected.
        $this->postJson('/api/imports', [])->assertStatus(422);
    }

    public function test_pause_and_resume_control_job_processing(): void
    {
        Queue::fake();

        $path = $this->makeWorkbook([
            ['PID-1', 'SKU-1', 'Product One', 'منتج واحد', '50', 'ml', '', '', '', '', ''],
            ['PID-2', 'SKU-2', 'Product Two', 'منتج اثنين', '50', 'ml', '', '', '', '', ''],
        ]);

        $batchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $this->postJson("/api/imports/{$batchId}/start", ['limit' => 2])
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_QUEUED);

        Queue::assertPushed(ProcessProductJob::class, 2);

        $this->postJson("/api/imports/{$batchId}/pause")
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_PAUSED);

        $batch = ImportBatch::findOrFail($batchId);
        $this->assertNotNull($batch->paused_at);

        // A queued job for a paused batch must not process the product.
        $product = Product::where('import_batch_id', $batchId)->orderBy('row_number')->firstOrFail();
        $job = new ProcessProductJob($product->id);
        app()->call([$job, 'handle']);
        $this->assertSame(Product::STATUS_PENDING, $product->fresh()->status);
        $this->assertSame(0, ApiUsage::count());
        $this->assertCount(0, $this->remover->calls);

        $this->postJson("/api/imports/{$batchId}/resume")
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_QUEUED)
            ->assertJsonPath('paused_at', null);

        Queue::assertPushed(ProcessProductJob::class, 4);

        // Resuming a batch that is not paused fails.
        $this->postJson("/api/imports/{$batchId}/resume")->assertStatus(422);

        // Pausing a completed batch fails.
        $batch->refresh();
        $batch->status = ImportBatch::STATUS_COMPLETED;
        $batch->save();

        $this->postJson("/api/imports/{$batchId}/pause")->assertStatus(422);
    }

    public function test_job_processes_product_end_to_end_with_mocked_apis(): void
    {
        config([
            'snapcode.serper.api_key' => 'test-serper-key',
            'snapcode.gemini.api_key' => 'test-gemini-key',
            'snapcode.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'snapcode.gemini.model' => 'gemini-3.8-flash',
            'snapcode.gemini.timeout' => 10,
            'snapcode.gemini.max_output_tokens' => 3000,
        ]);

        $candidateJpeg = ImageFixtures::jpeg(1000, 1000, 7);
        $referenceJpeg = ImageFixtures::jpeg(1000, 1000, 5);

        Http::fake(function (ClientRequest $request) use ($candidateJpeg, $referenceJpeg) {
            $url = $request->url();

            if (str_contains($url, 'google.serper.dev/search')) {
                return Http::response([
                    'organic' => [[
                        'title' => 'Sunsilk Shampoo Shine 360ml',
                        'link' => 'https://shop.example/sunsilk',
                        'snippet' => 'Sunsilk Shampoo Shine 360 ml bottle.',
                        'position' => 1,
                    ]],
                    'credits' => 1,
                ], 200);
            }

            if (str_contains($url, 'google.serper.dev/images')) {
                return Http::response([
                    'images' => [[
                        'title' => 'Sunsilk bottle',
                        'imageUrl' => 'https://cdn.example/candidate.jpg',
                        'link' => 'https://shop.example/sunsilk',
                        'position' => 1,
                    ]],
                    'credits' => 1,
                ], 200);
            }

            if (str_contains($url, 'cdn.example/candidate.jpg')) {
                return Http::response($candidateJpeg, 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, 'cdn.example/ref.jpg')) {
                return Http::response($referenceJpeg, 200, ['Content-Type' => 'image/jpeg']);
            }

            if (str_contains($url, 'generativelanguage.googleapis.com')) {
                $payload = $request->data();
                $properties = $payload['generationConfig']['responseSchema']['properties'] ?? [];

                if (array_key_exists('images', $properties)) {
                    return $this->geminiResponse([
                        'images' => [[
                            'index' => 1,
                            'is_match' => true,
                            'confidence' => 0.92,
                            'reason' => 'Same bottle, label and size.',
                        ]],
                    ]);
                }

                return $this->geminiResponse([
                    'name_en' => 'Sunsilk Shampoo Shine 360 ml',
                    'name_ar' => 'شامبو صن سيلك شاين 360 مل',
                    'description_en' => 'A shampoo for shiny hair in a 360 ml bottle.',
                    'description_ar' => 'شامبو للشعر اللامع بحجم 360 مل.',
                    'short_description_en' => 'Shiny hair shampoo 360 ml.',
                    'short_description_ar' => 'شامبو لمعان الشعر 360 مل.',
                    'source_urls' => ['https://shop.example/sunsilk', 'https://invented.example/fake'],
                ]);
            }

            return Http::response('', 404);
        });
        Http::preventStrayRequests();

        $path = $this->makeWorkbook([
            ['PID-1', 'SKU-1', 'Sunsilk Shampoo Shine 360 ml', 'صن سيلك شامبو شاين', '360', 'ml', '', '', '', '', 'https://cdn.example/ref.jpg'],
        ]);

        $batchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $this->postJson("/api/imports/{$batchId}/start", ['limit' => 1])
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_COMPLETED)
            ->assertJsonPath('processed_rows', 1)
            ->assertJsonPath('needs_review_rows', 1)
            ->assertJsonPath('failed_rows', 0);

        $product = Product::where('import_batch_id', $batchId)->firstOrFail();

        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $product->status);
        $this->assertEquals(0.92, (float) $product->confidence);
        $this->assertStringContainsString('Same bottle, label and size.', (string) $product->match_reason);
        $this->assertStringNotContainsString('AI steps skipped', (string) $product->needs_review_reason);
        $this->assertNotNull($product->processed_at);
        $this->assertNotNull($product->text_generated_at);
        $this->assertSame(['https://shop.example/sunsilk'], $product->text_sources);

        $this->assertSame('Sunsilk Shampoo Shine 360 ml', $product->name_en);
        $this->assertSame('شامبو صن سيلك شاين 360 مل', $product->name_ar);
        $this->assertSame('A shampoo for shiny hair in a 360 ml bottle.', $product->description_en);
        $this->assertSame('شامبو للشعر اللامع بحجم 360 مل.', $product->description_ar);
        $this->assertSame('Shiny hair shampoo 360 ml.', $product->short_description_en);
        $this->assertSame('شامبو لمعان الشعر 360 مل.', $product->short_description_ar);
        // Original sheet values remain untouched.
        $this->assertSame('Sunsilk Shampoo Shine 360 ml', $product->original_data['name_en']);
        $this->assertSame('360', $product->original_data['quantity']);

        $images = $product->images()->get();
        $this->assertCount(1, $images);
        $image = $images[0];
        $this->assertSame(ProductImage::STATUS_PROCESSED, $image->status);
        $this->assertTrue($image->is_main);
        $this->assertFalse($image->needs_review);
        $this->assertEquals(0.92, (float) $image->match_confidence);
        $this->assertSame('Same bottle, label and size.', $image->match_reason);
        Storage::disk('public')->assertExists($image->processed_path);
        Storage::disk('public')->assertExists($image->original_path);

        $this->assertSame(1, ProductSource::where('product_id', $product->id)->where('url', 'https://shop.example/sunsilk')->count());

        $usage = ApiUsage::where('import_batch_id', $batchId)->get();
        $this->assertGreaterThan(0, $usage->count());
        $this->assertTrue($usage->contains(fn (ApiUsage $row) => $row->provider === 'serper' && $row->status === 'success'));
        $this->assertTrue($usage->contains(fn (ApiUsage $row) => $row->provider === 'gemini' && $row->operation === 'vision_match'));
        $this->assertTrue($usage->contains(fn (ApiUsage $row) => $row->provider === 'gemini' && $row->operation === 'product_text'));
        $this->assertTrue($usage->every(fn (ApiUsage $row) => (int) $row->import_batch_id === (int) $batchId));

        $detail = $this->getJson("/api/imports/{$batchId}")->assertOk()->json();
        $this->assertSame(1, $detail['progress']['done']);
        $this->assertSame(1, $detail['progress']['needs_review']);
        $this->assertSame(0, $detail['progress']['failed']);
        $this->assertGreaterThan(0, $detail['progress']['estimated_api_calls']);
        $this->assertGreaterThan(0, $detail['progress']['estimated_cost_usd']);
        $this->assertEquals(100, $detail['progress']['percent']);
        $this->assertSame($product->id, $detail['recent_products'][0]['id']);
        $this->assertNotNull($detail['finished_at']);

        // Rerunning a completed product is a no-op (no extra API calls or rows).
        $usageCount = ApiUsage::count();
        $sourcesCount = ProductSource::count();
        $imagesCount = ProductImage::count();
        $requests = count(Http::recorded());

        ProcessProductJob::dispatch($product->id);

        $this->assertSame($usageCount, ApiUsage::count());
        $this->assertSame($sourcesCount, ProductSource::count());
        $this->assertSame($imagesCount, ProductImage::count());
        $this->assertCount($requests, Http::recorded());
        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $product->fresh()->status);
    }

    public function test_job_without_gemini_key_keeps_search_and_image_results_for_review(): void
    {
        config([
            'snapcode.serper.api_key' => 'test-serper-key',
            'snapcode.gemini.api_key' => '',
        ]);

        $jpeg = ImageFixtures::jpeg(1000, 1000, 11);

        Http::fake(function (ClientRequest $request) use ($jpeg) {
            $url = $request->url();

            if (str_contains($url, 'google.serper.dev/search')) {
                return Http::response([
                    'organic' => [[
                        'title' => 'Hand cream',
                        'link' => 'https://shop.example/cream',
                        'snippet' => 'Hand cream 50 ml.',
                        'position' => 1,
                    ]],
                    'credits' => 1,
                ], 200);
            }

            if (str_contains($url, 'google.serper.dev/images')) {
                return Http::response([
                    'images' => [[
                        'title' => 'Hand cream',
                        'imageUrl' => 'https://cdn.example/cream.jpg',
                        'link' => 'https://shop.example/cream',
                        'position' => 1,
                    ]],
                    'credits' => 1,
                ], 200);
            }

            if (str_contains($url, 'cdn.example/cream.jpg')) {
                return Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']);
            }

            return Http::response('', 404);
        });
        Http::preventStrayRequests();

        $path = $this->makeWorkbook([
            ['PID-7', 'SKU-7', 'Hand Cream 50 ml', 'كريم يدين 50 مل', '50', 'ml', '', '', '', '', ''],
        ]);

        $batchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $this->postJson("/api/imports/{$batchId}/start", ['limit' => 1])
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_COMPLETED)
            ->assertJsonPath('needs_review_rows', 1)
            ->assertJsonPath('failed_rows', 0);

        $product = Product::where('import_batch_id', $batchId)->firstOrFail();

        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $product->status);
        $this->assertNull($product->confidence);
        $this->assertStringContainsString('AI steps skipped', (string) $product->needs_review_reason);
        $this->assertSame(1, $product->images()->where('status', ProductImage::STATUS_PROCESSED)->count());
        $this->assertSame(0, ApiUsage::where('provider', 'gemini')->count());
        // Original sheet text is preserved when no AI text was generated.
        $this->assertSame('Hand Cream 50 ml', $product->name_en);
        $this->assertSame('كريم يدين 50 مل', $product->name_ar);
        $this->assertNull($product->description_en);
    }

    public function test_job_marks_api_error_as_failed_with_api_error_flag(): void
    {
        config([
            'snapcode.serper.api_key' => 'test-serper-key',
            'snapcode.gemini.api_key' => '',
        ]);

        Http::fake([
            'https://google.serper.dev/*' => Http::response(['error' => 'provider down'], 500),
        ]);
        Http::preventStrayRequests();

        $path = $this->makeWorkbook([
            ['PID-8', 'SKU-8', 'Broken Search Product', 'منتج بحث فاشل', '50', 'ml', '', '', '', '', ''],
        ]);

        $batchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $this->postJson("/api/imports/{$batchId}/start", ['limit' => 1])
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_COMPLETED)
            ->assertJsonPath('failed_rows', 1)
            ->assertJsonPath('needs_review_rows', 0);

        $product = Product::where('import_batch_id', $batchId)->firstOrFail();

        $this->assertSame(Product::STATUS_FAILED, $product->status);
        $this->assertTrue($product->is_api_error);
        $this->assertNotNull($product->error_message);
        $this->assertStringContainsString('serper', strtolower((string) $product->error_message));
        // Existing sheet data is preserved.
        $this->assertSame('Broken Search Product', $product->name_en);
        $this->assertSame('منتج بحث فاشل', $product->name_ar);
        $this->assertSame(0, ProductImage::count());
        $this->assertSame(0, ProductSource::count());

        $detail = $this->getJson("/api/imports/{$batchId}")->assertOk()->json();
        $this->assertSame(1, $detail['progress']['failed']);
        $this->assertSame(0, $detail['progress']['not_found']);
        $this->assertSame(1, $detail['progress']['done']);
    }

    public function test_job_marks_no_results_as_not_found_without_api_error(): void
    {
        config([
            'snapcode.serper.api_key' => 'test-serper-key',
            'snapcode.gemini.api_key' => '',
        ]);

        Http::fake([
            'https://google.serper.dev/search' => Http::response(['organic' => [], 'credits' => 1], 200),
            'https://google.serper.dev/images' => Http::response(['images' => [], 'credits' => 1], 200),
        ]);
        Http::preventStrayRequests();

        $path = $this->makeWorkbook([
            ['PID-9', 'SKU-9', 'Unknown Product XYZ', 'منتج غير معروف', '50', 'ml', '', '', '', '', ''],
        ]);

        $batchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $this->postJson("/api/imports/{$batchId}/start", ['limit' => 1])
            ->assertOk()
            ->assertJsonPath('status', ImportBatch::STATUS_COMPLETED)
            ->assertJsonPath('processed_rows', 1)
            ->assertJsonPath('failed_rows', 0)
            ->assertJsonPath('needs_review_rows', 0);

        $product = Product::where('import_batch_id', $batchId)->firstOrFail();

        $this->assertSame(Product::STATUS_NOT_FOUND, $product->status);
        $this->assertFalse($product->is_api_error);
        $this->assertNull($product->error_message);
        $this->assertSame('Unknown Product XYZ', $product->name_en);
        $this->assertSame('منتج غير معروف', $product->name_ar);
        $this->assertSame(0, ProductImage::count());
        $this->assertGreaterThan(0, ApiUsage::where('import_batch_id', $batchId)->where('provider', 'serper')->where('status', 'success')->count());

        $detail = $this->getJson("/api/imports/{$batchId}")->assertOk()->json();
        $this->assertSame(1, $detail['progress']['not_found']);
        $this->assertSame(0, $detail['progress']['failed']);
        $this->assertSame(1, $detail['progress']['done']);
    }

    public function test_local_rate_limit_releases_job_and_retry_completes_without_duplicate_work(): void
    {
        config([
            'snapcode.serper.api_key' => 'test-serper-key',
            'snapcode.gemini.api_key' => '',
            'snapcode.rate_limits.serper_per_minute' => 1,
        ]);

        $jpeg = ImageFixtures::jpeg(1000, 1000, 19);
        $http = [];
        $searchRequests = 0;

        Http::fake(function (ClientRequest $request) use (&$http, &$searchRequests, $jpeg) {
            $url = $request->url();
            $http[$url] = ($http[$url] ?? 0) + 1;

            if (str_contains($url, 'google.serper.dev/search')) {
                $searchRequests++;

                return Http::response([
                    'organic' => [[
                        'title' => 'Rate limited shampoo',
                        'link' => 'https://shop.example/rate',
                        'snippet' => 'Shampoo 360 ml.',
                        'position' => 1,
                    ]],
                    'credits' => 1,
                ], 200);
            }

            if (str_contains($url, 'google.serper.dev/images')) {
                return Http::response([
                    'images' => [[
                        'title' => 'Rate limited shampoo',
                        'imageUrl' => 'https://cdn.example/rate.jpg',
                        'link' => 'https://shop.example/rate',
                        'position' => 1,
                    ]],
                    'credits' => 1,
                ], 200);
            }

            if (str_contains($url, 'cdn.example/rate.jpg')) {
                return Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']);
            }

            return Http::response('', 404);
        });
        Http::preventStrayRequests();

        $path = $this->makeWorkbook([
            ['PID-10', 'SKU-10', 'Rate Limited Shampoo 360 ml', 'شامبو محدود 360 مل', '360', 'ml', '', '', '', '', ''],
        ]);

        $batchId = $this->post('/api/imports', [
            'file' => $this->uploadedFile($path, 'products.xlsx'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        // First attempt: first web query is allowed, second hits the local
        // Serper limit -> the job is released, not failed.
        $this->postJson("/api/imports/{$batchId}/start", ['limit' => 1])->assertOk();

        $product = Product::where('import_batch_id', $batchId)->firstOrFail();
        $this->assertSame(Product::STATUS_PROCESSING, $product->status);
        $this->assertFalse($product->is_api_error);
        $this->assertNull($product->error_message);
        $this->assertSame(1, $searchRequests);
        $this->assertSame(0, ProductSource::count());
        $this->assertSame(0, ProductImage::count());

        $batch = ImportBatch::findOrFail($batchId);
        $this->assertSame(ImportBatch::STATUS_RUNNING, $batch->status);
        $this->assertSame(0, (int) $batch->processed_rows);
        $this->assertSame(1, Product::where('import_batch_id', $batchId)->where('status', Product::STATUS_PROCESSING)->count());
        $this->assertTrue(ApiUsage::where('import_batch_id', $batchId)->where('provider', 'serper')->where('status', 'error')->exists());

        // Retry after the window allows requests again: cached first query is
        // reused, the remaining queries/images run once and the product finishes.
        config(['snapcode.rate_limits.serper_per_minute' => 100]);
        ProcessProductJob::dispatch($product->id);

        $product->refresh();
        $batch->refresh();

        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $product->status);
        $this->assertStringContainsString('AI steps skipped', (string) $product->needs_review_reason);
        $this->assertSame(ImportBatch::STATUS_COMPLETED, $batch->status);
        $this->assertSame(1, (int) $batch->processed_rows);
        $this->assertSame(1, (int) $batch->needs_review_rows);
        $this->assertSame(1, ProductSource::where('product_id', $product->id)->count());
        $this->assertSame(1, $product->images()->where('status', ProductImage::STATUS_PROCESSED)->count());
        // 1 success (attempt 1) + 2 successes (attempt 2: web query #2 + images)
        $this->assertSame(3, ApiUsage::where('import_batch_id', $batchId)->where('provider', 'serper')->where('status', 'success')->count());
        $this->assertSame(2, $searchRequests, 'Cached web query from the first attempt must not be re-sent.');
        $this->assertSame(2, $http['https://google.serper.dev/search'] ?? 0);
        $this->assertSame(1, $http['https://google.serper.dev/images'] ?? 0);

        $detail = $this->getJson("/api/imports/{$batchId}")->assertOk()->json();
        $this->assertSame(1, $detail['progress']['needs_review']);
        $this->assertSame(0, $detail['progress']['failed']);
        $this->assertSame(1, $detail['progress']['done']);
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    private function makeWorkbook(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sheet1');

        $headers = [
            'productid', 'sku', 'name_en', 'name_ar', 'quantity', 'measurement_unit',
            'description_en', 'description_ar', 'short_description_en', 'short_description_ar', 'MainImageLink',
        ];

        foreach ($headers as $index => $header) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($index + 1).'1', $header, DataType::TYPE_STRING);
        }

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $sheet->setCellValueExplicit(
                    Coordinate::stringFromColumnIndex($columnIndex + 1).($rowIndex + 2),
                    $value,
                    DataType::TYPE_STRING
                );
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'snapcode_wb_');
        $this->tempFiles[] = $path;

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function uploadedFile(string $path, string $name): UploadedFile
    {
        return new UploadedFile(
            $path,
            $name,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    private function geminiResponse(array $data): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'candidates' => [[
                'content' => [
                    'role' => 'model',
                    'parts' => [['text' => json_encode($data, JSON_UNESCAPED_UNICODE)]],
                ],
                'finishReason' => 'STOP',
            ]],
        ], 200);
    }
}
