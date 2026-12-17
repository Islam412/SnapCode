<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_NEEDS_REVIEW = 'needs_review';
    public const STATUS_NOT_FOUND = 'not_found';
    public const STATUS_FAILED = 'failed';
    public const STATUS_APPROVED = 'approved';

    protected $fillable = [
        'import_batch_id',
        'row_number',
        'productid',
        'sku',
        'barcode',
        'name_en',
        'name_ar',
        'brand',
        'line',
        'variant',
        'size',
        'description_en',
        'description_ar',
        'short_description_en',
        'short_description_ar',
        'reference_image_url',
        'status',
        'confidence',
        'duplicate_sku',
        'needs_review_reason',
        'match_reason',
        'error_message',
        'is_api_error',
        'original_data',
        'search_queries',
        'text_sources',
        'text_generated_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'duplicate_sku' => 'boolean',
            'is_api_error' => 'boolean',
            'original_data' => 'array',
            'search_queries' => 'array',
            'text_sources' => 'array',
            'text_generated_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('position');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ProductSource::class);
    }

    public function apiUsages(): HasMany
    {
        return $this->hasMany(ApiUsage::class);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }
}
