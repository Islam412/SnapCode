<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function show(): JsonResponse
    {
        return response()->json([
            'settings' => $this->settings->all(),
            'keys' => $this->settings->keyStatuses(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vision_match_threshold' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'images_min_per_product' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'images_max_per_product' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'image_max_candidates' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'image_min_long_side' => ['sometimes', 'integer', 'min:100', 'max:5000'],
            'image_output_size' => ['sometimes', 'integer', 'min:200', 'max:5000'],
            'image_padding_percent' => ['sometimes', 'integer', 'min:0', 'max:30'],
            'image_jpg_quality' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'image_disk' => ['sometimes', 'string', Rule::in(['public', 's3'])],
            'image_public_base_url' => ['sometimes', 'nullable', 'url', 'max:255'],
            'gemini_model' => ['sometimes', 'string', 'max:100'],

            'serper_api_key' => ['sometimes', 'nullable', 'string', 'max:500'],
            'gemini_api_key' => ['sometimes', 'nullable', 'string', 'max:500'],
            'clear_serper_api_key' => ['sometimes', 'boolean'],
            'clear_gemini_api_key' => ['sometimes', 'boolean'],
        ]);

        $min = $validated['images_min_per_product'] ?? $this->settings->get('images_min_per_product');
        $max = $validated['images_max_per_product'] ?? $this->settings->get('images_max_per_product');
        if ($min > $max) {
            return response()->json([
                'message' => 'The minimum images per product cannot be greater than the maximum.',
                'errors' => [
                    'images_min_per_product' => ['الحد الأدنى للصور لازم يكون أقل من أو يساوي الحد الأقصى.'],
                ],
            ], 422);
        }

        $this->settings->update($validated);

        return response()->json([
            'message' => 'تم حفظ الإعدادات.',
            'settings' => $this->settings->all(),
            'keys' => $this->settings->keyStatuses(),
        ]);
    }
}
