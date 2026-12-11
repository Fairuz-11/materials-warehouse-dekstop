<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'sale_id',
        'product_id',
        'quantity',
        'unit_price',
        'subtotal',
        'stock_before',
        'stock_after',
        // ── Multi-unit snapshot columns (nullable — legacy rows have NULL) ──
        'unit_id',
        'quantity_base',
        'conversion_factor_snapshot',
        'unit_name_snapshot',
        'unit_price_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'stock_before' => 'decimal:3',
            'stock_after' => 'decimal:3',
            'quantity_base' => 'decimal:3',
            'conversion_factor_snapshot' => 'decimal:6',
            'unit_price_snapshot' => 'decimal:2',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
