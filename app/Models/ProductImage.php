<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductImage extends Model
{
    public const STATUS_CANDIDATE = 'candidate';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'product_id',
        'provider',
        'source_url',
        'source_page_url',
        'title',
        'original_path',
        'processed_path',
        'width',
        'height',
        'phash',
        'position',
        'is_main',
        'status',
        'rejection_reason',
        'match_confidence',
        'match_reason',
        'needs_review',
        'review_note',
        'is_manual',
    ];

    protected function casts(): array
    {
        return [
            'is_main' => 'boolean',
            'needs_review' => 'boolean',
            'is_manual' => 'boolean',
            'match_confidence' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
