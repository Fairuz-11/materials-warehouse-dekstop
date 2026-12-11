<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Minimal model for stock_transaction_items.
 * Full CRUD implementation is in Step 5 (stock transactions).
 */
class StockTransactionItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'stock_transaction_id',
        'product_id',
        'quantity',
        'purchase_price',
        'total_purchase',
        'stock_before',
        'stock_after',
        // ── Multi-unit snapshot columns (nullable — legacy rows have NULL) ──
        'unit_id',
        'quantity_base',
        'conversion_factor_snapshot',
        'unit_name_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'purchase_price' => 'decimal:2',
            'total_purchase' => 'decimal:2',
            'stock_before' => 'decimal:3',
            'stock_after' => 'decimal:3',
            'quantity_base' => 'decimal:3',
            'conversion_factor_snapshot' => 'decimal:6',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function stockTransaction(): BelongsTo
    {
        return $this->belongsTo(StockTransaction::class);
    }
}
