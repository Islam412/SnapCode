<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Artisan;

class SettingsService
{
    /** @var array<string, mixed>|null */
    private ?array $overrides = null;

    public function __construct(private readonly EnvFileWriter $env) {}

    /**
     * Editable settings that are stored in the database.
     *
     * @return array<string, array{default: mixed, type: string}>
     */
    public function definitions(): array
    {
        return [
            'vision_match_threshold' => ['default' => (float) config('snapcode.vision.match_threshold', 0.85), 'type' => 'float'],
            'images_min_per_product' => ['default' => (int) config('snapcode.images.min_per_product', 3), 'type' => 'int'],
            'images_max_per_product' => ['default' => (int) config('snapcode.images.max_per_product', 5), 'type' => 'int'],
            'image_max_candidates' => ['default' => (int) config('snapcode.images.max_candidates', 10), 'type' => 'int'],
            'image_min_long_side' => ['default' => (int) config('snapcode.images.min_long_side', 800), 'type' => 'int'],
            'image_output_size' => ['default' => (int) config('snapcode.images.output_size', 1200), 'type' => 'int'],
            'image_padding_percent' => ['default' => (int) config('snapcode.images.padding_percent', 8), 'type' => 'int'],
            'image_jpg_quality' => ['default' => (int) config('snapcode.images.jpg_quality', 92), 'type' => 'int'],
            'image_disk' => ['default' => (string) config('snapcode.images.disk', 'public'), 'type' => 'string'],
            'image_public_base_url' => ['default' => (string) config('snapcode.images.public_base_url', ''), 'type' => 'string'],
            'gemini_model' => ['default' => (string) config('snapcode.gemini.model', 'gemini-3.8-flash'), 'type' => 'string'],
        ];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $definitions = $this->definitions();

        if (array_key_exists($key, $definitions)) {
            $overrides = $this->overrides();
            if (array_key_exists($key, $overrides)) {
                return $this->cast($overrides[$key], $definitions[$key]['type']);
            }

            return $definitions[$key]['default'];
        }

        return $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $result = [];
        foreach (array_keys($this->definitions()) as $key) {
            $result[$key] = $this->get($key);
        }

        return $result;
    }

    /**
     * Update settings. Secret keys are written to .env only; other keys go to the database.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(array $data): void
    {
        $definitions = $this->definitions();

        foreach ($definitions as $key => $definition) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $raw = $data[$key];
            if ($raw === null) {
                // Nullable string settings (e.g. image_public_base_url) can be
                // cleared from the Settings screen.
                if ($definition['type'] !== 'string') {
                    continue;
                }
                $raw = '';
            }

            $value = $this->cast($raw, $definition['type']);
            Setting::setValue($key, $value);
            $this->overrides[$key] = $value;
        }

        $envValues = [];
        foreach (config('snapcode.editable_secret_keys', []) as $field => $envKey) {
            if (! empty($data['clear_'.$field])) {
                $envValues[$envKey] = '';
            } elseif (isset($data[$field]) && is_string($data[$field]) && trim($data[$field]) !== '') {
                $envValues[$envKey] = trim($data[$field]);
            }
        }

        if ($envValues !== []) {
            $this->env->set($envValues);

            // Keep the runtime config in sync for the rest of this request.
            foreach ($envValues as $envKey => $envValue) {
                match ($envKey) {
                    'SERPER_API_KEY' => config(['snapcode.serper.api_key' => $envValue]),
                    'GEMINI_API_KEY' => config(['snapcode.gemini.api_key' => $envValue]),
                };
            }

            if (app()->configurationIsCached()) {
                Artisan::call('config:clear');
            }
        }
    }

    /** @return array<string, array{configured: bool, hint: string|null}> */
    public function keyStatuses(): array
    {
        $statuses = [];

        foreach (config('snapcode.editable_secret_keys', []) as $field => $envKey) {
            $value = $this->secretValue($field);
            $statuses[$field] = [
                'configured' => $value !== '',
                'hint' => $value === '' ? null : '…'.substr($value, -4),
            ];
        }

        return $statuses;
    }

    public function secretValue(string $field): string
    {
        return match ($field) {
            'serper_api_key' => (string) config('snapcode.serper.api_key', ''),
            'gemini_api_key' => (string) config('snapcode.gemini.api_key', ''),
            default => '',
        };
    }

    /** @return array<string, mixed> */
    private function overrides(): array
    {
        if ($this->overrides === null) {
            $this->overrides = Setting::query()->pluck('value', 'key')
                ->map(function ($value) {
                    if ($value === null) {
                        return null;
                    }
                    $decoded = json_decode($value, true);

                    return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
                })
                ->all();
        }

        return $this->overrides;
    }

    private function cast(mixed $value, string $type): mixed
    {
        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'string' => (string) $value,
            default => $value,
        };
    }
}
