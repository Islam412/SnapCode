<?php

namespace Tests\Feature;

use App\Models\ApiUsage;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSource;
use App\Services\Http\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImageFixtures;
use Tests\TestCase;

class ProductAiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        config([
            'snapcode.http.retries' => 2,
            'snapcode.http.retry_delay_ms' => 0,
            'snapcode.http.connect_timeout' => 2,
            'snapcode.gemini.api_key' => 'test-gemini-key',
            'snapcode.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'snapcode.gemini.model' => 'gemini-3.8-flash',
            'snapcode.gemini.timeout' => 10,
            'snapcode.gemini.max_output_tokens' => 3000,
            'snapcode.rate_limits.gemini_per_minute' => 100,
            'snapcode.vision.max_images' => 5,
            'snapcode.vision.match_threshold' => 0.85,
            'snapcode.text.max_sources' => 12,
            'snapcode.text.max_source_chars' => 600,
        ]);

        $this->app->instance(HostResolver::class, new FakeHostResolver([
            'cdn.example' => '93.184.216.34',
        ]));
    }

    public function test_vision_verify_matches_images_with_reference_and_uses_cache_on_rerun(): void
    {
        $product = $this->makeProduct(['reference_image_url' => 'https://cdn.example/ref.jpg']);
        $this->addProcessedImage($product, 0, true, 1);
        $this->addProcessedImage($product, 1, false, 2);

        $geminiRequests = 0;
        Http::fake(function (ClientRequest $request) use (&$geminiRequests) {
            if (str_starts_with($request->url(), 'https://cdn.example/')) {
                return Http::response(ImageFixtures::jpeg(900, 900, 9), 200, ['Content-Type' => 'image/jpeg']);
            }

            $geminiRequests++;

            return $this->geminiResponse([
                'images' => [
                    ['index' => 1, 'is_match' => true, 'confidence' => 0.93, 'reason' => 'Same brand and shade.'],
                    ['index' => 2, 'is_match' => true, 'confidence' => 0.88, 'reason' => 'Same product, slight angle difference.'],
                ],
            ]);
        });
        Http::preventStrayRequests();

        $response = $this->postJson("/api/products/{$product->id}/verify-images", [
            'reference_image_url' => 'https://cdn.example/ref.jpg',
        ]);

        $response->assertOk()
            ->assertJsonPath('summary.checked', 2)
            ->assertJsonPath('summary.matched', 2)
            ->assertJsonPath('summary.flagged', 0)
            ->assertJsonPath('summary.reference_used', true)
            ->assertJsonPath('summary.confidence', 0.93)
            ->assertJsonPath('summary.model', 'gemini-3.8-flash')
            ->assertJsonPath('summary.cached', false)
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW)
            ->assertJsonPath('product.confidence', 0.93);

        $this->assertEquals(0.93, (float) $response->json('product.confidence'));
        $this->assertStringContainsString('Vision (gemini-3.8-flash)', (string) $response->json('product.match_reason'));
        $this->assertStringContainsString('Same brand and shade.', (string) $response->json('product.match_reason'));

        $images = $product->images()->get();
        $this->assertEquals(0.93, (float) $images[0]->match_confidence);
        $this->assertEquals(0.88, (float) $images[1]->match_confidence);
        $this->assertSame('Same brand and shade.', $images[0]->match_reason);
        $this->assertFalse($images[0]->needs_review);
        $this->assertFalse($images[1]->needs_review);

        $this->assertDatabaseHas('api_usages', [
            'product_id' => $product->id,
            'provider' => 'gemini',
            'operation' => 'vision_match',
            'status' => 'success',
            'http_status' => 200,
        ]);

        $geminiRequest = $this->sentGeminiRequests()[0];
        $this->assertStringContainsString('/models/gemini-3.8-flash:generateContent', $geminiRequest->url());
        $this->assertSame('test-gemini-key', $geminiRequest->header('x-goog-api-key')[0] ?? null);

        $payload = $geminiRequest->data();
        $this->assertSame('application/json', $payload['generationConfig']['responseMimeType'] ?? null);
        $this->assertArrayHasKey('responseSchema', $payload['generationConfig']);
        $this->assertArrayHasKey('images', $payload['generationConfig']['responseSchema']['properties']);

        $parts = $payload['contents'][0]['parts'];
        $inlineCount = count(array_filter($parts, fn ($part) => isset($part['inline_data'])));
        // 1 reference image + 2 candidate images.
        $this->assertSame(3, $inlineCount);
        $this->assertStringContainsString('reference image', strtolower($parts[0]['text']));

        // Rerun: the Gemini call is served from cache; only the reference image is re-downloaded.
        $second = $this->postJson("/api/products/{$product->id}/verify-images", [
            'reference_image_url' => 'https://cdn.example/ref.jpg',
        ]);

        $second->assertOk()
            ->assertJsonPath('summary.cached', true)
            ->assertJsonPath('summary.confidence', 0.93);

        $this->assertSame(1, $geminiRequests);
        $this->assertSame(1, ApiUsage::where('provider', 'gemini')->where('operation', 'vision_match')->count());
    }

    public function test_vision_flags_low_confidence_and_mismatched_images_for_review(): void
    {
        $product = $this->makeProduct(['reference_image_url' => 'http://127.0.0.1/secret.jpg']);
        $this->addProcessedImage($product, 0, true, 3);
        $this->addProcessedImage($product, 1, false, 4);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => $this->geminiResponse([
                'images' => [
                    ['index' => 1, 'is_match' => true, 'confidence' => 0.62, 'reason' => 'Shade looks slightly different.'],
                    ['index' => 2, 'is_match' => false, 'confidence' => 0.95, 'reason' => 'Different product line.'],
                ],
            ]),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson("/api/products/{$product->id}/verify-images");

        $response->assertOk()
            ->assertJsonPath('summary.checked', 2)
            ->assertJsonPath('summary.matched', 0)
            ->assertJsonPath('summary.flagged', 2)
            ->assertJsonPath('summary.reference_used', false)
            ->assertJsonPath('summary.confidence', 0.95)
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW);

        $reason = (string) $response->json('product.needs_review_reason');
        $this->assertStringContainsString('Vision check', $reason);
        $this->assertStringContainsString('Different product line.', $reason);

        $images = $product->images()->get();
        $this->assertTrue($images[0]->needs_review);
        $this->assertTrue($images[1]->needs_review);
        $this->assertEquals(0.62, (float) $images[0]->match_confidence);

        // The internal reference URL was rejected by the SSRF guard, so only the
        // two candidate images were sent to Gemini (no HTTP fetch of the reference).
        $payload = $this->sentGeminiRequests()[0]->data();
        $parts = $payload['contents'][0]['parts'];
        $this->assertSame(2, count(array_filter($parts, fn ($part) => isset($part['inline_data']))));
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '127.0.0.1'));
    }

    public function test_vision_requires_processed_images_and_valid_reference_url(): void
    {
        $product = $this->makeProduct();
        ProductImage::create([
            'product_id' => $product->id,
            'provider' => 'serper',
            'source_url' => 'https://cdn.example/candidate.jpg',
            'position' => 0,
            'status' => ProductImage::STATUS_CANDIDATE,
        ]);

        Http::fake();
        Http::preventStrayRequests();

        $this->postJson("/api/products/{$product->id}/verify-images")
            ->assertStatus(422)
            ->assertJsonValidationErrors('images');

        $this->postJson("/api/products/{$product->id}/verify-images", [
            'reference_image_url' => 'ftp://example.com/ref.jpg',
        ])->assertStatus(422)->assertJsonValidationErrors('reference_image_url');
    }

    public function test_vision_with_missing_gemini_key_returns_clear_arabic_error(): void
    {
        config(['snapcode.gemini.api_key' => '']);

        $product = $this->makeProduct();
        $this->addProcessedImage($product, 0, true, 5);

        Http::fake();
        Http::preventStrayRequests();

        $response = $this->postJson("/api/products/{$product->id}/verify-images");

        $response->assertStatus(422)
            ->assertJsonPath('error.type', 'missing_key')
            ->assertJsonPath('error.provider', 'gemini');

        $this->assertStringContainsString('Gemini', (string) $response->json('message'));

        $image = $product->images()->first();
        $this->assertNull($image->match_confidence);
        $this->assertNull($product->fresh()->confidence);
    }

    public function test_vision_invalid_json_response_keeps_data_unchanged_and_returns_error(): void
    {
        $product = $this->makeProduct(['confidence' => 0.5, 'match_reason' => 'Old reason']);
        $this->addProcessedImage($product, 0, true, 6);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'not valid json']]],
                    'finishReason' => 'STOP',
                ]],
            ], 200),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson("/api/products/{$product->id}/verify-images");

        $response->assertStatus(502)
            ->assertJsonPath('error.type', 'invalid_response');

        $this->assertStringContainsString('Gemini', (string) $response->json('message'));

        $product->refresh();
        $this->assertEquals(0.5, (float) $product->confidence);
        $this->assertSame('Old reason', $product->match_reason);
        $this->assertNull($product->images()->first()->match_confidence);
        $this->assertDatabaseHas('api_usages', [
            'provider' => 'gemini',
            'operation' => 'vision_match',
            'status' => 'error',
        ]);
    }

    public function test_generate_text_saves_bilingual_fields_sources_and_drops_invented_urls(): void
    {
        $product = $this->makeProduct([
            'brand' => 'Bionnex',
            'line' => 'Perfederm',
            'variant' => '50 ml',
            'size' => '50 ml',
            'name_en' => 'Old English name',
            'name_ar' => 'Old Arabic name',
        ]);

        ProductSource::create([
            'product_id' => $product->id,
            'url' => 'https://shop.example/product',
            'title' => 'Bionnex Perfederm Cracked Heel Cream',
            'provider' => 'serper',
            'source_type' => 'web',
            'snippet' => 'Perfederm cream for cracked heels, 50 ml tube. Contains urea.',
            'fetched_at' => now(),
        ]);
        ProductSource::create([
            'product_id' => $product->id,
            'url' => 'https://blog.example/review',
            'title' => 'Review',
            'provider' => 'serper',
            'source_type' => 'web',
            'snippet' => 'Heel care cream.',
            'fetched_at' => now(),
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => $this->geminiResponse([
                'name_en' => 'Bionnex Perfederm Cracked Heel Cream 50 ml',
                'name_ar' => 'بايو نيكس بيرفيديرم كريم لتشققات الكعبين 50 مل',
                'description_en' => 'Perfederm cream for cracked heels in a 50 ml tube.',
                'description_ar' => 'كريم بيرفيديرم لتشققات الكعبين في أنبوبة 50 مل.',
                'short_description_en' => 'Heel care cream, 50 ml.',
                'short_description_ar' => 'كريم للعناية بالكعب، 50 مل.',
                'source_urls' => ['https://shop.example/product', 'https://invented.example/fake'],
            ]),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson("/api/products/{$product->id}/generate-text");

        $response->assertOk()
            ->assertJsonPath('summary.model', 'gemini-3.8-flash')
            ->assertJsonPath('summary.cached', false)
            ->assertJsonPath('summary.complete', true)
            ->assertJsonPath('summary.sources_provided', 2)
            ->assertJsonPath('summary.sources_used', 1)
            ->assertJsonPath('product.name_en', 'Bionnex Perfederm Cracked Heel Cream 50 ml')
            ->assertJsonPath('product.name_ar', 'بايو نيكس بيرفيديرم كريم لتشققات الكعبين 50 مل')
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW);

        $this->assertEqualsCanonicalizing([
            'name_en',
            'name_ar',
            'description_en',
            'description_ar',
            'short_description_en',
            'short_description_ar',
        ], $response->json('summary.updated_fields'));

        $product->refresh();
        $this->assertSame('Perfederm cream for cracked heels in a 50 ml tube.', $product->description_en);
        $this->assertSame('كريم بيرفيديرم لتشققات الكعبين في أنبوبة 50 مل.', $product->description_ar);
        $this->assertSame('Heel care cream, 50 ml.', $product->short_description_en);
        $this->assertSame('كريم للعناية بالكعب، 50 مل.', $product->short_description_ar);
        $this->assertSame(['https://shop.example/product'], $product->text_sources);
        $this->assertNotNull($product->text_generated_at);

        // Only the provided source is reported as used; the invented URL is dropped.
        $this->assertCount(1, $response->json('sources'));
        $this->assertSame('https://shop.example/product', $response->json('sources.0.url'));
        $this->assertDatabaseCount('product_sources', 2);

        $this->assertDatabaseHas('api_usages', [
            'product_id' => $product->id,
            'provider' => 'gemini',
            'operation' => 'product_text',
            'status' => 'success',
        ]);

        $request = $this->sentGeminiRequests()[0];
        $this->assertSame('test-gemini-key', $request->header('x-goog-api-key')[0] ?? null);
        $payload = $request->data();
        $this->assertSame('application/json', $payload['generationConfig']['responseMimeType'] ?? null);
        $this->assertArrayHasKey('name_ar', $payload['generationConfig']['responseSchema']['properties']);
        $prompt = $payload['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString('https://shop.example/product', $prompt);
        $this->assertStringContainsString('Bionnex', $prompt);
        $this->assertStringContainsString('do not invent', strtolower($prompt));

        // Rerun is cached: no second Gemini call and no duplicate usage record.
        $second = $this->postJson("/api/products/{$product->id}/generate-text");
        $second->assertOk()->assertJsonPath('summary.cached', true);
        $this->assertSame(1, ApiUsage::where('provider', 'gemini')->where('operation', 'product_text')->count());
        $this->assertCount(1, $this->sentGeminiRequests());
    }

    public function test_generate_text_empty_result_never_overwrites_existing_data(): void
    {
        $product = $this->makeProduct([
            'brand' => 'Bionnex',
            'name_en' => 'Keep English',
            'name_ar' => 'احتفظ بالعربي',
            'description_en' => 'Keep description',
        ]);

        ProductSource::create([
            'product_id' => $product->id,
            'url' => 'https://shop.example/product',
            'title' => 'Product',
            'provider' => 'serper',
            'source_type' => 'web',
            'snippet' => 'Some text.',
            'fetched_at' => now(),
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => $this->geminiResponse([
                'name_en' => '   ',
                'name_ar' => '',
                'description_en' => '',
                'description_ar' => '',
                'short_description_en' => '',
                'short_description_ar' => '',
                'source_urls' => [],
            ]),
        ]);
        Http::preventStrayRequests();

        $this->postJson("/api/products/{$product->id}/generate-text")
            ->assertStatus(422)
            ->assertJsonValidationErrors('text');

        $product->refresh();
        $this->assertSame('Keep English', $product->name_en);
        $this->assertSame('احتفظ بالعربي', $product->name_ar);
        $this->assertSame('Keep description', $product->description_en);
        $this->assertSame(Product::STATUS_NEEDS_REVIEW, $product->status);
        $this->assertNull($product->text_sources);
        $this->assertNull($product->text_generated_at);
    }

    public function test_generate_text_keeps_existing_missing_name_and_flags_incomplete(): void
    {
        $product = $this->makeProduct([
            'brand' => 'Bionnex',
            'name_en' => 'Existing EN',
            'name_ar' => 'الاسم العربي القديم',
        ]);

        ProductSource::create([
            'product_id' => $product->id,
            'url' => 'https://shop.example/product',
            'title' => 'Product',
            'provider' => 'serper',
            'source_type' => 'web',
            'snippet' => 'Some text.',
            'fetched_at' => now(),
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => $this->geminiResponse([
                'name_en' => 'Bionnex New English Name',
                'name_ar' => '',
                'description_en' => 'A short description.',
                'description_ar' => '',
                'short_description_en' => 'Short EN.',
                'short_description_ar' => '',
                'source_urls' => ['https://shop.example/product'],
            ]),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson("/api/products/{$product->id}/generate-text");

        $response->assertOk()
            ->assertJsonPath('summary.complete', false)
            ->assertJsonPath('product.name_en', 'Bionnex New English Name')
            ->assertJsonPath('product.name_ar', 'الاسم العربي القديم');

        $this->assertContains('name_ar', $response->json('summary.missing_fields'));
        $this->assertStringContainsString('missing name_ar', (string) $response->json('product.needs_review_reason'));
    }

    public function test_generate_text_without_facts_or_sources_returns_validation_error(): void
    {
        $product = Product::create(['status' => Product::STATUS_NOT_FOUND]);

        Http::fake();
        Http::preventStrayRequests();

        $this->postJson("/api/products/{$product->id}/generate-text")
            ->assertStatus(422)
            ->assertJsonValidationErrors('product');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeProduct(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'barcode' => '3560070791460',
            'name_en' => 'Bionnex Perfederm Cream',
            'name_ar' => 'كريم بايو نيكس',
            'brand' => 'Bionnex',
            'line' => 'Perfederm',
            'variant' => '50 ml',
            'size' => '50 ml',
            'status' => Product::STATUS_NEEDS_REVIEW,
        ], $attributes));
    }

    private function addProcessedImage(Product $product, int $position, bool $isMain, int $seed): ProductImage
    {
        $path = "products/{$product->id}/processed/{$position}.jpg";
        Storage::disk('public')->put($path, ImageFixtures::jpeg(600, 600, $seed));

        return ProductImage::create([
            'product_id' => $product->id,
            'provider' => 'serper',
            'source_url' => "https://cdn.example/image-{$position}.jpg",
            'title' => "Image {$position}",
            'processed_path' => $path,
            'width' => 600,
            'height' => 600,
            'position' => $position,
            'is_main' => $isMain,
            'status' => ProductImage::STATUS_PROCESSED,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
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

    /**
     * @return array<int, ClientRequest>
     */
    private function sentGeminiRequests(): array
    {
        return Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (ClientRequest $request) => str_contains($request->url(), 'generativelanguage.googleapis.com'))
            ->values()
            ->all();
    }
}
