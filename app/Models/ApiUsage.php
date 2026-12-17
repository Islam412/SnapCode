<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiUsage extends Model
{
    protected $fillable = [
        'product_id',
        'import_batch_id',
        'provider',
        'operation',
        'status',
        'http_status',
        'request_count',
        'estimated_cost_usd',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'estimated_cost_usd' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}
