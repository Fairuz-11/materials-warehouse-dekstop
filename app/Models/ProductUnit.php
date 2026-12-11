<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Represents one unit of measure for a product.
 *
 * Rules enforced at service and controller layer:
 *   - conversion_factor must be > 0.
 *   - Exactly one row per product must have is_base_unit = true,
 *     and its conversion_factor must equal 1.000000.
 *   - A unit referenced by any snapshot column (sale_items.unit_id,
 *     stock_transaction_items.unit_id, stock_movements.unit_id) cannot be
 *     hard-deleted — restrictOnDelete FK at DB level + hasTransactionSnapshots()
 *     check at service level.
 *   - Editing conversion_factor or name does NOT retroactively change snapshots
 *     already stored on transaction rows.
 */
class ProductUnit extends Model
{
    protected $fillable = [
        'product_id',
        'name',
        'conversion_factor',
        'is_base_unit',
        'selling_price',
        'purchase_price',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'conversion_factor' => 'decimal:6',
            'selling_price' => 'decimal:2',
            'purchase_price' => 'decimal:2',
            'is_base_unit' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Whether this unit has been referenced by any existing transaction snapshot.
     * Used to block hard-delete when rows in item tables still point to this unit.
     */
    public function hasTransactionSnapshots(): bool
    {
        return DB::table('sale_items')->where('unit_id', $this->id)->exists()
            || DB::table('stock_transaction_items')->where('unit_id', $this->id)->exists()
            || DB::table('stock_movements')->where('unit_id', $this->id)->exists();
    }
}
