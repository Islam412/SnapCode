<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\EnvFileWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Tests must not depend on keys present in the local .env file.
        config([
            'snapcode.serper.api_key' => '',
            'snapcode.gemini.api_key' => '',
        ]);
    }

    public function test_it_returns_default_settings_and_key_statuses(): void
    {
        $response = $this->getJson('/api/settings');

        $response->assertOk()
            ->assertJsonPath('settings.vision_match_threshold', 0.85)
            ->assertJsonPath('settings.images_min_per_product', 3)
            ->assertJsonPath('settings.images_max_per_product', 5)
            ->assertJsonPath('settings.image_max_candidates', 10)
            ->assertJsonPath('settings.image_disk', 'public')
            ->assertJsonPath('keys.serper_api_key.configured', false)
            ->assertJsonPath('keys.gemini_api_key.configured', false);
    }

    public function test_it_saves_non_secret_settings_to_database(): void
    {
        $response = $this->putJson('/api/settings', [
            'vision_match_threshold' => 0.9,
            'images_min_per_product' => 2,
            'images_max_per_product' => 4,
            'image_max_candidates' => 8,
            'image_min_long_side' => 1000,
            'image_output_size' => 1200,
            'image_padding_percent' => 6,
            'image_jpg_quality' => 90,
            'image_disk' => 'public',
            'image_public_base_url' => 'https://cdn.example.com/images',
            'gemini_model' => 'gemini-test-model',
        ]);

        $response->assertOk()
            ->assertJsonPath('settings.vision_match_threshold', 0.9)
            ->assertJsonPath('settings.images_max_per_product', 4)
            ->assertJsonPath('settings.image_public_base_url', 'https://cdn.example.com/images')
            ->assertJsonPath('settings.gemini_model', 'gemini-test-model');

        $this->assertSame(0.9, Setting::getValue('vision_match_threshold'));
        $this->assertSame('https://cdn.example.com/images', Setting::getValue('image_public_base_url'));

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('settings.vision_match_threshold', 0.9);
    }

    public function test_it_clears_a_nullable_setting_when_null_is_sent(): void
    {
        $this->putJson('/api/settings', [
            'image_public_base_url' => 'https://cdn.example.com/images',
        ])->assertOk()->assertJsonPath('settings.image_public_base_url', 'https://cdn.example.com/images');

        $this->putJson('/api/settings', [
            'image_public_base_url' => null,
        ])->assertOk()->assertJsonPath('settings.image_public_base_url', '');

        $this->assertSame('', Setting::getValue('image_public_base_url'));
    }

    public function test_it_rejects_min_greater_than_max_and_invalid_values(): void
    {
        $this->putJson('/api/settings', [
            'images_min_per_product' => 6,
            'images_max_per_product' => 4,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('images_min_per_product');

        $this->putJson('/api/settings', [
            'image_disk' => 'ftp',
            'image_public_base_url' => 'not-a-url',
            'vision_match_threshold' => 2,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['image_disk', 'image_public_base_url', 'vision_match_threshold']);
    }

    public function test_it_updates_api_keys_in_env_file_only_and_masks_them(): void
    {
        $envPath = tempnam(sys_get_temp_dir(), 'snapcode_env_');
        file_put_contents($envPath, "APP_NAME=SnapCode\nSERPER_API_KEY=\nGEMINI_API_KEY=\nOTHER=keep\n");
        $this->app->instance(EnvFileWriter::class, new EnvFileWriter($envPath));

        try {
            $secret = 'serper_secret_key_9876';

            $response = $this->putJson('/api/settings', [
                'serper_api_key' => $secret,
            ]);

            $response->assertOk()
                ->assertJsonPath('keys.serper_api_key.configured', true)
                ->assertJsonPath('keys.serper_api_key.hint', '…9876');

            $this->assertStringNotContainsString($secret, $response->getContent());

            $content = file_get_contents($envPath);
            $this->assertStringContainsString('SERPER_API_KEY='.$secret, $content);
            $this->assertStringContainsString('OTHER=keep', $content);
            $this->assertStringContainsString('GEMINI_API_KEY=', $content);

            // Clearing removes the key from .env.
            $this->putJson('/api/settings', ['clear_serper_api_key' => true])
                ->assertOk()
                ->assertJsonPath('keys.serper_api_key.configured', false);

            $content = file_get_contents($envPath);
            $this->assertStringContainsString("SERPER_API_KEY=\n", $content);
            $this->assertDatabaseCount('settings', 0);
        } finally {
            unlink($envPath);
        }
    }
}
