<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'platform_id',
        'platform_name',
        'product_url',
        'product_name',
        'product_image_url',
        'source_platform',
        'quantity',
        'size_tier',
        'estimated_product_price',
        'service_fee',
        'size_handling_fee',
        'line_total',
        'item_notes',
    ];

    protected $casts = [
        'estimated_product_price' => 'decimal:2',
        'service_fee'             => 'decimal:2',
        'size_handling_fee'       => 'decimal:2',
        'line_total'              => 'decimal:2',
        'quantity'                => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function platform(): BelongsTo
    {
        return $this->belongsTo(Platform::class);
    }

    public function subtotal(): float
    {
        return round((float) $this->estimated_product_price * (int) $this->quantity, 2);
    }

    public function displayStoreName(): string
    {
        return $this->platform_name ?: ($this->platform?->name ?: ucfirst($this->source_platform ?? 'Store'));
    }
}
