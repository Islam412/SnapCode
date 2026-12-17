<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Services\Http\HostResolver;
use App\Services\Images\Contracts\BackgroundRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBackgroundRemover;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImageFixtures;
use Tests\TestCase;

class ImageProcessingTest extends TestCase
{
    use RefreshDatabase;

    private FakeBackgroundRemover $remover;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        config([
            'snapcode.http.retry_delay_ms' => 0,
            'snapcode.http.connect_timeout' => 2,
            'snapcode.images.max_redirects' => 3,
            'snapcode.images.phash_max_distance' => 8,
            'snapcode.rembg.models' => ['birefnet-general', 'isnet-general-use'],
        ]);

        $this->app->instance(HostResolver::class, new FakeHostResolver([
            'cdn.example' => '93.184.216.34',
            'internal.test' => '192.168.1.10',
            'redirect.example' => '93.184.216.35',
        ]));

        $this->remover = new FakeBackgroundRemover;
        $this->app->instance(BackgroundRemover::class, $this->remover);
    }

    public function test_it_downloads_filters_dedupes_and_processes_candidate_images(): void
    {
        $big = ImageFixtures::jpeg(1200, 1000, 1);
        $small = ImageFixtures::jpeg(400, 300, 2);
        $corrupt = ImageFixtures::corrupt();

        Http::fake([
            'https://cdn.example/big.jpg' => Http::response($big, 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/small.jpg' => Http::response($small, 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/corrupt.jpg' => Http::response($corrupt, 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/dup.jpg' => Http::response($big, 200, ['Content-Type' => 'image/jpeg']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates([
            'https://cdn.example/big.jpg',
            'https://cdn.example/small.jpg',
            'https://cdn.example/corrupt.jpg',
            'https://cdn.example/dup.jpg',
        ]);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.candidates', 4)
            ->assertJsonPath('summary.processed', 1)
            ->assertJsonPath('summary.kept', 1)
            ->assertJsonPath('summary.flagged', 0)
            ->assertJsonPath('summary.rejected', 2)
            ->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('summary.models_used', ['birefnet-general']);

        $this->assertStringContainsString('Only 1 valid image(s) kept (minimum 3)', (string) $response->json('product.needs_review_reason'));
        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $response->json('product.status'));

        $images = collect($response->json('images'))->keyBy('source_url');

        $processed = $images['https://cdn.example/big.jpg'];
        $this->assertSame(ProductImage::STATUS_PROCESSED, $processed['status']);
        $this->assertSame(1200, $processed['width']);
        $this->assertSame(1000, $processed['height']);
        $this->assertTrue($processed['is_main']);
        $this->assertFalse($processed['needs_review']);
        $this->assertSame(16, strlen((string) $processed['phash']));
        $this->assertNotNull($processed['original_url']);
        $this->assertNotNull($processed['processed_url']);

        Storage::disk('public')->assertExists($processed['original_path']);
        Storage::disk('public')->assertExists($processed['processed_path']);

        $jpeg = Storage::disk('public')->get($processed['processed_path']);
        $info = getimagesizefromstring($jpeg);
        $this->assertSame(1200, $info[0]);
        $this->assertSame(1200, $info[1]);
        $this->assertSame(IMAGETYPE_JPEG, $info[2]);

        $gd = imagecreatefromstring($jpeg);
        $corner = imagecolorat($gd, 0, 0) & 0xFFFFFF;
        $this->assertSame(0xFFFFFF, $corner, 'Corners must be filled with pure white.');
        imagedestroy($gd);

        $smallImage = $images['https://cdn.example/small.jpg'];
        $this->assertSame(ProductImage::STATUS_REJECTED, $smallImage['status']);
        $this->assertStringContainsString('too_small', (string) $smallImage['rejection_reason']);
        $this->assertNull($smallImage['original_path']);

        $corruptImage = $images['https://cdn.example/corrupt.jpg'];
        $this->assertSame(ProductImage::STATUS_FAILED, $corruptImage['status']);
        $this->assertStringContainsString('corrupt_image', (string) $corruptImage['rejection_reason']);

        $dupImage = $images['https://cdn.example/dup.jpg'];
        $this->assertSame(ProductImage::STATUS_REJECTED, $dupImage['status']);
        $this->assertStringContainsString('duplicate_phash', (string) $dupImage['rejection_reason']);
        $this->assertNull($dupImage['original_path']);

        // Only the kept image's original file exists on disk.
        $allFiles = Storage::disk('public')->allFiles();
        $this->assertCount(2, $allFiles);

        $this->assertCount(1, $this->remover->calls);
        $this->assertSame('birefnet-general', $this->remover->calls[0]['model']);
    }

    public function test_it_never_upscales_smaller_sources_and_reruns_are_idempotent(): void
    {
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 3);
        Setting::setValue('image_min_long_side', 800);

        $source = ImageFixtures::jpeg(900, 900, 11);

        Http::fake([
            'https://cdn.example/only.jpg' => Http::response($source, 200, ['Content-Type' => 'image/jpeg']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates(['https://cdn.example/only.jpg']);

        $first = $this->postJson("/api/products/{$product->id}/images/process");
        $first->assertOk()
            ->assertJsonPath('summary.processed', 1)
            ->assertJsonPath('summary.kept', 1)
            ->assertJsonPath('summary.rejected', 0)
            ->assertJsonPath('summary.failed', 0)
            ->assertJsonPath('product.needs_review_reason', null);

        $image = $first->json('images.0');
        $this->assertSame(900, $image['width']);
        $this->assertSame(900, $image['height']);
        $this->assertTrue($image['is_main']);

        $jpeg = Storage::disk('public')->get($image['processed_path']);
        $info = getimagesizefromstring($jpeg);
        $this->assertSame(900, $info[0], 'Canvas must use the source size when smaller than 1200.');
        $this->assertSame(900, $info[1]);

        // Second run must not re-download or regenerate images.
        $second = $this->postJson("/api/products/{$product->id}/images/process");
        $second->assertOk()
            ->assertJsonPath('summary.candidates', 0)
            ->assertJsonPath('summary.processed', 0)
            ->assertJsonPath('summary.kept', 1)
            ->assertJsonPath('product.needs_review_reason', null);

        Http::assertSentCount(1);
        $this->assertSame(1, ProductImage::count());
        $this->assertCount(2, Storage::disk('public')->allFiles());
    }

    public function test_it_keeps_only_the_best_images_within_the_per_product_limit(): void
    {
        Setting::setValue('images_min_per_product', 2);
        Setting::setValue('images_max_per_product', 3);

        $urls = [];
        $fakes = [];

        foreach (range(10, 14) as $index => $seed) {
            $url = "https://cdn.example/img{$index}.jpg";
            $urls[] = $url;
            $fakes[$url] = Http::response(ImageFixtures::jpeg(900, 900, $seed), 200, ['Content-Type' => 'image/jpeg']);
        }

        Http::fake($fakes);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates($urls);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.candidates', 5)
            ->assertJsonPath('summary.processed', 5)
            ->assertJsonPath('summary.kept', 3)
            ->assertJsonPath('summary.rejected', 2)
            ->assertJsonPath('summary.failed', 0)
            ->assertJsonPath('product.needs_review_reason', null);

        $images = collect($response->json('images'));

        $processed = $images->where('status', ProductImage::STATUS_PROCESSED)->values();
        $this->assertCount(3, $processed);
        $this->assertSame([0, 1, 2], $processed->pluck('position')->all());
        $this->assertSame([true, false, false], $processed->pluck('is_main')->all());
        $this->assertCount(1, $images->where('is_main', true));

        $overLimit = $images->where('status', ProductImage::STATUS_REJECTED)->values();
        $this->assertCount(2, $overLimit);
        foreach ($overLimit as $rejected) {
            $this->assertStringContainsString('over_limit', (string) $rejected['rejection_reason']);
            $this->assertNull($rejected['original_path']);
            $this->assertNull($rejected['processed_path']);
            Storage::disk('public')->assertMissing("products/{$product->id}/original/{$rejected['id']}.jpg");
            Storage::disk('public')->assertMissing("products/{$product->id}/processed/{$rejected['id']}.jpg");
        }

        // 3 kept images x (original + processed) files.
        $this->assertCount(6, Storage::disk('public')->allFiles());
    }

    public function test_it_falls_back_to_the_second_rembg_model(): void
    {
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 1);
        $this->remover->failModels = ['birefnet-general'];

        Http::fake([
            'https://cdn.example/one.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 21), 200, ['Content-Type' => 'image/jpeg']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates(['https://cdn.example/one.jpg']);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.processed', 1)
            ->assertJsonPath('summary.failed', 0)
            ->assertJsonPath('summary.models_used', ['isnet-general-use']);

        $this->assertSame(['birefnet-general', 'isnet-general-use'], array_column($this->remover->calls, 'model'));
    }

    public function test_all_rembg_models_failing_marks_the_image_failed_and_needs_review(): void
    {
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 1);
        $this->remover->failModels = ['birefnet-general', 'isnet-general-use'];

        Http::fake([
            'https://cdn.example/one.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 22), 200, ['Content-Type' => 'image/jpeg']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates(['https://cdn.example/one.jpg']);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.processed', 0)
            ->assertJsonPath('summary.kept', 0)
            ->assertJsonPath('summary.failed', 1);

        $image = $response->json('images.0');
        $this->assertSame(ProductImage::STATUS_FAILED, $image['status']);
        $this->assertStringContainsString('rembg_failed', (string) $image['rejection_reason']);
        $this->assertNull($image['original_path']);
        $this->assertNull($image['processed_path']);

        $reason = (string) $response->json('product.needs_review_reason');
        $this->assertStringContainsString('Only 0 valid image(s) kept', $reason);
        $this->assertStringContainsString('1 image(s) failed', $reason);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(['birefnet-general', 'isnet-general-use'], array_column($this->remover->calls, 'model'));
    }

    public function test_a_rerun_retries_previously_failed_images(): void
    {
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 1);
        $this->remover->failModels = ['birefnet-general', 'isnet-general-use'];

        Http::fake([
            'https://cdn.example/one.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 23), 200, ['Content-Type' => 'image/jpeg']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates(['https://cdn.example/one.jpg']);

        $this->postJson("/api/products/{$product->id}/images/process")
            ->assertOk()
            ->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('summary.kept', 0);

        // Once rembg works again, a rerun must pick the failed image up.
        $this->remover->failModels = [];

        $this->postJson("/api/products/{$product->id}/images/process")
            ->assertOk()
            ->assertJsonPath('summary.candidates', 1)
            ->assertJsonPath('summary.processed', 1)
            ->assertJsonPath('summary.kept', 1)
            ->assertJsonPath('summary.failed', 0)
            ->assertJsonPath('images.0.status', ProductImage::STATUS_PROCESSED)
            ->assertJsonPath('images.0.is_main', true);
    }

    public function test_it_flags_bad_cutouts_for_review(): void
    {
        $this->remover->modeSequence = ['opaque', 'white', 'empty'];

        Http::fake([
            'https://cdn.example/opaque.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 31), 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/white.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 32), 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/empty.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 33), 200, ['Content-Type' => 'image/jpeg']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates([
            'https://cdn.example/opaque.jpg',
            'https://cdn.example/white.jpg',
            'https://cdn.example/empty.jpg',
        ]);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.processed', 3)
            ->assertJsonPath('summary.kept', 3)
            ->assertJsonPath('summary.flagged', 3);

        $images = collect($response->json('images'))->keyBy('source_url');

        $this->assertTrue($images['https://cdn.example/opaque.jpg']['needs_review']);
        $this->assertStringContainsString('cutout_bg_not_removed', (string) $images['https://cdn.example/opaque.jpg']['review_note']);

        $this->assertTrue($images['https://cdn.example/white.jpg']['needs_review']);
        $this->assertStringContainsString('possible_white_product', (string) $images['https://cdn.example/white.jpg']['review_note']);

        $this->assertTrue($images['https://cdn.example/empty.jpg']['needs_review']);
        $this->assertStringContainsString('cutout_empty', (string) $images['https://cdn.example/empty.jpg']['review_note']);

        $this->assertStringContainsString('3 image(s) flagged for review', (string) $response->json('product.needs_review_reason'));
    }

    public function test_it_blocks_private_internal_urls_and_unsafe_redirects(): void
    {
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 5);

        Http::fake([
            'https://cdn.example/ok.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 41), 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/redirect.jpg' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates([
            'http://127.0.0.1/a.jpg',
            'http://localhost/b.jpg',
            'https://internal.test/c.jpg',
            'https://cdn.example/ok.jpg',
            'https://cdn.example/redirect.jpg',
        ]);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.candidates', 5)
            ->assertJsonPath('summary.processed', 1)
            ->assertJsonPath('summary.kept', 1)
            ->assertJsonPath('summary.failed', 4);

        $images = collect($response->json('images'))->keyBy('source_url');

        foreach ([
            'http://127.0.0.1/a.jpg',
            'http://localhost/b.jpg',
            'https://internal.test/c.jpg',
            'https://cdn.example/redirect.jpg',
        ] as $blockedUrl) {
            $this->assertSame(ProductImage::STATUS_FAILED, $images[$blockedUrl]['status']);
            $this->assertStringContainsString('download_unsafe_url', (string) $images[$blockedUrl]['rejection_reason']);
        }

        $this->assertSame(ProductImage::STATUS_PROCESSED, $images['https://cdn.example/ok.jpg']['status']);

        Http::assertSentCount(2);
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '127.0.0.1')
            || str_contains($request->url(), 'localhost')
            || str_contains($request->url(), 'internal.test')
            || str_contains($request->url(), '169.254.169.254'));
    }

    public function test_downloads_retry_transient_errors_and_reject_non_image_content(): void
    {
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 2);
        config(['snapcode.images.download_retries' => 2]);

        Http::fake([
            'https://cdn.example/retry.jpg' => Http::sequence()
                ->push('server error', 500)
                ->push(ImageFixtures::jpeg(1000, 1000, 51), 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/html.jpg' => Http::response('<html>not an image</html>', 200, ['Content-Type' => 'text/html']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates([
            'https://cdn.example/retry.jpg',
            'https://cdn.example/html.jpg',
        ]);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.processed', 1)
            ->assertJsonPath('summary.kept', 1)
            ->assertJsonPath('summary.failed', 1);

        $images = collect($response->json('images'))->keyBy('source_url');
        $this->assertSame(ProductImage::STATUS_PROCESSED, $images['https://cdn.example/retry.jpg']['status']);
        $this->assertSame(ProductImage::STATUS_FAILED, $images['https://cdn.example/html.jpg']['status']);
        $this->assertStringContainsString('download_unexpected_content_type', (string) $images['https://cdn.example/html.jpg']['rejection_reason']);

        Http::assertSentCount(3);
    }

    public function test_it_processes_at_most_the_configured_max_candidates(): void
    {
        Setting::setValue('images_min_per_product', 1);
        Setting::setValue('images_max_per_product', 5);
        Setting::setValue('image_max_candidates', 2);

        Http::fake([
            'https://cdn.example/a.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 61), 200, ['Content-Type' => 'image/jpeg']),
            'https://cdn.example/b.jpg' => Http::response(ImageFixtures::jpeg(1000, 1000, 62), 200, ['Content-Type' => 'image/jpeg']),
        ]);
        Http::preventStrayRequests();

        $product = $this->makeProductWithCandidates([
            'https://cdn.example/a.jpg',
            'https://cdn.example/b.jpg',
            'https://cdn.example/c.jpg',
        ]);

        $response = $this->postJson("/api/products/{$product->id}/images/process");

        $response->assertOk()
            ->assertJsonPath('summary.candidates', 2)
            ->assertJsonPath('summary.processed', 2)
            ->assertJsonPath('summary.kept', 2);

        $images = collect($response->json('images'))->keyBy('source_url');
        $this->assertSame(ProductImage::STATUS_PROCESSED, $images['https://cdn.example/a.jpg']['status']);
        $this->assertSame(ProductImage::STATUS_PROCESSED, $images['https://cdn.example/b.jpg']['status']);
        $this->assertSame(ProductImage::STATUS_CANDIDATE, $images['https://cdn.example/c.jpg']['status']);
        $this->assertCount(2, $this->remover->calls);
    }

    public function test_processing_a_product_without_candidates_returns_validation_error(): void
    {
        $product = Product::create([
            'name_en' => 'No images product',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ]);

        $this->postJson("/api/products/{$product->id}/images/process")
            ->assertStatus(422)
            ->assertJsonPath('message', 'مفيش صور مرشحة للمنتج ده. اعمل بحث الأول عشان نجيب صور مرشحة.');
    }

    /**
     * @param  array<int, string>  $urls
     */
    private function makeProductWithCandidates(array $urls): Product
    {
        $product = Product::create([
            'name_en' => 'Test Product',
            'name_ar' => 'منتج اختبار',
            'status' => Product::STATUS_NEEDS_REVIEW,
            'is_api_error' => false,
        ]);

        foreach ($urls as $index => $url) {
            ProductImage::create([
                'product_id' => $product->id,
                'provider' => 'serper',
                'source_url' => $url,
                'title' => 'Candidate '.($index + 1),
                'position' => $index,
                'is_main' => $index === 0,
                'status' => ProductImage::STATUS_CANDIDATE,
            ]);
        }

        return $product;
    }
}
