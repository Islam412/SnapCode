<?php

namespace Tests\Feature;

use App\Models\ApiUsage;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductSource;
use App\Models\SearchCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'snapcode.http.retries' => 3,
            'snapcode.http.retry_delay_ms' => 0,
            'snapcode.rate_limits.openfacts_per_minute' => 100,
            'snapcode.rate_limits.serper_per_minute' => 100,
            'snapcode.serper.api_key' => '',
        ]);
    }

    public function test_it_finds_a_product_by_exact_barcode_in_open_beauty_facts(): void
    {
        Http::fake([
            'https://world.openbeautyfacts.org/*' => Http::response([
                'code' => '3560070791460',
                'status' => 'success',
                'product' => [
                    'code' => '3560070791460',
                    'product_name' => 'Solution dentaire active anti-plaque',
                    'brands' => 'Carrefour',
                    'quantity' => '500 ml',
                    'image_front_url' => 'https://images.openbeautyfacts.org/images/products/356/007/079/1460/front_fr.10.400.jpg',
                    'image_url' => 'https://images.openbeautyfacts.org/images/products/356/007/079/1460/front_fr.10.400.jpg',
                    'image_ingredients_url' => 'https://images.openbeautyfacts.org/images/products/356/007/079/1460/ingredients_fr.9.400.jpg',
                ],
            ], 200),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', ['barcode' => '3560070791460']);

        $response->assertOk()
            ->assertJsonPath('barcode_match.provider', 'openbeautyfacts')
            ->assertJsonPath('barcode_match.fields.product_name', 'Solution dentaire active anti-plaque')
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW)
            ->assertJsonPath('product.name_en', 'Solution dentaire active anti-plaque')
            ->assertJsonPath('product.brand', 'Carrefour')
            ->assertJsonPath('product.size', '500 ml')
            ->assertJsonPath('product.is_api_error', false)
            ->assertJsonPath('api_calls', 1)
            ->assertJsonPath('cache_hits', 0)
            ->assertJsonPath('api_errors', []);

        $this->assertEquals(1.0, (float) $response->json('product.confidence'));

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => str_contains($request->url(), '/api/v3/product/3560070791460.json')
            && str_contains($request->url(), 'fields='));

        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_sources', 1);
        $this->assertDatabaseHas('product_sources', [
            'provider' => 'openbeautyfacts',
            'source_type' => 'barcode_db',
        ]);
        // The front and main image URLs are identical, so only one candidate is stored.
        $this->assertDatabaseCount('product_images', 1);
        $this->assertDatabaseHas('product_images', [
            'provider' => 'openbeautyfacts',
            'source_url' => 'https://images.openbeautyfacts.org/images/products/356/007/079/1460/front_fr.10.full.jpg',
            'status' => ProductImage::STATUS_CANDIDATE,
            'is_main' => true,
        ]);
        $this->assertDatabaseCount('api_usages', 1);
        $this->assertDatabaseHas('api_usages', [
            'provider' => 'openbeautyfacts',
            'operation' => 'barcode_lookup',
            'status' => 'success',
            'http_status' => 200,
        ]);
    }

    public function test_it_falls_back_across_open_facts_providers_and_rejects_mismatched_barcodes(): void
    {
        Http::fake([
            'https://world.openbeautyfacts.org/*' => Http::response(['status' => 'failure'], 404),
            'https://world.openfoodfacts.org/*' => Http::response([
                'code' => '3560070791461',
                'status' => 'success',
                'product' => [
                    'code' => '3560070791461',
                    'product_name' => 'Wrong product',
                    'brands' => 'Wrong brand',
                ],
            ], 200),
            'https://world.openproductsfacts.org/*' => Http::response([
                'code' => '3560070791460',
                'status' => 'success',
                'product' => [
                    'code' => '3560070791460',
                    'product_name' => 'Right product',
                    'brands' => 'Right brand',
                ],
            ], 200),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', ['barcode' => '356-0070-791460']);

        $response->assertOk()
            ->assertJsonPath('barcode_match.provider', 'openproductsfacts')
            ->assertJsonPath('barcode_attempts.0.provider', 'openbeautyfacts')
            ->assertJsonPath('barcode_attempts.0.status', 'not_found')
            ->assertJsonPath('barcode_attempts.1.provider', 'openfoodfacts')
            ->assertJsonPath('barcode_attempts.1.status', 'mismatch')
            ->assertJsonPath('barcode_attempts.1.matched_code', '3560070791461')
            ->assertJsonPath('barcode_attempts.2.provider', 'openproductsfacts')
            ->assertJsonPath('barcode_attempts.2.status', 'found')
            ->assertJsonPath('product.name_en', 'Right product')
            ->assertJsonPath('product.brand', 'Right brand')
            ->assertJsonPath('api_calls', 3);

        Http::assertSentCount(3);
        $this->assertDatabaseHas('product_sources', [
            'provider' => 'openproductsfacts',
            'source_type' => 'barcode_db',
        ]);
    }

    public function test_barcode_mismatch_everywhere_with_empty_web_results_is_not_an_api_error(): void
    {
        config(['snapcode.serper.api_key' => 'test-serper-key']);

        Http::fake([
            'https://world.openbeautyfacts.org/*' => Http::response([
                'code' => '3560070791461',
                'status' => 'success',
                'product' => ['code' => '3560070791461', 'product_name' => 'Wrong'],
            ], 200),
            'https://world.openfoodfacts.org/*' => Http::response(['status' => 'failure'], 404),
            'https://world.openproductsfacts.org/*' => Http::response(['status' => 'failure'], 404),
            'https://google.serper.dev/search' => Http::response(['organic' => [], 'credits' => 1], 200),
            'https://google.serper.dev/images' => Http::response(['images' => [], 'credits' => 1], 200),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', ['barcode' => '3560070791460']);

        $response->assertOk()
            ->assertJsonPath('barcode_match', null)
            ->assertJsonPath('product.status', Product::STATUS_NOT_FOUND)
            ->assertJsonPath('product.is_api_error', false)
            ->assertJsonPath('product.error_message', null)
            ->assertJsonPath('web_results', [])
            ->assertJsonPath('image_candidates', []);

        $this->assertSame('mismatch', $response->json('barcode_attempts.0.status'));
        $this->assertDatabaseCount('product_sources', 0);
        $this->assertDatabaseCount('product_images', 0);
    }

    public function test_barcode_provider_errors_are_reported_as_api_errors(): void
    {
        config([
            'snapcode.http.retries' => 1,
            'snapcode.http.retry_delay_ms' => 0,
            // No Serper key configured: the web fallback must also report a missing key.
            'snapcode.serper.api_key' => '',
        ]);

        Http::fake([
            'https://world.openbeautyfacts.org/*' => Http::response(['message' => 'down'], 500),
            'https://world.openfoodfacts.org/*' => Http::response(['message' => 'down'], 500),
            'https://world.openproductsfacts.org/*' => Http::response(['message' => 'down'], 500),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', ['barcode' => '3560070791460']);

        $response->assertOk()
            ->assertJsonPath('product.status', Product::STATUS_FAILED)
            ->assertJsonPath('product.is_api_error', true)
            ->assertJsonPath('barcode_match', null);

        $errors = $response->json('api_errors');
        $this->assertNotEmpty($errors);
        $this->assertSame('server_error', $errors[0]['type']);
        $this->assertSame('openbeautyfacts', $errors[0]['provider']);
        $this->assertStringContainsString('openbeautyfacts barcode_lookup', $response->json('product.error_message'));
        $this->assertStringContainsString('HTTP 500', $response->json('product.error_message'));

        Http::assertSentCount(3);
        $this->assertDatabaseHas('api_usages', [
            'provider' => 'openbeautyfacts',
            'operation' => 'barcode_lookup',
            'status' => 'error',
            'http_status' => 500,
        ]);
    }

    public function test_name_search_uses_serper_web_and_images_and_strips_internal_codes(): void
    {
        config(['snapcode.serper.api_key' => 'test-serper-key']);

        Http::fake([
            'https://google.serper.dev/search' => Http::response([
                'organic' => [
                    ['title' => 'Product page 1', 'link' => 'https://shop.example/p1', 'snippet' => 'Snippet 1', 'position' => 1],
                    ['title' => 'Product page 2', 'link' => 'https://shop.example/p2', 'snippet' => 'Snippet 2', 'position' => 2],
                ],
                'knowledgeGraph' => [
                    'title' => 'Product KG',
                    'description' => 'KG description',
                    'website' => 'https://brand.example',
                ],
                'credits' => 1,
            ], 200),
            'https://google.serper.dev/images' => Http::response([
                'images' => [
                    [
                        'title' => 'Front image',
                        'imageUrl' => 'https://cdn.example/1.jpg',
                        'imageWidth' => 1200,
                        'imageHeight' => 1200,
                        'link' => 'https://shop.example/p1',
                        'source' => 'Shop',
                        'domain' => 'shop.example',
                        'position' => 1,
                    ],
                    [
                        'title' => 'Pack image',
                        'imageUrl' => 'https://cdn.example/2.jpg',
                        'link' => 'https://shop.example/p2',
                        'position' => 2,
                    ],
                ],
                'credits' => 1,
            ], 200),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', [
            'name_en' => 'Bionnex Perfederm Cracked Heel Cream 50 ml 534',
            'name_ar' => 'بايو نيكس كريم بيرفيديرم لتشققات الكعبين 50 مل 534',
            'brand' => 'Bionnex',
            'size' => '50 ml',
        ]);

        $response->assertOk()
            ->assertJsonPath('barcode_match', null)
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW)
            ->assertJsonPath('product.is_api_error', false)
            ->assertJsonPath('api_calls', 3)
            ->assertJsonPath('cache_hits', 0)
            ->assertJsonPath('api_errors', [])
            ->assertJsonCount(2, 'web_results')
            ->assertJsonCount(2, 'image_candidates')
            ->assertJsonPath('knowledge_graph.title', 'Product KG');

        $this->assertEqualsWithDelta(0.003, (float) $response->json('estimated_cost_usd'), 0.000001);

        Http::assertSentCount(3);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://google.serper.dev/search'
            && $request->hasHeader('X-API-KEY', 'test-serper-key')
            && $request['q'] === 'Bionnex Perfederm Cracked Heel Cream 50 ml'
            && $request['hl'] === 'en'
            && ! str_contains($request['q'], '534'));
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://google.serper.dev/search'
            && $request['hl'] === 'ar'
            && str_contains($request['q'], 'بايو نيكس')
            && ! str_contains($request['q'], '534'));
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://google.serper.dev/images'
            && $request['q'] === 'Bionnex Perfederm Cracked Heel Cream 50 ml'
            && (int) $request['num'] === 20);

        $this->assertDatabaseCount('product_sources', 3);
        $this->assertDatabaseCount('product_images', 2);
        $this->assertDatabaseHas('product_images', [
            'provider' => 'serper',
            'source_url' => 'https://cdn.example/1.jpg',
            'source_page_url' => 'https://shop.example/p1',
            'width' => 1200,
            'height' => 1200,
            'status' => ProductImage::STATUS_CANDIDATE,
        ]);

        $this->assertDatabaseCount('api_usages', 3);
        $this->assertSame(2, ApiUsage::where('operation', 'web_search')->count());
        $this->assertSame(1, ApiUsage::where('operation', 'image_search')->count());
        $this->assertEqualsWithDelta(0.001, (float) ApiUsage::first()->estimated_cost_usd, 0.000001);
    }

    public function test_rerunning_the_same_search_uses_cache_and_costs_nothing(): void
    {
        config(['snapcode.serper.api_key' => 'test-serper-key']);

        Http::fake([
            'https://google.serper.dev/search' => Http::response([
                'organic' => [
                    ['title' => 'Result', 'link' => 'https://shop.example/one', 'snippet' => 'Snippet', 'position' => 1],
                ],
                'credits' => 1,
            ], 200),
            'https://google.serper.dev/images' => Http::response([
                'images' => [
                    ['title' => 'Image', 'imageUrl' => 'https://cdn.example/one.jpg', 'link' => 'https://shop.example/one', 'position' => 1],
                ],
                'credits' => 1,
            ], 200),
        ]);
        Http::preventStrayRequests();

        $payload = ['name_en' => 'Sunsilk Shampoo Shine 360 ml'];

        $first = $this->postJson('/api/search', $payload);
        $first->assertOk()
            ->assertJsonPath('api_calls', 2)
            ->assertJsonPath('cache_hits', 0)
            ->assertJsonCount(1, 'web_results')
            ->assertJsonCount(1, 'image_candidates');
        $this->assertEqualsWithDelta(0.002, (float) $first->json('estimated_cost_usd'), 0.000001);

        $second = $this->postJson('/api/search', $payload);
        $second->assertOk()
            ->assertJsonPath('api_calls', 0)
            ->assertJsonPath('cache_hits', 2)
            ->assertJsonPath('product.status', Product::STATUS_NEEDS_REVIEW)
            ->assertJsonCount(1, 'web_results')
            ->assertJsonCount(1, 'image_candidates');
        $this->assertEqualsWithDelta(0.0, (float) $second->json('estimated_cost_usd'), 0.000001);

        Http::assertSentCount(2);
        $this->assertSame(2, SearchCache::count());
        $this->assertSame(2, ApiUsage::count());
        $this->assertSame(2, Product::count());
    }

    public function test_serper_server_errors_are_reported_as_api_errors_with_retries(): void
    {
        config([
            'snapcode.serper.api_key' => 'test-serper-key',
            'snapcode.http.retries' => 2,
            'snapcode.http.retry_delay_ms' => 0,
        ]);

        Http::fake([
            'https://google.serper.dev/*' => Http::response(['message' => 'Upstream failure'], 500),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', ['name_en' => 'Some Product']);

        $response->assertOk()
            ->assertJsonPath('product.status', Product::STATUS_FAILED)
            ->assertJsonPath('product.is_api_error', true)
            ->assertJsonPath('api_calls', 4);

        $this->assertStringContainsString('serper', (string) $response->json('product.error_message'));
        $this->assertStringContainsString('HTTP 500', (string) $response->json('product.error_message'));

        // 1 web query x 2 retries + 1 image query x 2 retries.
        Http::assertSentCount(4);
        $this->assertSame(2, ApiUsage::where('status', 'error')->count());
        $this->assertDatabaseHas('api_usages', [
            'provider' => 'serper',
            'operation' => 'web_search',
            'status' => 'error',
            'http_status' => 500,
            'request_count' => 2,
        ]);
    }

    public function test_serper_empty_results_are_reported_as_not_found_not_api_error(): void
    {
        config(['snapcode.serper.api_key' => 'test-serper-key']);

        Http::fake([
            'https://google.serper.dev/search' => Http::response(['organic' => [], 'credits' => 1], 200),
            'https://google.serper.dev/images' => Http::response(['images' => [], 'credits' => 1], 200),
        ]);
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', ['name_en' => 'Some Product']);

        $response->assertOk()
            ->assertJsonPath('product.status', Product::STATUS_NOT_FOUND)
            ->assertJsonPath('product.is_api_error', false)
            ->assertJsonPath('product.error_message', null)
            ->assertJsonPath('api_calls', 2);
    }

    public function test_missing_serper_key_is_an_api_error_without_sending_http_requests(): void
    {
        Http::preventStrayRequests();

        $response = $this->postJson('/api/search', ['name_en' => 'Some Product']);

        $response->assertOk()
            ->assertJsonPath('product.status', Product::STATUS_FAILED)
            ->assertJsonPath('product.is_api_error', true)
            ->assertJsonPath('api_errors.0.type', 'missing_key')
            ->assertJsonPath('api_errors.0.provider', 'serper')
            ->assertJsonPath('api_calls', 0);

        $this->assertStringContainsString('Serper API key is not configured', $response->json('product.error_message'));
        $this->assertDatabaseCount('product_sources', 0);
        $this->assertDatabaseCount('product_images', 0);
    }

    public function test_idempotency_key_returns_the_same_response_without_duplicate_calls(): void
    {
        config(['snapcode.serper.api_key' => 'test-serper-key']);

        Http::fake([
            'https://google.serper.dev/search' => Http::response(['organic' => [], 'credits' => 1], 200),
            'https://google.serper.dev/images' => Http::response(['images' => [], 'credits' => 1], 200),
        ]);
        Http::preventStrayRequests();

        $payload = ['name_en' => 'Idempotent Product'];

        $first = $this->withHeader('Idempotency-Key', 'key-123')->postJson('/api/search', $payload);
        $second = $this->withHeader('Idempotency-Key', 'key-123')->postJson('/api/search', $payload);

        $first->assertOk();
        $second->assertOk();
        $this->assertSame($first->json('product.id'), $second->json('product.id'));
        $this->assertSame(1, Product::count());
        Http::assertSentCount(2);
    }

    public function test_it_validates_barcode_and_requires_a_barcode_or_name(): void
    {
        Http::preventStrayRequests();

        $this->postJson('/api/search', ['barcode' => '3560070791461'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('barcode');

        $this->postJson('/api/search', ['barcode' => '12345'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('barcode');

        $this->postJson('/api/search', ['barcode' => 'not-a-barcode'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('barcode');

        $this->postJson('/api/search', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name_en');
    }

    public function test_it_normalizes_formatted_barcodes_before_lookup(): void
    {
        Http::fake([
            'https://world.openbeautyfacts.org/*' => Http::response([
                'code' => '3560070791460',
                'status' => 'success',
                'product' => [
                    'code' => '3560070791460',
                    'product_name' => 'Mouthwash',
                    'brands' => 'Carrefour',
                ],
            ], 200),
        ]);
        Http::preventStrayRequests();

        $this->postJson('/api/search', ['barcode' => '356 0070 79146-0'])
            ->assertOk()
            ->assertJsonPath('product.barcode', '3560070791460')
            ->assertJsonPath('barcode_match.provider', 'openbeautyfacts');

        $this->assertDatabaseHas('products', ['barcode' => '3560070791460']);
        $this->assertDatabaseCount('product_sources', 1);
        $this->assertSame(
            1,
            ProductSource::where('product_id', Product::first()->id)->count()
        );
    }
}
