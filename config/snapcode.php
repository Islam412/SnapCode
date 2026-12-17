<?php

return [
    /*
    |--------------------------------------------------------------------------
    | External API credentials
    |--------------------------------------------------------------------------
    | Secrets live in .env only. They are never persisted in the database.
    */
    'serper' => [
        'api_key' => env('SERPER_API_KEY', ''),
        'base_url' => env('SERPER_BASE_URL', 'https://google.serper.dev'),
        'gl' => env('SERPER_GL', 'eg'),
        'hl' => env('SERPER_HL', 'en'),
        'images_num' => (int) env('SERPER_IMAGES_NUM', 20),
        'max_web_queries' => (int) env('SERPER_MAX_WEB_QUERIES', 2),
        'max_image_queries' => (int) env('SERPER_MAX_IMAGE_QUERIES', 1),
        'cost_per_query_usd' => (float) env('SERPER_COST_PER_QUERY_USD', 0.001),
    ],

    'open_facts' => [
        'user_agent' => env('OPEN_FACTS_USER_AGENT') ?: 'SnapCode/1.0 (+'.env('APP_URL', 'http://localhost').')',
        'fields' => [
            'code',
            'product_name',
            'product_name_en',
            'product_name_ar',
            'generic_name',
            'brands',
            'categories',
            'quantity',
            'image_url',
            'image_front_url',
            'image_front_small_url',
            'image_front_thumb_url',
            'image_ingredients_url',
            'ingredients_text',
            'ingredients_text_en',
            'ingredients_text_ar',
            'product_type',
        ],
        'providers' => [
            ['key' => 'openbeautyfacts', 'name' => 'Open Beauty Facts', 'base_url' => 'https://world.openbeautyfacts.org'],
            ['key' => 'openfoodfacts', 'name' => 'Open Food Facts', 'base_url' => 'https://world.openfoodfacts.org'],
            ['key' => 'openproductsfacts', 'name' => 'Open Products Facts', 'base_url' => 'https://world.openproductsfacts.org'],
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        // Stable multimodal model; override with GEMINI_MODEL or the Settings screen.
        'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 60),
        'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 1500),
        'temperature' => (float) env('GEMINI_TEMPERATURE', 0.1),
        'max_reference_bytes' => (int) env('GEMINI_MAX_REFERENCE_BYTES', 10 * 1024 * 1024),
        // Rough per-request estimate used for cost reporting (tokens vary by image size).
        'cost_per_call_usd' => (float) env('GEMINI_COST_PER_CALL_USD', 0.002),
    ],

    'http' => [
        'timeout' => (int) env('HTTP_TIMEOUT', 20),
        'connect_timeout' => (int) env('HTTP_CONNECT_TIMEOUT', 10),
        // Total attempts including the first attempt.
        'retries' => (int) env('HTTP_RETRIES', 3),
        // Base delay for exponential backoff between retries (milliseconds).
        'retry_delay_ms' => (int) env('HTTP_RETRY_DELAY_MS', 500),
    ],

    'cache' => [
        // Days to keep cached search responses. 0 disables search caching.
        'search_ttl_days' => (int) env('SEARCH_CACHE_TTL_DAYS', 30),
    ],

    'rate_limits' => [
        // Open Facts asks for max 15 product read requests / minute / IP.
        'openfacts_per_minute' => (int) env('OPEN_FACTS_RATE_PER_MINUTE', 15),
        'serper_per_minute' => (int) env('SERPER_RATE_PER_MINUTE', 60),
        // Keep below the Gemini project RPM limit; raise for paid tiers.
        'gemini_per_minute' => (int) env('GEMINI_RATE_PER_MINUTE', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Image pipeline defaults (overridable from the Settings screen)
    |--------------------------------------------------------------------------
    */
    'images' => [
        'disk' => env('IMAGE_DISK', 'public'),
        'public_base_url' => env('IMAGE_PUBLIC_BASE_URL', ''),
        'min_long_side' => (int) env('IMAGE_MIN_LONG_SIDE', 800),
        'max_candidates' => (int) env('IMAGE_MAX_CANDIDATES', 10),
        'min_per_product' => (int) env('IMAGE_MIN_PER_PRODUCT', 3),
        'max_per_product' => (int) env('IMAGE_MAX_PER_PRODUCT', 5),
        'output_size' => (int) env('IMAGE_OUTPUT_SIZE', 1200),
        'padding_percent' => (int) env('IMAGE_PADDING_PERCENT', 8),
        'jpg_quality' => (int) env('IMAGE_JPG_QUALITY', 92),
        'max_bytes' => (int) env('IMAGE_MAX_BYTES', 15 * 1024 * 1024),
        'download_timeout' => (int) env('IMAGE_DOWNLOAD_TIMEOUT', 30),
        'download_retries' => (int) env('IMAGE_DOWNLOAD_RETRIES', 2),
        'max_redirects' => (int) env('IMAGE_MAX_REDIRECTS', 3),
        'phash_max_distance' => (int) env('IMAGE_PHASH_MAX_DISTANCE', 8),
    ],

    'vision' => [
        'match_threshold' => (float) env('VISION_MATCH_THRESHOLD', 0.85),
        // Max processed images verified per product in a single Gemini request.
        'max_images' => (int) env('VISION_MAX_IMAGES', 5),
    ],

    'text' => [
        // Max product sources included in the text-generation prompt.
        'max_sources' => (int) env('TEXT_MAX_SOURCES', 12),
        'max_source_chars' => (int) env('TEXT_MAX_SOURCE_CHARS', 600),
    ],

    'rembg' => [
        'python' => env('REMBG_PYTHON', 'python'),
        'models' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('REMBG_MODELS', 'birefnet-general,isnet-general-use'))
        ))),
        'timeout' => (int) env('REMBG_TIMEOUT', 300),
        'script' => base_path('scripts/rembg_remove.py'),
    ],

    'imports' => [
        // Rows shown on the upload preview screen.
        'preview_rows' => (int) env('IMPORT_PREVIEW_ROWS', 20),
        // Max uploaded workbook size (KB). 50 MB default.
        'max_file_kb' => (int) env('IMPORT_MAX_FILE_KB', 51200),
        // Local queue backoff when a provider rate limit is hit while processing.
        'rate_limit_delay' => (int) env('IMPORT_RATE_LIMIT_DELAY', 15),
        // Stop releasing a job and mark the product failed after this many tries.
        'max_rate_limit_releases' => (int) env('IMPORT_MAX_RATE_LIMIT_RELEASES', 11),
    ],

    'api' => [
        'daily_limit' => (int) env('API_DAILY_LIMIT', 0),
    ],

    /*
    |--------------------------------------------------------------------------
    | .env keys that can be edited from the Settings screen
    |--------------------------------------------------------------------------
    */
    'editable_secret_keys' => [
        'serper_api_key' => 'SERPER_API_KEY',
        'gemini_api_key' => 'GEMINI_API_KEY',
    ],
];
